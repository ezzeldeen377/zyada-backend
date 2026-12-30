<?php

namespace App\Services;

use App\Models\BusinessSetting;
use App\Models\PaymentRequest;
use App\Models\Store;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use RuntimeException;

class TelrPaymentService
{
    private const ENDPOINT = 'https://secure.telr.com/gateway/order.json';

    private const REMOTE_ENDPOINT = 'https://secure.telr.com/gateway/remote.xml';

    private const MOBILE_ENDPOINT = 'https://secure.telr.com/api/v1/orders';

    private const WEBHOOK_FIELDS = [
        'tran_store',
        'tran_type',
        'tran_class',
        'tran_test',
        'tran_ref',
        'tran_prevref',
        'tran_firstref',
        'tran_order',
        'tran_currency',
        'tran_amount',
        'tran_cartid',
        'tran_desc',
        'tran_status',
        'tran_authcode',
        'tran_authmessage',
    ];

    public function __construct(private readonly array $config) {}

    public function createPayload(PaymentRequest $payment, array $returnUrls, object|array|null $payer = null, array $splits = []): array
    {
        $payer = is_object($payer) ? get_object_vars($payer) : ($payer ?? []);
        $amount = number_format((float) $payment->payment_amount, 2, '.', '');
        $payload = [
            'method' => 'create',
            'store' => (int) $this->required('store_id'),
            'authkey' => $this->required('authkey'),
            'framed' => 0,
            'order' => [
                'cartid' => (string) $payment->id,
                'test' => ($this->config['mode'] ?? 'live') === 'test' ? 1 : 0,
                'amount' => $amount,
                'currency' => strtoupper((string) $payment->currency_code),
                'description' => 'Payment '.$payment->id,
            ],
            'return' => [
                'authorised' => $returnUrls['authorised'],
                'declined' => $returnUrls['declined'],
                'cancelled' => $returnUrls['cancelled'],
            ],
        ];

        $panels = trim((string) ($this->config['panels'] ?? ''));
        if ($panels !== '') {
            $payload['panels'] = $panels;
        }

        $email = $payer['email'] ?? null;
        if ($email) {
            $payload['customer'] = ['email' => $email];
            if (! empty($payer['name'])) {
                $name = preg_split('/\s+/', trim((string) $payer['name']), 2);
                $payload['customer']['name'] = [
                    'forenames' => $name[0],
                    'surname' => $name[1] ?? '',
                ];
            }
            if (! empty($payer['phone'])) {
                $payload['customer']['address']['mobile'] = $payer['phone'];
            }
        }

        if (! empty($splits)) {
            $payload['splits'] = $splits;
        }

        return $payload;
    }

    public function checkPayload(string $reference): array
    {
        return [
            'method' => 'check',
            'store' => (int) $this->required('store_id'),
            'authkey' => $this->required('authkey'),
            'order' => ['ref' => $reference],
        ];
    }

    public function create(PaymentRequest $payment, array $returnUrls, object|array|null $payer = null, array $splits = []): array
    {
        return $this->post($this->createPayload($payment, $returnUrls, $payer, $splits));
    }

    public function check(string $reference): array
    {
        return $this->post($this->checkPayload($reference));
    }

    /**
     * Payload for the Telr Mobile SDK createOrder API (POST /api/v1/orders),
     * whose response carries the _links.auth / _links.self URLs the native SDK needs.
     */
    public function createMobilePayload(PaymentRequest $payment, array $customer, ?string $webhookUrl = null, array $splits = []): array
    {
        $payload = [
            'transactionType' => 'SALE',
            'cartId' => (string) $payment->id,
            'amount' => [
                'value' => round((float) $payment->payment_amount, 2),
                'currency' => strtoupper((string) $payment->currency_code),
            ],
            'description' => substr('Order payment '.$payment->id, 0, 63),
            'test' => ($this->config['mode'] ?? 'live') === 'test',
            'customer' => $customer,
        ];

        if ($webhookUrl !== null && $webhookUrl !== '') {
            $payload['webhooks'] = [['url' => $webhookUrl]];
        }

        if (! empty($splits)) {
            $payload['splits'] = $splits;
        }

        return $payload;
    }

    public function createMobileOrder(PaymentRequest $payment, array $customer, ?string $webhookUrl = null, array $splits = []): array
    {
        /** @var Response $response */
        $response = Http::withBasicAuth($this->required('store_id'), $this->mobileApiKey())
            ->acceptJson()
            ->asJson()
            ->timeout(15)
            ->post(self::MOBILE_ENDPOINT, $this->createMobilePayload($payment, $customer, $webhookUrl, $splits));

        if (! $response->successful() || ! is_array($response->json())) {
            throw new RuntimeException('Telr mobile order API request failed.');
        }

        return $response->json();
    }

    /**
     * Calculate Telr Split Payments breakdown per docs.telr.com/reference/multi-split-payments.
     * Primary merchant (id: 0) retains platform commission & fees; sub-merchant receives remaining.
     *
     * @return array{split_id: int, platform_amount: float, vendor_amount: float, splits: array<int, array<string, mixed>>}|null
     */
    public static function calculateVendorSplit(?Store $store, float $orderSubtotal, float $platformFees, float $totalPaymentAmount): ?array
    {
        if (! TelrAccountsApiService::shouldAttachCheckoutSplits($store) || $totalPaymentAmount <= 0) {
            return null;
        }

        $commissionPct = $store->effectiveCommissionPercentage();

        $commissionAmount = $store->store_business_model === 'subscription'
            ? 0.0
            : round(max(0, $orderSubtotal) * ($commissionPct / 100), 2);

        $platformShare = round(max(0, $commissionAmount + max(0, $platformFees)), 2);
        $roundedTotal = round($totalPaymentAmount, 2);

        // Telr blocks flat splits >= total transaction value
        if ($platformShare >= $roundedTotal) {
            return null;
        }

        $splitId = (int) $store->telr_split_id;
        $vendorShare = round(max(0, $roundedTotal - $platformShare), 2);

        if ($platformShare <= 0) {
            $splits = [
                ['id' => $splitId, 'type' => 'percentage', 'value' => '100'],
            ];
        } else {
            $splits = [
                ['id' => 0, 'type' => 'flat', 'value' => number_format($platformShare, 2, '.', '')],
                ['id' => $splitId, 'type' => 'remaining'],
            ];
        }

        return [
            'split_id' => $splitId,
            'platform_amount' => $platformShare,
            'vendor_amount' => $vendorShare,
            'splits' => $splits,
        ];
    }

    /**
     * Build Telr Split Payments array per docs.telr.com when global + store auto-payout is active.
     * Primary merchant (id: 0) retains platform commission & fees; sub-merchant receives remaining.
     */
    public static function buildVendorSplits(?Store $store, float $orderSubtotal, float $platformFees, float $totalPaymentAmount): array
    {
        return self::calculateVendorSplit($store, $orderSubtotal, $platformFees, $totalPaymentAmount)['splits'] ?? [];
    }

    public static function extractMobileLinks(array $response): ?array
    {
        $tokenUrl = data_get($response, '_links.auth.href');
        $orderUrl = data_get($response, '_links.self.href');

        if (! is_string($tokenUrl) || $tokenUrl === '' || ! is_string($orderUrl) || $orderUrl === '') {
            return null;
        }

        $links = ['token_url' => $tokenUrl, 'order_url' => $orderUrl];

        $ref = data_get($response, 'ref');
        if (is_string($ref) && $ref !== '') {
            $links['order_ref'] = $ref;
        }

        return $links;
    }

    public static function fromAddonSettings(): ?self
    {
        try {
            $config = DB::table('addon_settings')
                ->where('key_name', 'telr')
                ->where('settings_type', 'payment_config')
                ->first();
        } catch (\Throwable) {
            return null;
        }

        if (! $config) {
            return null;
        }

        $mode = $config->mode ?: 'test';
        $values = json_decode($config->{$mode.'_values'} ?? '{}', true);
        if (! is_array($values) || (string) ($values['status'] ?? '0') !== '1') {
            return null;
        }

        return new self(array_merge($values, ['mode' => $mode]));
    }

    /**
     * Build Telr Remote API XML payload for a follow-up card refund transaction.
     *
     * @see https://docs.telr.com/reference/transaction-types
     */
    public function buildRefundXml(string $originalTranRef, float $amount, string $currency = 'AED'): string
    {
        $storeId = htmlspecialchars($this->required('store_id'), ENT_XML1, 'UTF-8');
        $key = htmlspecialchars($this->remoteApiKey(), ENT_XML1, 'UTF-8');
        $ref = htmlspecialchars(trim($originalTranRef), ENT_XML1, 'UTF-8');
        $curr = htmlspecialchars(strtoupper(trim($currency ?: 'AED')), ENT_XML1, 'UTF-8');
        $formattedAmount = number_format(round($amount, 2), 2, '.', '');
        $test = ($this->config['mode'] ?? 'live') === 'test' ? '1' : '0';

        return "<?xml version=\"1.0\" encoding=\"UTF-8\"?>\n"
            . "<remote>\n"
            . "    <store>{$storeId}</store>\n"
            . "    <key>{$key}</key>\n"
            . "    <tran>\n"
            . "        <type>refund</type>\n"
            . "        <class>ecom</class>\n"
            . "        <currency>{$curr}</currency>\n"
            . "        <amount>{$formattedAmount}</amount>\n"
            . "        <ref>{$ref}</ref>\n"
            . "        <test>{$test}</test>\n"
            . "    </tran>\n"
            . "</remote>";
    }

    /**
     * Execute a card refund via Telr's Remote XML API (POST https://secure.telr.com/gateway/remote.xml).
     *
     * @return array{success: bool, status: string, tranref: ?string, message: string, raw: string}
     */
    public function refundTransaction(string $originalTranRef, float $amount, string $currency = 'AED'): array
    {
        $originalTranRef = trim($originalTranRef);
        if ($originalTranRef === '') {
            return [
                'success' => false,
                'status' => 'E',
                'tranref' => null,
                'message' => 'Missing original Telr transaction reference.',
                'raw' => '',
            ];
        }

        if (round($amount, 2) <= 0) {
            return [
                'success' => false,
                'status' => 'E',
                'tranref' => null,
                'message' => 'Refund amount must be greater than zero.',
                'raw' => '',
            ];
        }

        $xmlPayload = $this->buildRefundXml($originalTranRef, $amount, $currency);

        /** @var Response $response */
        $response = Http::withHeaders(['Content-Type' => 'application/xml; charset=UTF-8'])
            ->withBody($xmlPayload, 'application/xml')
            ->timeout(20)
            ->post(self::REMOTE_ENDPOINT);

        $raw = (string) $response->body();
        if (! $response->successful() || trim($raw) === '') {
            return [
                'success' => false,
                'status' => 'E',
                'tranref' => null,
                'message' => 'Telr Remote Refund HTTP error (' . $response->status() . ')',
                'raw' => $raw,
            ];
        }

        return $this->parseRemoteXmlResponse($raw);
    }

    /**
     * @return array{success: bool, status: string, tranref: ?string, message: string, raw: string}
     */
    public function parseRemoteXmlResponse(string $xmlBody): array
    {
        $prev = libxml_use_internal_errors(true);
        $xml = simplexml_load_string($xmlBody);
        libxml_clear_errors();
        libxml_use_internal_errors($prev);

        if ($xml === false) {
            return [
                'success' => false,
                'status' => 'E',
                'tranref' => null,
                'message' => 'Invalid XML response from Telr Remote API.',
                'raw' => $xmlBody,
            ];
        }

        $status = strtoupper(trim((string) ($xml->auth->status ?? $xml->status ?? 'E')));
        $tranRef = trim((string) ($xml->auth->tranref ?? $xml->tranref ?? '')) ?: null;
        $message = trim((string) ($xml->auth->message ?? $xml->error->message ?? $xml->message ?? ''));
        $success = in_array($status, ['A', 'H'], true);

        return [
            'success' => $success,
            'status' => $status,
            'tranref' => $tranRef,
            'message' => $message !== '' ? $message : ($success ? 'Authorised' : 'Refund declined by Telr.'),
            'raw' => $xmlBody,
        ];
    }

    private function remoteApiKey(): string
    {
        $key = trim((string) ($this->config['remote_api_key'] ?? ''));

        return $key !== '' ? $key : $this->required('authkey');
    }

    private function mobileApiKey(): string
    {
        $key = trim((string) ($this->config['mobile_api_key'] ?? ''));

        return $key !== '' ? $key : $this->required('authkey');
    }

    public function isPaid(array $response): bool
    {
        return (int) data_get($response, 'order.status.code') === 3;
    }

    public function isAuthorisedTransaction(array $webhook): bool
    {
        return in_array(strtoupper((string) ($webhook['tran_status'] ?? '')), ['A', 'H'], true);
    }

    public function verifyWebhook(array $webhook): bool
    {
        $provided = (string) ($webhook['tran_check'] ?? '');
        if ($provided === '') {
            return false;
        }

        $secret = trim((string) ($this->config['webhook_secret'] ?? ''));
        if ($secret === '') {
            $secret = $this->required('authkey');
        }

        return hash_equals(self::signWebhook($webhook, $secret), $provided);
    }

    public static function signWebhook(array $webhook, string $secret): string
    {
        $values = array_map(
            static fn (string $field): string => rawurldecode(trim((string) ($webhook[$field] ?? ''))),
            self::WEBHOOK_FIELDS
        );

        return sha1($secret.':'.implode(':', $values));
    }

    private function post(array $payload): array
    {
        /** @var Response $response */
        $response = Http::acceptJson()->asJson()->post(self::ENDPOINT, $payload);
        if (! $response->successful() || ! is_array($response->json())) {
            throw new RuntimeException('Telr API request failed.');
        }

        return $response->json();
    }

    private function required(string $key): string
    {
        $value = trim((string) ($this->config[$key] ?? ''));
        if ($value === '') {
            throw new RuntimeException('Telr '.$key.' is not configured.');
        }

        return $value;
    }
}
