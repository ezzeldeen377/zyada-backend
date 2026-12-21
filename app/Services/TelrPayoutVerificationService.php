<?php

namespace App\Services;

use App\Models\Order;
use App\Models\PaymentRequest;
use App\Models\Store;
use App\Models\StoreWallet;
use App\Models\TelrVendorPayout;
use App\Models\WithdrawRequest;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class TelrPayoutVerificationService
{
    private const SETTLED_STATUSES = [
        'PAID',
        'PAID_OUT',
        'COMPLETED',
        'SETTLED',
        'SUCCESS',
        'PROCESSED',
    ];

    public function __construct(private readonly ?TelrAccountsApiService $accountsApi = null) {}

    private function api(): TelrAccountsApiService
    {
        $api = $this->accountsApi ?? TelrAccountsApiService::fromAddonSettings();
        if (! $api) {
            throw new \RuntimeException('Telr Accounts API is not configured.');
        }

        return $api;
    }

    /**
     * Validate webhook authenticity when a payout_webhook_secret is configured.
     */
    public function verifyWebhookRequest(Request $request): bool
    {
        $secret = $this->api()->payoutWebhookSecret();
        if ($secret === '') {
            // No secret configured: still safe because we NEVER trust webhook payload
            // and always re-verify directly against Telr's authenticated Accounts API.
            return true;
        }

        $headerSecret = (string) ($request->header('X-Telr-Secret') ?: $request->header('X-Webhook-Secret') ?: '');
        if ($headerSecret !== '' && hash_equals($secret, $headerSecret)) {
            return true;
        }

        $signature = (string) (
            $request->header('X-Telr-Signature')
            ?: $request->header('X-Signature')
            ?: $request->input('signature')
            ?: ''
        );

        if ($signature !== '') {
            $rawBody = $request->getContent();
            $expectedSha256 = hash_hmac('sha256', $rawBody, $secret);
            $expectedSha1 = hash_hmac('sha1', $rawBody, $secret);

            if (hash_equals($expectedSha256, $signature) || hash_equals($expectedSha1, $signature)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Entry point for incoming payout webhook alerts.
     * Treats the webhook ONLY as a trigger; all deductions require Telr Accounts API verification.
     */
    public function handleWebhookAlert(array $payload): TelrVendorPayout
    {
        $payoutId = trim((string) (
            data_get($payload, 'payout_id')
            ?? data_get($payload, 'payoutId')
            ?? data_get($payload, 'id')
            ?? ''
        ));

        $accountId = trim((string) (
            data_get($payload, 'account_id')
            ?? data_get($payload, 'accountId')
            ?? data_get($payload, 'merchant_id')
            ?? data_get($payload, 'wallet.id')
            ?? ''
        ));

        if ($payoutId === '' || $accountId === '') {
            throw new \InvalidArgumentException('Missing payout_id or account_id in Telr payout webhook.');
        }

        $webhookAmount = data_get($payload, 'amount');
        $webhookAmount = is_numeric($webhookAmount) ? round((float) $webhookAmount, 3) : null;
        $currency = strtoupper((string) (data_get($payload, 'currency') ?: 'AED'));

        $record = TelrVendorPayout::firstOrCreate(
            ['telr_payout_id' => $payoutId],
            [
                'telr_account_id' => $accountId,
                'webhook_amount' => $webhookAmount,
                'currency' => $currency,
                'status' => TelrVendorPayout::STATUS_RECEIVED,
                'raw_webhook_payload' => json_encode($payload),
            ]
        );

        if ($record->status === TelrVendorPayout::STATUS_VERIFIED_DEDUCTED) {
            return $record;
        }

        return $this->verifyAndDeduct($record);
    }

    /**
     * Authoritatively re-verify a payout against Telr's Accounts API and atomically deduct from StoreWallet.
     */
    public function verifyAndDeduct(TelrVendorPayout $record): TelrVendorPayout
    {
        if ($record->status === TelrVendorPayout::STATUS_VERIFIED_DEDUCTED) {
            return $record;
        }

        $store = Store::where('telr_account_id', $record->telr_account_id)->first();
        if (! $store) {
            return $this->flagMismatch($record, "No store linked to telr_account_id [{$record->telr_account_id}].");
        }

        $record->store_id = $store->id;
        $record->vendor_id = $store->vendor_id;

        if (! $store->telr_payout_enabled) {
            return $this->flagMismatch($record, "Store #{$store->id} does not have Telr auto-payout enabled.");
        }

        try {
            $payoutsResponse = $this->api()->getAccountPayouts($record->telr_account_id);
        } catch (\Throwable $e) {
            $record->status = TelrVendorPayout::STATUS_FAILED;
            $record->mismatch_reason = 'Telr Accounts API fetch failed: ' . $e->getMessage();
            $record->save();

            Log::error('Telr payout verification API error.', [
                'telr_payout_id' => $record->telr_payout_id,
                'store_id' => $store->id,
                'error' => $e->getMessage(),
            ]);

            return $record;
        }

        $payoutItem = $this->findPayoutInResponse($payoutsResponse, $record->telr_payout_id);
        if (! $payoutItem) {
            return $this->flagMismatch(
                $record,
                "Payout [{$record->telr_payout_id}] not found in Telr Accounts API for account [{$record->telr_account_id}].",
                ['payouts_response' => $payoutsResponse]
            );
        }

        $telrStatus = strtoupper(trim((string) (
            data_get($payoutItem, 'status')
            ?? data_get($payoutItem, 'state')
            ?? ''
        )));

        if (! in_array($telrStatus, self::SETTLED_STATUSES, true)) {
            return $this->flagMismatch(
                $record,
                "Telr payout status is [{$telrStatus}] (not settled/paid out yet).",
                ['payout' => $payoutItem]
            );
        }

        $verifiedAmount = $this->extractNumericAmount($payoutItem);
        if ($verifiedAmount === null || $verifiedAmount <= 0) {
            return $this->flagMismatch(
                $record,
                'Telr Accounts API returned invalid or non-positive payout amount.',
                ['payout' => $payoutItem]
            );
        }

        if ($record->webhook_amount !== null && abs($verifiedAmount - (float) $record->webhook_amount) > 0.01) {
            return $this->flagMismatch(
                $record,
                "Amount mismatch: webhook reported {$record->webhook_amount}, Telr API reported {$verifiedAmount}.",
                ['payout' => $payoutItem]
            );
        }

        // Fetch line-item payout transactions to cross-check SplitAmt and order/transaction refs
        $transactionsResponse = [];
        try {
            $transactionsResponse = $this->api()->getPayoutTransactions($record->telr_account_id, $record->telr_payout_id);
        } catch (\Throwable $e) {
            return $this->flagMismatch(
                $record,
                'Failed to fetch payout transaction breakdown from Telr API: ' . $e->getMessage(),
                ['payout' => $payoutItem]
            );
        }

        $txList = $this->extractTransactionList($transactionsResponse);
        $txCheck = $this->crossCheckTransactions($store, $txList, $verifiedAmount);
        if (! $txCheck['valid']) {
            return $this->flagMismatch(
                $record,
                $txCheck['reason'],
                ['payout' => $payoutItem, 'transactions' => $transactionsResponse]
            );
        }

        $payoutDateRaw = data_get($payoutItem, 'date') ?? data_get($payoutItem, 'payout_date') ?? data_get($payoutItem, 'created_at');
        $payoutDate = $this->parseDate($payoutDateRaw);

        // Atomic lock + wallet deduction + auto-approved WithdrawRequest audit entry
        return DB::transaction(function () use ($record, $store, $verifiedAmount, $payoutItem, $transactionsResponse, $txCheck, $payoutDate) {
            $lockedRecord = TelrVendorPayout::whereKey($record->id)->lockForUpdate()->firstOrFail();
            if ($lockedRecord->status === TelrVendorPayout::STATUS_VERIFIED_DEDUCTED) {
                return $lockedRecord;
            }

            $wallet = StoreWallet::where('vendor_id', $store->vendor_id)->lockForUpdate()->first();
            if (! $wallet) {
                return $this->flagMismatch(
                    $lockedRecord,
                    "StoreWallet not found for vendor #{$store->vendor_id}.",
                    ['payout' => $payoutItem, 'transactions' => $transactionsResponse]
                );
            }

            if ($verifiedAmount > ($wallet->balance + 0.01)) {
                return $this->flagMismatch(
                    $lockedRecord,
                    "Verified Telr payout ({$verifiedAmount}) exceeds current vendor wallet balance ({$wallet->balance}).",
                    ['payout' => $payoutItem, 'transactions' => $transactionsResponse]
                );
            }

            $wallet->increment('total_withdrawn', $verifiedAmount);

            $withdrawRequest = new WithdrawRequest();
            $withdrawRequest->vendor_id = $store->vendor_id;
            $withdrawRequest->amount = $verifiedAmount;
            $withdrawRequest->approved = 1;
            $withdrawRequest->transaction_note = 'Auto-Payout via Telr #' . $lockedRecord->telr_payout_id;
            $withdrawRequest->save();

            $lockedRecord->store_id = $store->id;
            $lockedRecord->vendor_id = $store->vendor_id;
            $lockedRecord->verified_amount = $verifiedAmount;
            $lockedRecord->currency = strtoupper((string) (data_get($payoutItem, 'currency') ?: $lockedRecord->currency ?: 'AED'));
            $lockedRecord->status = TelrVendorPayout::STATUS_VERIFIED_DEDUCTED;
            $lockedRecord->mismatch_reason = null;
            $lockedRecord->telr_payout_date = $payoutDate;
            $lockedRecord->verified_transaction_refs = $txCheck['matched_refs'];
            $lockedRecord->withdraw_request_id = $withdrawRequest->id;
            $lockedRecord->raw_api_verification_payload = json_encode([
                'payout' => $payoutItem,
                'transactions' => $transactionsResponse,
            ]);
            $lockedRecord->deducted_at = now();
            $lockedRecord->save();

            return $lockedRecord;
        });
    }

    /**
     * Fallback daily/weekly reconciliation across all Telr auto-payout enabled stores.
     */
    public function syncAllEnabledStores(): array
    {
        $summary = ['stores' => 0, 'deducted' => 0, 'flagged' => 0, 'skipped' => 0, 'errors' => 0];

        if (! TelrAccountsApiService::isAutoPayoutEnabledGlobally()) {
            return $summary;
        }

        $stores = Store::where('telr_payout_enabled', true)
            ->whereNotNull('telr_account_id')
            ->where('telr_account_id', '!=', '')
            ->get();

        foreach ($stores as $store) {
            $summary['stores']++;
            try {
                $payoutsResponse = $this->api()->getAccountPayouts((string) $store->telr_account_id);
                $items = $this->extractPayoutList($payoutsResponse);

                foreach ($items as $item) {
                    $payoutId = trim((string) (data_get($item, 'id') ?? data_get($item, 'payout_id') ?? data_get($item, 'payoutId') ?? ''));
                    $status = strtoupper(trim((string) (data_get($item, 'status') ?? data_get($item, 'state') ?? '')));
                    if ($payoutId === '' || ! in_array($status, self::SETTLED_STATUSES, true)) {
                        $summary['skipped']++;
                        continue;
                    }

                    $existing = TelrVendorPayout::where('telr_payout_id', $payoutId)->first();
                    if ($existing && $existing->status === TelrVendorPayout::STATUS_VERIFIED_DEDUCTED) {
                        $summary['skipped']++;
                        continue;
                    }

                    $record = $existing ?: TelrVendorPayout::create([
                        'telr_payout_id' => $payoutId,
                        'store_id' => $store->id,
                        'vendor_id' => $store->vendor_id,
                        'telr_account_id' => (string) $store->telr_account_id,
                        'currency' => strtoupper((string) (data_get($item, 'currency') ?: 'AED')),
                        'status' => TelrVendorPayout::STATUS_RECEIVED,
                    ]);

                    $result = $this->verifyAndDeduct($record);
                    if ($result->status === TelrVendorPayout::STATUS_VERIFIED_DEDUCTED) {
                        $summary['deducted']++;
                    } elseif ($result->status === TelrVendorPayout::STATUS_MISMATCH_FLAGGED) {
                        $summary['flagged']++;
                    } else {
                        $summary['errors']++;
                    }
                }
            } catch (\Throwable $e) {
                $summary['errors']++;
                Log::error('Telr payout sync failed for store.', [
                    'store_id' => $store->id,
                    'error' => $e->getMessage(),
                ]);
            }
        }

        return $summary;
    }

    private function flagMismatch(TelrVendorPayout $record, string $reason, ?array $apiPayload = null): TelrVendorPayout
    {
        $record->status = TelrVendorPayout::STATUS_MISMATCH_FLAGGED;
        $record->mismatch_reason = $reason;
        if ($apiPayload !== null) {
            $record->raw_api_verification_payload = json_encode($apiPayload);
        }
        $record->save();

        Log::warning('Telr vendor payout flagged for admin review.', [
            'telr_payout_id' => $record->telr_payout_id,
            'store_id' => $record->store_id,
            'reason' => $reason,
        ]);

        return $record;
    }

    private function extractPayoutList(array $response): array
    {
        if (isset($response['payouts']) && is_array($response['payouts'])) {
            return $response['payouts'];
        }
        if (isset($response['data']) && is_array($response['data'])) {
            return $response['data'];
        }

        return array_is_list($response) ? $response : [$response];
    }

    private function findPayoutInResponse(array $response, string $payoutId): ?array
    {
        foreach ($this->extractPayoutList($response) as $item) {
            if (! is_array($item)) {
                continue;
            }
            $id = (string) (data_get($item, 'id') ?? data_get($item, 'payout_id') ?? data_get($item, 'payoutId') ?? '');
            if ($id === $payoutId) {
                return $item;
            }
        }

        return null;
    }

    private function extractTransactionList(array $response): array
    {
        if (isset($response['transactions']) && is_array($response['transactions'])) {
            return $response['transactions'];
        }
        if (isset($response['data']) && is_array($response['data'])) {
            return $response['data'];
        }

        return array_is_list($response) ? $response : [];
    }

    private function extractNumericAmount(array $item): ?float
    {
        $raw = data_get($item, 'amount.value') ?? data_get($item, 'amount') ?? data_get($item, 'net_amount') ?? data_get($item, 'SplitAmt');

        return is_numeric($raw) ? round((float) $raw, 3) : null;
    }

    private function crossCheckTransactions(Store $store, array $transactions, float $verifiedAmount): array
    {
        if (empty($transactions)) {
            return ['valid' => true, 'matched_refs' => [], 'reason' => null];
        }

        $sum = 0.0;
        $hasAmounts = false;
        $matchedRefs = [];

        foreach ($transactions as $tx) {
            if (! is_array($tx)) {
                continue;
            }

            $txAmt = data_get($tx, 'SplitAmt')
                ?? data_get($tx, 'split_amount')
                ?? data_get($tx, 'splitAmount')
                ?? data_get($tx, 'net_amount')
                ?? data_get($tx, 'amount.value')
                ?? data_get($tx, 'amount');

            if (is_numeric($txAmt)) {
                $sum += (float) $txAmt;
                $hasAmounts = true;
            }

            $tranRef = (string) (data_get($tx, 'tran_ref') ?? data_get($tx, 'transaction_ref') ?? data_get($tx, 'reference') ?? '');
            $cartId = (string) (data_get($tx, 'cart_id') ?? data_get($tx, 'cartId') ?? data_get($tx, 'tran_cartid') ?? '');

            $order = null;
            if ($tranRef !== '') {
                $order = Order::where('store_id', $store->id)
                    ->where('transaction_reference', $tranRef)
                    ->first(['id', 'transaction_reference', 'order_amount']);
            }
            if (! $order && $cartId !== '') {
                $pr = PaymentRequest::whereKey($cartId)->first();
                if ($pr && $pr->attribute === 'order') {
                    $order = Order::where('store_id', $store->id)
                        ->where('id', $pr->attribute_id)
                        ->first(['id', 'transaction_reference', 'order_amount']);
                }
            }

            if (($tranRef !== '' || $cartId !== '') && ! $order) {
                return [
                    'valid' => false,
                    'matched_refs' => [],
                    'reason' => "Unrecognized transaction ref [{$tranRef}] / cart [{$cartId}] for store #{$store->id}.",
                ];
            }

            $matchedRefs[] = [
                'order_id' => $order?->id,
                'tran_ref' => $tranRef ?: $order?->transaction_reference,
                'cart_id' => $cartId ?: null,
                'split_amount' => is_numeric($txAmt) ? round((float) $txAmt, 3) : null,
            ];
        }

        if ($hasAmounts && abs(round($sum, 2) - round($verifiedAmount, 2)) > 0.02) {
            return [
                'valid' => false,
                'matched_refs' => [],
                'reason' => "Payout transaction sum (" . round($sum, 2) . ") does not match Telr payout total ({$verifiedAmount}).",
            ];
        }

        return ['valid' => true, 'matched_refs' => $matchedRefs, 'reason' => null];
    }

    private function parseDate(mixed $raw): ?Carbon
    {
        if ($raw === null || $raw === '') {
            return null;
        }
        try {
            if (is_numeric($raw)) {
                $ts = (int) $raw;

                return $ts > 9999999999 ? Carbon::createFromTimestampMs($ts) : Carbon::createFromTimestamp($ts);
            }

            return Carbon::parse((string) $raw);
        } catch (\Throwable) {
            return null;
        }
    }
}
