<?php

namespace App\Services;

use App\Models\Order;
use App\Models\Store;
use App\Models\TelrAccountDebit;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

class TelrSubMerchantDebitService
{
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
     * Debit the sub-merchant's Telr balance when a split-paid order is cancelled or refunded.
     * Never throws unhandled exceptions so order cancellation/refund is never blocked;
     * failures are persisted as STATUS_FAILED for admin visibility & retry.
     */
    public function debitForCancelledOrRefundedOrder(
        Order $order,
        string $triggerType = TelrAccountDebit::TRIGGER_ORDER_CANCEL,
        ?float $overrideAmount = null
    ): ?TelrAccountDebit {
        if (! (bool) ($order->telr_split_applied ?? false)) {
            return null;
        }

        if ($order->payment_method === 'cash_on_delivery') {
            return null;
        }

        $store = $order->store ?? ($order->store_id ? Store::find($order->store_id) : null);
        $accountId = trim((string) ($store?->telr_account_id ?? ''));

        $amount = round((float) ($overrideAmount ?? $order->telr_split_vendor_amount ?? 0), 2);
        if ($amount <= 0) {
            return null;
        }

        // Prevent duplicate debits for the same order across cancel/refund flows
        $existingSucceeded = TelrAccountDebit::where('order_id', $order->id)
            ->where('status', TelrAccountDebit::STATUS_SUCCEEDED)
            ->first();
        if ($existingSucceeded) {
            return $existingSucceeded;
        }

        $idempotencyKey = "order:{$order->id}:{$triggerType}";
        $notes = sprintf(
            'Order #%s %s recovery',
            $order->id,
            $triggerType === TelrAccountDebit::TRIGGER_ORDER_REFUND ? 'refund' : 'cancellation'
        );

        $debit = TelrAccountDebit::firstOrCreate(
            ['idempotency_key' => $idempotencyKey],
            [
                'order_id' => $order->id,
                'store_id' => $store?->id,
                'vendor_id' => $store?->vendor_id,
                'telr_account_id' => $accountId !== '' ? $accountId : 'UNLINKED',
                'amount' => $amount,
                'currency' => 'AED',
                'notes' => $notes,
                'trigger_type' => $triggerType,
                'status' => TelrAccountDebit::STATUS_PENDING,
            ]
        );

        if ($debit->status === TelrAccountDebit::STATUS_SUCCEEDED) {
            return $debit;
        }

        if ($accountId === '') {
            $debit->status = TelrAccountDebit::STATUS_FAILED;
            $debit->error_code = 'MISSING_ACCOUNT_ID';
            $debit->error_message = "Store #{$order->store_id} has no telr_account_id linked for Debit API.";
            $debit->save();

            Log::warning('Telr sub-merchant debit skipped: missing telr_account_id.', [
                'order_id' => $order->id,
                'store_id' => $order->store_id,
            ]);

            return $debit;
        }

        return $this->executeDebit($debit);
    }

    /**
     * Admin-initiated manual debit from a sub-merchant's Telr balance.
     */
    public function debitManual(Store $store, float $amount, string $notes, ?int $adminId = null): TelrAccountDebit
    {
        $accountId = trim((string) ($store->telr_account_id ?? ''));
        if ($accountId === '') {
            throw new \InvalidArgumentException("Store #{$store->id} does not have a Telr Sub-Account ID configured.");
        }

        $normalizedAmount = round($amount, 2);
        if ($normalizedAmount <= 0) {
            throw new \InvalidArgumentException('Debit amount must be greater than zero.');
        }

        $debit = TelrAccountDebit::create([
            'idempotency_key' => 'manual:' . $store->id . ':' . Str::uuid(),
            'order_id' => null,
            'store_id' => $store->id,
            'vendor_id' => $store->vendor_id,
            'telr_account_id' => $accountId,
            'amount' => $normalizedAmount,
            'currency' => 'AED',
            'notes' => mb_substr(trim($notes), 0, 255),
            'trigger_type' => TelrAccountDebit::TRIGGER_MANUAL_ADMIN,
            'status' => TelrAccountDebit::STATUS_PENDING,
            'initiated_by_admin_id' => $adminId,
        ]);

        return $this->executeDebit($debit);
    }

    /**
     * Retry a previously failed debit record.
     */
    public function retryFailedDebit(TelrAccountDebit $debit, ?int $adminId = null): TelrAccountDebit
    {
        if ($debit->status === TelrAccountDebit::STATUS_SUCCEEDED) {
            return $debit;
        }

        if ($debit->telr_account_id === 'UNLINKED' && $debit->store_id) {
            $store = Store::find($debit->store_id);
            if ($store && ! empty($store->telr_account_id)) {
                $debit->telr_account_id = trim((string) $store->telr_account_id);
            }
        }

        if ($adminId !== null) {
            $debit->initiated_by_admin_id = $adminId;
        }
        $debit->save();

        return $this->executeDebit($debit);
    }

    private function executeDebit(TelrAccountDebit $debit): TelrAccountDebit
    {
        return DB::transaction(function () use ($debit) {
            $locked = TelrAccountDebit::whereKey($debit->id)->lockForUpdate()->firstOrFail();
            if ($locked->status === TelrAccountDebit::STATUS_SUCCEEDED) {
                return $locked;
            }

            if ($locked->telr_account_id === '' || $locked->telr_account_id === 'UNLINKED') {
                $locked->status = TelrAccountDebit::STATUS_FAILED;
                $locked->error_code = 'MISSING_ACCOUNT_ID';
                $locked->error_message = 'No Telr Sub-Account ID configured on store.';
                $locked->save();

                return $locked;
            }

            try {
                $response = $this->api()->debitAccount(
                    (string) $locked->telr_account_id,
                    (float) $locked->amount,
                    $locked->notes
                );

                $locked->status = TelrAccountDebit::STATUS_SUCCEEDED;
                $locked->credit_account_id = data_get($response, 'credit.accountId') !== null
                    ? (string) data_get($response, 'credit.accountId')
                    : null;
                $locked->credit_balance_after = is_numeric(data_get($response, 'credit.balance'))
                    ? (float) data_get($response, 'credit.balance')
                    : null;
                $locked->debit_balance_after = is_numeric(data_get($response, 'debit.balance'))
                    ? (float) data_get($response, 'debit.balance')
                    : null;
                $locked->error_code = null;
                $locked->error_message = null;
                $locked->raw_response = json_encode($response);
                $locked->debited_at = now();
                $locked->save();

                return $locked;
            } catch (\Throwable $e) {
                $locked->status = TelrAccountDebit::STATUS_FAILED;
                $locked->error_code = $e->getCode() ? (string) $e->getCode() : 'API_ERROR';
                $locked->error_message = $e->getMessage();
                $locked->save();

                Log::error('Telr sub-merchant debit failed.', [
                    'debit_id' => $locked->id,
                    'order_id' => $locked->order_id,
                    'telr_account_id' => $locked->telr_account_id,
                    'amount' => $locked->amount,
                    'error' => $e->getMessage(),
                ]);

                return $locked;
            }
        });
    }
}
