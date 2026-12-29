<?php

namespace App\Services;

use App\Models\BusinessSetting;
use App\Models\Store;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use RuntimeException;

class TelrAccountsApiService
{
    private const BASE_URL = 'https://secure.telr.com/api/v1/accounts';

    public function __construct(private readonly array $config) {}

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
        $values = json_decode($config->{$mode . '_values'} ?? '{}', true);
        if (! is_array($values)) {
            return null;
        }

        return new self(array_merge($values, ['mode' => $mode]));
    }

    public static function isAutoPayoutEnabledGlobally(): bool
    {
        try {
            $val = BusinessSetting::where('key', 'telr_auto_payout_status')->value('value');

            return (string) $val === '1';
        } catch (\Throwable) {
            return false;
        }
    }

    public static function isStoreAutoPayoutActive(?Store $store): bool
    {
        return self::isAutoPayoutEnabledGlobally()
            && $store !== null
            && (bool) $store->telr_payout_enabled
            && ! empty($store->telr_account_id);
    }

    public static function shouldAttachCheckoutSplits(?Store $store): bool
    {
        return self::isAutoPayoutEnabledGlobally()
            && $store !== null
            && (bool) $store->telr_payout_enabled
            && ! empty($store->telr_split_id)
            && is_numeric($store->telr_split_id)
            && (int) $store->telr_split_id > 0;
    }

    public static function shouldUseMobileSdkForSplits(): bool
    {
        try {
            $val = BusinessSetting::where('key', 'telr_mobile_sdk_supports_splits')->value('value');

            return (string) $val === '1';
        } catch (\Throwable) {
            return false;
        }
    }

    public function payoutWebhookSecret(): string
    {
        return trim((string) ($this->config['payout_webhook_secret'] ?? $this->config['webhook_secret'] ?? ''));
    }

    /**
     * GET https://secure.telr.com/api/v1/accounts
     */
    public function getAccounts(): array
    {
        return $this->get(self::BASE_URL);
    }

    /**
     * GET https://secure.telr.com/api/v1/accounts/{accountId}/payouts
     */
    public function getAccountPayouts(string $accountId, array $query = []): array
    {
        $url = self::BASE_URL . '/' . rawurlencode($accountId) . '/payouts';

        return $this->get($url, $query);
    }

    /**
     * GET https://secure.telr.com/api/v1/accounts/{accountId}/payouts/{payoutId}/transactions
     */
    public function getPayoutTransactions(string $accountId, string $payoutId): array
    {
        $url = self::BASE_URL . '/' . rawurlencode($accountId) . '/payouts/' . rawurlencode($payoutId) . '/transactions';

        return $this->get($url);
    }

    /**
     * POST https://secure.telr.com/api/v1/accounts/{accountId}/debit
     * Debits an amount from a sub-merchant account back to the main merchant account.
     *
     * @see https://docs.telr.com/reference/post_api-v1-accounts-accountid-debit
     */
    public function debitAccount(string $accountId, float $amount, ?string $notes = null): array
    {
        $normalizedAmount = round($amount, 2);
        if ($normalizedAmount <= 0) {
            throw new RuntimeException('Debit amount must be greater than zero.');
        }

        $url = self::BASE_URL . '/' . rawurlencode($accountId) . '/debit';
        $payload = [
            'amount' => $normalizedAmount,
        ];

        if ($notes !== null && trim($notes) !== '') {
            $payload['notes'] = mb_substr(trim($notes), 0, 255);
        }

        return $this->post($url, $payload);
    }

    private function post(string $url, array $payload): array
    {
        /** @var Response $response */
        $response = Http::withBasicAuth($this->merchantId(), $this->serviceApiKey())
            ->withHeaders(['User-Agent' => 'Zyada/1.0'])
            ->acceptJson()
            ->asJson()
            ->timeout(20)
            ->post($url, $payload);

        $json = $response->json();
        if (! $response->successful() || ! is_array($json)) {
            $errCode = is_array($json) ? data_get($json, 'error.code') : null;
            $errMsg = is_array($json) ? data_get($json, 'error.message') : null;
            $detail = $errMsg
                ? trim(($errCode ? "[{$errCode}] " : '') . $errMsg)
                : substr($response->body(), 0, 300);

            throw new RuntimeException(
                'Telr Debit API request failed (' . $response->status() . '): ' . $detail,
                (int) $response->status()
            );
        }

        return $json;
    }

    private function get(string $url, array $query = []): array
    {
        /** @var Response $response */
        $response = Http::withBasicAuth($this->merchantId(), $this->serviceApiKey())
            ->withHeaders(['User-Agent' => 'Zyada/1.0'])
            ->acceptJson()
            ->timeout(20)
            ->get($url, $query);

        if (! $response->successful() || ! is_array($response->json())) {
            throw new RuntimeException(
                'Telr Accounts API request failed (' . $response->status() . '): ' . substr($response->body(), 0, 300)
            );
        }

        return $response->json();
    }

    private function merchantId(): string
    {
        foreach (['merchant_id', 'store_id'] as $key) {
            $value = trim((string) ($this->config[$key] ?? ''));
            if ($value !== '') {
                return $value;
            }
        }

        throw new RuntimeException('Telr merchant_id is not configured.');
    }

    private function serviceApiKey(): string
    {
        foreach (['service_api_key', 'mobile_api_key', 'authkey'] as $key) {
            $value = trim((string) ($this->config[$key] ?? ''));
            if ($value !== '') {
                return $value;
            }
        }

        throw new RuntimeException('Telr service_api_key is not configured.');
    }
}
