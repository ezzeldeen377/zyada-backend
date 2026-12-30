<?php

namespace Tests\Feature;

use App\Models\BusinessSetting;
use App\Models\Order;
use App\Models\PaymentRequest;
use App\Models\Store;
use App\Models\TelrAccountDebit;
use App\Services\TelrAccountsApiService;
use App\Services\TelrMobileCheckout;
use App\Services\TelrPaymentService;
use App\Services\TelrSubMerchantDebitService;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class TelrSplitAndDebitTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        config([
            'database.default' => 'sqlite',
            'database.connections.sqlite.database' => ':memory:',
        ]);

        Schema::create('cache', function (Blueprint $table) {
            $table->string('key')->primary();
            $table->mediumText('value');
            $table->integer('expiration');
        });

        Schema::create('translations', function (Blueprint $table) {
            $table->id();
            $table->string('translationable_type');
            $table->unsignedBigInteger('translationable_id');
            $table->string('locale');
            $table->string('key')->nullable();
            $table->text('value')->nullable();
            $table->timestamps();
        });

        Schema::create('storages', function (Blueprint $table) {
            $table->id();
            $table->string('data_type');
            $table->unsignedBigInteger('data_id');
            $table->string('key')->nullable();
            $table->string('value')->nullable();
            $table->timestamps();
        });

        Schema::create('business_settings', function (Blueprint $table) {
            $table->id();
            $table->string('key')->unique();
            $table->text('value')->nullable();
            $table->timestamps();
        });

        Schema::create('addon_settings', function (Blueprint $table) {
            $table->id();
            $table->string('key_name');
            $table->string('settings_type');
            $table->string('mode')->default('test');
            $table->longText('test_values')->nullable();
            $table->longText('live_values')->nullable();
            $table->boolean('is_active')->default(true);
            $table->timestamps();
        });

        Schema::create('stores', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->string('slug')->nullable();
            $table->unsignedBigInteger('vendor_id');
            $table->decimal('comission', 8, 2)->nullable();
            $table->string('store_business_model')->default('commission');
            $table->string('telr_split_id', 64)->nullable();
            $table->string('telr_account_id', 64)->nullable();
            $table->boolean('telr_payout_enabled')->default(false);
            $table->timestamps();
        });

        Schema::create('orders', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('store_id');
            $table->unsignedBigInteger('user_id')->nullable();
            $table->decimal('order_amount', 24, 3)->default(0);
            $table->decimal('partially_paid_amount', 24, 3)->default(0);
            $table->string('payment_method')->default('telr');
            $table->string('payment_status')->default('paid');
            $table->boolean('telr_split_applied')->default(false);
            $table->decimal('telr_split_vendor_amount', 24, 3)->nullable();
            $table->timestamps();
        });

        Schema::create('order_references', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('order_id');
            $table->timestamps();
        });

        Schema::create('payment_requests', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->decimal('payment_amount', 24, 3)->default(0);
            $table->string('currency_code', 10)->default('AED');
            $table->string('payment_method')->default('telr');
            $table->string('transaction_id')->nullable();
            $table->string('telr_split_id', 64)->nullable();
            $table->decimal('telr_split_platform_amount', 24, 3)->nullable();
            $table->decimal('telr_split_vendor_amount', 24, 3)->nullable();
            $table->json('telr_split_payload')->nullable();
            $table->boolean('is_paid')->default(false);
            $table->timestamps();
        });

        Schema::create('telr_account_debits', function (Blueprint $table) {
            $table->id();
            $table->string('idempotency_key', 128)->unique();
            $table->unsignedBigInteger('order_id')->nullable();
            $table->unsignedBigInteger('store_id')->nullable();
            $table->unsignedBigInteger('vendor_id')->nullable();
            $table->string('telr_account_id', 64);
            $table->decimal('amount', 24, 3);
            $table->string('currency', 10)->default('AED');
            $table->string('notes', 255)->nullable();
            $table->string('trigger_type', 32)->default('manual_admin');
            $table->string('status', 32)->default('pending');
            $table->string('credit_account_id', 64)->nullable();
            $table->decimal('credit_balance_after', 24, 3)->nullable();
            $table->decimal('debit_balance_after', 24, 3)->nullable();
            $table->string('error_code', 64)->nullable();
            $table->text('error_message')->nullable();
            $table->longText('raw_response')->nullable();
            $table->unsignedBigInteger('initiated_by_admin_id')->nullable();
            $table->timestamp('debited_at')->nullable();
            $table->timestamps();
        });
    }

    public function test_calculate_vendor_split_returns_exact_breakdown_and_order_json_payload(): void
    {
        BusinessSetting::create(['key' => 'telr_auto_payout_status', 'value' => '1']);

        $store = new Store();
        $store->name = 'Res1 Testing';
        $store->vendor_id = 8;
        $store->comission = 15;
        $store->telr_split_id = '80000';
        $store->telr_account_id = '32423';
        $store->telr_payout_enabled = true;
        $store->save();

        // Subtotal 100 AED (15% commission = 15 AED) + 2.50 platform fees = 17.50 platform, 85.00 vendor
        $calc = TelrPaymentService::calculateVendorSplit($store, 100.0, 2.5, 102.5);
        $this->assertNotNull($calc);
        $this->assertSame(80000, $calc['split_id']);
        $this->assertSame(17.5, $calc['platform_amount']);
        $this->assertSame(85.0, $calc['vendor_amount']);
        $this->assertSame([
            ['id' => 0, 'type' => 'flat', 'value' => '17.50'],
            ['id' => 80000, 'type' => 'remaining'],
        ], $calc['splits']);

        // Verify order.json createPayload embeds splits cleanly
        $payment = new PaymentRequest();
        $payment->id = '11111111-1111-1111-1111-111111111111';
        $payment->payment_amount = 102.5;
        $payment->currency_code = 'AED';

        $service = new TelrPaymentService([
            'store_id' => '36034',
            'authkey' => 'test-auth-key',
            'mode' => 'test',
        ]);
        $payload = $service->createPayload($payment, [
            'authorised' => 'https://example.com/ok',
            'declined' => 'https://example.com/no',
            'cancelled' => 'https://example.com/cancel',
        ], null, $calc['splits']);

        $this->assertSame(1, $payload['order']['test']);
        $this->assertSame($calc['splits'], $payload['splits']);
    }

    public function test_mobile_checkout_falls_back_to_hosted_order_json_when_split_is_active(): void
    {
        BusinessSetting::create(['key' => 'telr_auto_payout_status', 'value' => '1']);
        DB::table('addon_settings')->insert([
            'key_name' => 'telr',
            'settings_type' => 'payment_config',
            'mode' => 'test',
            'test_values' => json_encode([
                'status' => '1',
                'store_id' => '36034',
                'authkey' => 'test-auth-key',
                'mobile_api_key' => 'test-mobile-key',
            ]),
            'is_active' => 1,
        ]);

        $store = new Store();
        $store->name = 'Split Store';
        $store->vendor_id = 12;
        $store->comission = 20;
        $store->telr_split_id = '80000';
        $store->telr_account_id = '32423';
        $store->telr_payout_enabled = true;
        $store->save();

        $order = new Order();
        $order->store_id = $store->id;
        $order->order_amount = 100.0;
        $order->partially_paid_amount = 0;
        $order->save();

        Http::fake();

        $mobile = new TelrMobileCheckout();
        $result = $mobile->prepare($order, Request::create('/api/v1/customer/order/place', 'POST'));

        // Must return null so app routes through hosted /payment-mobile (order.json) with splits
        $this->assertNull($result);
        Http::assertNothingSent();
    }

    public function test_submerchant_debit_api_succeeds_and_is_idempotent(): void
    {
        $store = new Store();
        $store->name = 'Res1 Testing';
        $store->vendor_id = 8;
        $store->telr_split_id = '80000';
        $store->telr_account_id = '32423';
        $store->telr_payout_enabled = true;
        $store->save();

        $order = new Order();
        $order->store_id = $store->id;
        $order->order_amount = 100.0;
        $order->payment_method = 'telr';
        $order->payment_status = 'paid';
        $order->telr_split_applied = true;
        $order->telr_split_vendor_amount = 85.0;
        $order->save();

        Http::fake([
            'https://secure.telr.com/api/v1/accounts/32423/debit' => Http::response([
                'credit' => ['accountId' => 23422, 'balance' => 1085.5],
                'debit' => ['accountId' => 32423, 'balance' => 90.5],
            ], 201),
        ]);

        $api = new TelrAccountsApiService([
            'merchant_id' => '36034',
            'service_api_key' => 'secret-key',
        ]);
        $service = new TelrSubMerchantDebitService($api);

        $first = $service->debitForCancelledOrRefundedOrder($order, TelrAccountDebit::TRIGGER_ORDER_CANCEL);
        $this->assertNotNull($first);
        $this->assertSame(TelrAccountDebit::STATUS_SUCCEEDED, $first->status);
        $this->assertSame('23422', $first->credit_account_id);
        $this->assertEquals(1085.5, $first->credit_balance_after);
        $this->assertEquals(90.5, $first->debit_balance_after);
        $this->assertNotNull($first->debited_at);

        // Second call (e.g. duplicate cancel/refund) must NOT hit Telr again
        $second = $service->debitForCancelledOrRefundedOrder($order, TelrAccountDebit::TRIGGER_ORDER_REFUND);
        $this->assertSame($first->id, $second->id);
        Http::assertSentCount(1);
        Http::assertSent(function ($request) {
            return $request->url() === 'https://secure.telr.com/api/v1/accounts/32423/debit'
                && $request->method() === 'POST'
                && (float) $request['amount'] === 85.0
                && str_contains((string) $request['notes'], 'cancellation recovery');
        });
    }

    public function test_failed_debit_is_logged_safely_and_can_be_retried(): void
    {
        $store = new Store();
        $store->name = 'Res1 Testing';
        $store->vendor_id = 8;
        $store->telr_split_id = '80000';
        $store->telr_account_id = '32423';
        $store->telr_payout_enabled = true;
        $store->save();

        $order = new Order();
        $order->store_id = $store->id;
        $order->order_amount = 50.0;
        $order->payment_method = 'telr';
        $order->payment_status = 'paid';
        $order->telr_split_applied = true;
        $order->telr_split_vendor_amount = 42.5;
        $order->save();

        Http::fake([
            'https://secure.telr.com/api/v1/accounts/32423/debit' => Http::sequence()
                ->push(['error' => ['code' => 403, 'message' => 'Insufficient sub-merchant balance']], 403)
                ->push([
                    'credit' => ['accountId' => 23422, 'balance' => 542.5],
                    'debit' => ['accountId' => 32423, 'balance' => 10.0],
                ], 201),
        ]);

        $api = new TelrAccountsApiService([
            'merchant_id' => '36034',
            'service_api_key' => 'secret-key',
        ]);
        $service = new TelrSubMerchantDebitService($api);

        $failed = $service->debitForCancelledOrRefundedOrder($order, TelrAccountDebit::TRIGGER_ORDER_CANCEL);
        $this->assertSame(TelrAccountDebit::STATUS_FAILED, $failed->status);
        $this->assertStringContainsString('Insufficient sub-merchant balance', (string) $failed->error_message);

        $retried = $service->retryFailedDebit($failed, 1);
        $this->assertSame(TelrAccountDebit::STATUS_SUCCEEDED, $retried->status);
        $this->assertEquals(10.0, $retried->debit_balance_after);
        $this->assertSame(1, $retried->initiated_by_admin_id);
    }

    public function test_non_split_order_does_not_trigger_submerchant_debit(): void
    {
        $store = new Store();
        $store->name = 'Legacy Store';
        $store->vendor_id = 9;
        $store->save();

        $order = new Order();
        $order->store_id = $store->id;
        $order->order_amount = 50.0;
        $order->payment_method = 'telr';
        $order->payment_status = 'paid';
        $order->telr_split_applied = false;
        $order->save();

        Http::fake();
        $api = new TelrAccountsApiService(['merchant_id' => '36034', 'service_api_key' => 'secret']);
        $service = new TelrSubMerchantDebitService($api);

        $this->assertNull($service->debitForCancelledOrRefundedOrder($order));
        Http::assertNothingSent();
    }

    public function test_telr_remote_xml_card_refund_succeeds_and_handles_decline(): void
    {
        Http::fake([
            'https://secure.telr.com/gateway/remote.xml' => Http::sequence()
                ->push('<?xml version="1.0" encoding="UTF-8"?><remote><auth><status>A</status><tranref>030142099999</tranref><message>Authorised</message></auth></remote>', 200)
                ->push('<?xml version="1.0" encoding="UTF-8"?><remote><auth><status>D</status><message>Remote API not enabled</message></auth></remote>', 200),
        ]);

        $service = new TelrPaymentService([
            'store_id' => '36034',
            'authkey' => 'hosted-key',
            'remote_api_key' => 'remote-secret-key',
            'mode' => 'test',
        ]);

        $ok = $service->refundTransaction('030142095064', 52.0, 'AED');
        $this->assertTrue($ok['success']);
        $this->assertSame('A', $ok['status']);
        $this->assertSame('030142099999', $ok['tranref']);
        $this->assertSame('Authorised', $ok['message']);

        Http::assertSent(function ($request) {
            $body = $request->body();

            return $request->url() === 'https://secure.telr.com/gateway/remote.xml'
                && str_contains($body, '<store>36034</store>')
                && str_contains($body, '<key>remote-secret-key</key>')
                && str_contains($body, '<type>refund</type>')
                && str_contains($body, '<amount>52.00</amount>')
                && str_contains($body, '<ref>030142095064</ref>')
                && str_contains($body, '<test>1</test>');
        });

        $declined = $service->refundTransaction('030142095064', 52.0, 'AED');
        $this->assertFalse($declined['success']);
        $this->assertSame('D', $declined['status']);
        $this->assertSame('Remote API not enabled', $declined['message']);
    }
}
