<?php

namespace Tests\Feature;

use App\Models\BusinessSetting;
use App\Models\Order;
use App\Models\Store;
use App\Models\StoreWallet;
use App\Models\TelrVendorPayout;
use App\Models\WithdrawRequest;
use App\Services\TelrAccountsApiService;
use App\Services\TelrPaymentService;
use App\Services\TelrPayoutVerificationService;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class TelrVendorAutoPayoutTest extends TestCase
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
            $table->unsignedBigInteger('telr_linked_by_admin_id')->nullable();
            $table->timestamp('telr_linked_at')->nullable();
            $table->timestamps();
        });

        Schema::create('store_wallets', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('vendor_id');
            $table->decimal('total_earning', 24, 3)->default(0);
            $table->decimal('total_withdrawn', 24, 3)->default(0);
            $table->decimal('pending_withdraw', 24, 3)->default(0);
            $table->decimal('collected_cash', 24, 3)->default(0);
            $table->timestamps();
        });

        Schema::create('orders', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('store_id');
            $table->decimal('order_amount', 24, 3)->default(0);
            $table->string('transaction_reference')->nullable();
            $table->timestamps();
        });

        Schema::create('order_references', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('order_id');
            $table->timestamps();
        });

        Schema::create('withdraw_requests', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('vendor_id');
            $table->decimal('amount', 24, 3)->default(0);
            $table->tinyInteger('approved')->default(0);
            $table->text('transaction_note')->nullable();
            $table->timestamps();
        });

        Schema::create('telr_vendor_payouts', function (Blueprint $table) {
            $table->id();
            $table->string('telr_payout_id', 128)->unique();
            $table->unsignedBigInteger('store_id')->nullable();
            $table->unsignedBigInteger('vendor_id')->nullable();
            $table->string('telr_account_id', 64);
            $table->decimal('webhook_amount', 24, 3)->nullable();
            $table->decimal('verified_amount', 24, 3)->nullable();
            $table->string('currency', 10)->default('AED');
            $table->string('status', 40)->default('received');
            $table->text('mismatch_reason')->nullable();
            $table->timestamp('telr_payout_date')->nullable();
            $table->json('verified_transaction_refs')->nullable();
            $table->unsignedBigInteger('withdraw_request_id')->nullable();
            $table->longText('raw_webhook_payload')->nullable();
            $table->longText('raw_api_verification_payload')->nullable();
            $table->timestamp('deducted_at')->nullable();
            $table->timestamps();
        });
    }

    public function test_store_telr_fields_are_not_mass_assignable_by_vendors(): void
    {
        $store = new Store();
        $store->fill([
            'name' => 'Test Store',
            'telr_split_id' => '9999',
            'telr_account_id' => 'ACC-HACK',
            'telr_payout_enabled' => true,
        ]);

        $this->assertNull($store->telr_split_id);
        $this->assertNull($store->telr_account_id);
        $this->assertNull($store->getAttributes()['telr_payout_enabled'] ?? null);
    }

    public function test_global_switch_controls_checkout_splits_and_reverts_cleanly_when_off(): void
    {
        $store = new Store();
        $store->name = 'Alghawas';
        $store->vendor_id = 10;
        $store->comission = 20;
        $store->telr_split_id = '1001';
        $store->telr_account_id = 'ACC-1001';
        $store->telr_payout_enabled = true;
        $store->save();

        // Global switch OFF -> returns empty splits (legacy flow)
        BusinessSetting::create(['key' => 'telr_auto_payout_status', 'value' => '0']);
        $this->assertSame([], TelrPaymentService::buildVendorSplits($store, 100.0, 2.5, 102.5));
        $this->assertFalse(TelrAccountsApiService::isStoreAutoPayoutActive($store));

        // Global switch ON -> builds exact id:0 flat share + sub-merchant remaining
        BusinessSetting::where('key', 'telr_auto_payout_status')->update(['value' => '1']);
        $splits = TelrPaymentService::buildVendorSplits($store, 100.0, 2.5, 102.5);
        $this->assertSame([
            ['id' => 0, 'type' => 'flat', 'value' => '22.50'],
            ['id' => 1001, 'type' => 'remaining'],
        ], $splits);
        $this->assertTrue(TelrAccountsApiService::isStoreAutoPayoutActive($store));
    }

    public function test_zero_trust_payout_verification_deducts_wallet_once_and_prevents_double_deduction(): void
    {
        BusinessSetting::create(['key' => 'telr_auto_payout_status', 'value' => '1']);

        $store = new Store();
        $store->name = 'Alghawas';
        $store->vendor_id = 20;
        $store->telr_split_id = '1002';
        $store->telr_account_id = 'ACC-20';
        $store->telr_payout_enabled = true;
        $store->save();

        $wallet = new StoreWallet();
        $wallet->vendor_id = 20;
        $wallet->total_earning = 500.0;
        $wallet->total_withdrawn = 0.0;
        $wallet->pending_withdraw = 0.0;
        $wallet->collected_cash = 0.0;
        $wallet->save();

        $order = new Order();
        $order->store_id = $store->id;
        $order->order_amount = 100.0;
        $order->transaction_reference = '030140958531';
        $order->save();

        Http::fake([
            'https://secure.telr.com/api/v1/accounts/ACC-20/payouts*' => Http::response([
                'payouts' => [
                    ['id' => 'PO-2026-001', 'status' => 'PAID_OUT', 'amount' => 80.00, 'currency' => 'AED', 'date' => '2026-12-21T01:00:00Z'],
                ],
            ], 200),
            'https://secure.telr.com/api/v1/accounts/ACC-20/payouts/PO-2026-001/transactions' => Http::response([
                'transactions' => [
                    ['tran_ref' => '030140958531', 'SplitAmt' => 80.00],
                ],
            ], 200),
        ]);

        $api = new TelrAccountsApiService([
            'store_id' => '36034',
            'service_api_key' => 'test-key',
            'payout_webhook_secret' => 'sec-123',
        ]);
        $service = new TelrPayoutVerificationService($api);

        // Verify signature check works
        $req = Request::create('/payment/telr/payout-webhook', 'POST', [], [], [], ['HTTP_X_TELR_SECRET' => 'sec-123']);
        $this->assertTrue($service->verifyWebhookRequest($req));

        $first = $service->handleWebhookAlert([
            'payout_id' => 'PO-2026-001',
            'account_id' => 'ACC-20',
            'amount' => 80.00,
            'currency' => 'AED',
        ]);

        $this->assertSame(TelrVendorPayout::STATUS_VERIFIED_DEDUCTED, $first->status);
        $this->assertEquals(80.0, (float) $wallet->fresh()->total_withdrawn);
        $this->assertEquals(420.0, (float) $wallet->fresh()->balance);
        $this->assertSame(1, WithdrawRequest::where('vendor_id', 20)->where('approved', 1)->count());

        // Replay identical webhook -> idempotent, zero double deduction!
        $second = $service->handleWebhookAlert([
            'payout_id' => 'PO-2026-001',
            'account_id' => 'ACC-20',
            'amount' => 80.00,
            'currency' => 'AED',
        ]);

        $this->assertSame(TelrVendorPayout::STATUS_VERIFIED_DEDUCTED, $second->status);
        $this->assertEquals(80.0, (float) $wallet->fresh()->total_withdrawn);
        $this->assertSame(1, WithdrawRequest::where('vendor_id', 20)->count());
    }

    public function test_amount_mismatch_flags_record_and_does_not_deduct_wallet(): void
    {
        BusinessSetting::create(['key' => 'telr_auto_payout_status', 'value' => '1']);

        $store = new Store();
        $store->name = 'Alghawas';
        $store->vendor_id = 30;
        $store->telr_split_id = '1003';
        $store->telr_account_id = 'ACC-30';
        $store->telr_payout_enabled = true;
        $store->save();

        $wallet = new StoreWallet();
        $wallet->vendor_id = 30;
        $wallet->total_earning = 500.0;
        $wallet->total_withdrawn = 0.0;
        $wallet->pending_withdraw = 0.0;
        $wallet->collected_cash = 0.0;
        $wallet->save();

        Http::fake([
            'https://secure.telr.com/api/v1/accounts/ACC-30/payouts*' => Http::response([
                'payouts' => [
                    ['id' => 'PO-MISMATCH', 'status' => 'PAID_OUT', 'amount' => 75.00, 'currency' => 'AED'],
                ],
            ], 200),
        ]);

        $api = new TelrAccountsApiService(['store_id' => '36034', 'service_api_key' => 'test-key']);
        $service = new TelrPayoutVerificationService($api);

        $result = $service->handleWebhookAlert([
            'payout_id' => 'PO-MISMATCH',
            'account_id' => 'ACC-30',
            'amount' => 99.00, // tampered / mismatched webhook amount
            'currency' => 'AED',
        ]);

        $this->assertSame(TelrVendorPayout::STATUS_MISMATCH_FLAGGED, $result->status);
        $this->assertEquals(0.0, (float) $wallet->fresh()->total_withdrawn);
        $this->assertSame(0, WithdrawRequest::where('vendor_id', 30)->count());
    }
}
