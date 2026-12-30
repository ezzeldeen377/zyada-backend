<?php

namespace Tests\Feature;

use App\CentralLogics\OrderLogic;
use App\Models\Admin;
use App\Models\AdminWallet;
use App\Models\BusinessSetting;
use App\Models\Order;
use App\Models\OrderTransaction;
use App\Models\Store;
use App\Models\StoreWallet;
use App\Models\TelrAccountDebit;
use App\Models\Vendor;
use App\Services\TelrAccountsApiService;
use App\Services\TelrPaymentService;
use App\Services\TelrSubMerchantDebitService;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class StoreCustomCommissionTest extends TestCase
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

        Schema::create('users', function (Blueprint $table) {
            $table->id();
            $table->string('f_name')->default('Customer');
            $table->string('email')->default('c@zyada.app');
            $table->unsignedBigInteger('ref_by')->nullable();
            $table->integer('order_count')->default(0);
            $table->timestamps();
        });

        Schema::create('admins', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('role_id')->default(1);
            $table->string('f_name')->default('Admin');
            $table->string('email')->default('admin@zyada.app');
            $table->timestamps();
        });

        Schema::create('admin_wallets', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('admin_id');
            $table->decimal('total_commission_earning', 24, 3)->default(0);
            $table->decimal('digital_received', 24, 3)->default(0);
            $table->decimal('manual_received', 24, 3)->default(0);
            $table->decimal('delivery_charge', 24, 3)->default(0);
            $table->timestamps();
        });

        Schema::create('vendors', function (Blueprint $table) {
            $table->id();
            $table->string('f_name')->default('Vendor');
            $table->string('l_name')->default('Owner');
            $table->string('email')->default('v@zyada.app');
            $table->timestamps();
        });

        Schema::create('stores', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->string('slug')->nullable();
            $table->unsignedBigInteger('vendor_id');
            $table->unsignedBigInteger('module_id')->default(1);
            $table->unsignedBigInteger('zone_id')->default(1);
            $table->decimal('comission', 8, 2)->nullable();
            $table->string('store_business_model')->default('commission');
            $table->boolean('sub_self_delivery')->default(false);
            $table->string('telr_split_id', 64)->nullable();
            $table->string('telr_account_id', 64)->nullable();
            $table->boolean('telr_payout_enabled')->default(false);
            $table->string('store_contract_pdf')->nullable();
            $table->timestamp('store_contract_accepted_at')->nullable();
            $table->string('store_contract_template_accepted')->nullable();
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
            $table->unsignedBigInteger('user_id')->default(1);
            $table->unsignedBigInteger('module_id')->default(1);
            $table->unsignedBigInteger('zone_id')->default(1);
            $table->unsignedBigInteger('delivery_man_id')->nullable();
            $table->string('order_type')->default('take_away');
            $table->string('order_status')->default('delivered');
            $table->string('payment_method')->default('telr');
            $table->string('payment_status')->default('paid');
            $table->decimal('order_amount', 24, 3)->default(0);
            $table->decimal('additional_charge', 24, 3)->default(0);
            $table->decimal('digital_payment_fee', 24, 3)->default(0);
            $table->decimal('extra_packaging_amount', 24, 3)->default(0);
            $table->decimal('delivery_charge', 24, 3)->default(0);
            $table->decimal('original_delivery_charge', 24, 3)->default(0);
            $table->decimal('total_tax_amount', 24, 3)->default(0);
            $table->decimal('dm_tips', 24, 3)->default(0);
            $table->decimal('coupon_discount_amount', 24, 3)->default(0);
            $table->decimal('store_discount_amount', 24, 3)->default(0);
            $table->decimal('flash_admin_discount_amount', 24, 3)->default(0);
            $table->decimal('flash_store_discount_amount', 24, 3)->default(0);
            $table->decimal('ref_bonus_amount', 24, 3)->default(0);
            $table->decimal('partially_paid_amount', 24, 3)->default(0);
            $table->string('free_delivery_by')->nullable();
            $table->string('coupon_created_by')->nullable();
            $table->string('discount_on_product_by')->nullable();
            $table->boolean('telr_split_applied')->default(false);
            $table->decimal('telr_split_vendor_amount', 24, 3)->nullable();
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

        Schema::create('order_references', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('order_id');
            $table->timestamps();
        });

        Schema::create('order_payments', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('order_id');
            $table->decimal('amount', 24, 3)->default(0);
            $table->string('payment_status')->default('paid');
            $table->string('payment_method')->default('telr');
            $table->timestamps();
        });

        Schema::create('order_transactions', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('vendor_id')->nullable();
            $table->unsignedBigInteger('delivery_man_id')->nullable();
            $table->unsignedBigInteger('order_id');
            $table->decimal('order_amount', 24, 3)->default(0);
            $table->decimal('store_amount', 24, 3)->default(0);
            $table->decimal('admin_commission', 24, 3)->default(0);
            $table->decimal('delivery_charge', 24, 3)->default(0);
            $table->decimal('original_delivery_charge', 24, 3)->default(0);
            $table->decimal('tax', 24, 3)->default(0);
            $table->string('received_by')->default('admin');
            $table->unsignedBigInteger('zone_id')->default(1);
            $table->unsignedBigInteger('module_id')->default(1);
            $table->decimal('admin_expense', 24, 3)->default(0);
            $table->decimal('store_expense', 24, 3)->default(0);
            $table->decimal('discount_amount_by_store', 24, 3)->default(0);
            $table->decimal('additional_charge', 24, 3)->default(0);
            $table->decimal('digital_payment_fee', 24, 3)->default(0);
            $table->decimal('extra_packaging_amount', 24, 3)->default(0);
            $table->decimal('ref_bonus_amount', 24, 3)->default(0);
            $table->decimal('commission_percentage', 8, 2)->default(0);
            $table->boolean('is_subscribed')->default(false);
            $table->boolean('is_subscription')->default(false);
            $table->decimal('dm_tips', 24, 3)->default(0);
            $table->decimal('delivery_fee_comission', 24, 3)->default(0);
            $table->decimal('admin_net_income', 24, 3)->default(0);
            $table->decimal('store_net_income', 24, 3)->default(0);
            $table->string('status')->nullable();
            $table->timestamps();
        });

        Schema::create('cash_back_histories', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('order_id');
            $table->timestamps();
        });

        Schema::create('store_subscriptions', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('store_id');
            $table->boolean('status')->default(0);
            $table->timestamps();
        });

        BusinessSetting::create(['key' => 'admin_commission', 'value' => '25']);
        BusinessSetting::create(['key' => 'dm_tips_status', 'value' => '0']);
        BusinessSetting::create(['key' => 'delivery_charge_comission', 'value' => '0']);
        BusinessSetting::create(['key' => 'telr_auto_payout_status', 'value' => '1']);
        BusinessSetting::create(['key' => 'ref_earning_status', 'value' => '0']);
        BusinessSetting::create(['key' => 'ref_earning_exchange_rate', 'value' => '0']);
        BusinessSetting::create(['key' => 'loyalty_point_status', 'value' => '0']);
        BusinessSetting::create(['key' => 'loyalty_point_item_purchase_point', 'value' => '0']);

        $admin = new Admin();
        $admin->role_id = 1;
        $admin->save();
    }

    private function createStoreWithCommission(?float $commission): Store
    {
        $vendor = new Vendor();
        $vendor->save();

        $store = new Store();
        $store->name = 'Store ' . ($commission === null ? 'Default' : $commission);
        $store->vendor_id = $vendor->id;
        $store->comission = $commission;
        $store->store_business_model = 'commission';
        $store->telr_split_id = '80000';
        $store->telr_account_id = '32423';
        $store->telr_payout_enabled = true;
        $store->save();

        return $store;
    }

    public function test_default_25_percent_commission_applies_to_orders_wallets_and_telr_splits(): void
    {
        $store = $this->createStoreWithCommission(null);
        $this->assertSame(25.0, $store->effectiveCommissionPercentage());

        // 1. Telr split for 200 AED subtotal + 3.00 platform fee = 203.00 total
        $split = TelrPaymentService::calculateVendorSplit($store, 200.0, 3.0, 203.0);
        $this->assertSame(53.0, $split['platform_amount']); // 25% of 200 (50) + 3 fee
        $this->assertSame(150.0, $split['vendor_amount']);

        // 2. OrderLogic::create_transaction()
        $order = new Order();
        $order->store_id = $store->id;
        $order->order_amount = 203.0;
        $order->digital_payment_fee = 3.0;
        $order->save();

        $this->assertTrue(OrderLogic::create_transaction($order->fresh(), 'admin'));

        $tx = OrderTransaction::where('order_id', $order->id)->firstOrFail();
        $this->assertEquals(25.0, (float) $tx->commission_percentage);
        $this->assertEquals(53.0, (float) $tx->admin_commission);
        $this->assertEquals(150.0, (float) $tx->store_amount);

        $wallet = StoreWallet::where('vendor_id', $store->vendor_id)->firstOrFail();
        $this->assertEquals(150.0, (float) $wallet->total_earning);
    }

    public function test_custom_per_store_commission_overrides_default_across_orders_reports_and_telr_splits(): void
    {
        $store = $this->createStoreWithCommission(12.5);
        $this->assertSame(12.5, $store->effectiveCommissionPercentage());

        // 1. Telr split for 200 AED subtotal + 3.00 platform fee = 203.00 total
        // 12.5% of 200 = 25.00 + 3.00 fee = 28.00 platform, 175.00 vendor
        $split = TelrPaymentService::calculateVendorSplit($store, 200.0, 3.0, 203.0);
        $this->assertSame(28.0, $split['platform_amount']);
        $this->assertSame(175.0, $split['vendor_amount']);
        $this->assertSame([
            ['id' => 0, 'type' => 'flat', 'value' => '28.00'],
            ['id' => 80000, 'type' => 'remaining'],
        ], $split['splits']);

        // 2. OrderLogic::create_transaction()
        $order = new Order();
        $order->store_id = $store->id;
        $order->order_amount = 203.0;
        $order->digital_payment_fee = 3.0;
        $order->save();

        $this->assertTrue(OrderLogic::create_transaction($order->fresh(), 'admin'));

        $tx = OrderTransaction::where('order_id', $order->id)->firstOrFail();
        $this->assertEquals(12.5, (float) $tx->commission_percentage);
        $this->assertEquals(28.0, (float) $tx->admin_commission);
        $this->assertEquals(175.0, (float) $tx->store_amount);

        $wallet = StoreWallet::where('vendor_id', $store->vendor_id)->firstOrFail();
        $this->assertEquals(175.0, (float) $wallet->total_earning);

        $adminWallet = AdminWallet::firstOrFail();
        $this->assertEquals(28.0, (float) $adminWallet->total_commission_earning);
    }

    public function test_zero_percent_custom_commission_does_not_fallback_to_default_25(): void
    {
        $store = $this->createStoreWithCommission(0.0);
        $this->assertSame(0.0, $store->effectiveCommissionPercentage());

        // 0% commission + 0 fees -> 100% goes to vendor
        $split = TelrPaymentService::calculateVendorSplit($store, 200.0, 0.0, 200.0);
        $this->assertSame(0.0, $split['platform_amount']);
        $this->assertSame(200.0, $split['vendor_amount']);
        $this->assertSame([
            ['id' => 80000, 'type' => 'percentage', 'value' => '100'],
        ], $split['splits']);

        $order = new Order();
        $order->store_id = $store->id;
        $order->order_amount = 200.0;
        $order->save();

        $this->assertTrue(OrderLogic::create_transaction($order->fresh(), 'admin'));

        $tx = OrderTransaction::where('order_id', $order->id)->firstOrFail();
        $this->assertEquals(0.0, (float) $tx->commission_percentage);
        $this->assertEquals(0.0, (float) $tx->admin_commission);
        $this->assertEquals(200.0, (float) $tx->store_amount);
    }

    public function test_refund_delivered_split_order_reverses_wallets_and_debits_telr_submerchant(): void
    {
        $store = $this->createStoreWithCommission(10.0);

        $order = new Order();
        $order->store_id = $store->id;
        $order->order_type = 'take_away';
        $order->order_status = 'delivered';
        $order->payment_method = 'telr';
        $order->payment_status = 'paid';
        $order->order_amount = 102.5;
        $order->digital_payment_fee = 2.5;
        $order->telr_split_applied = true;
        $order->telr_split_vendor_amount = 90.0;
        $order->save();

        // 1. Delivery creates transaction (10% of 100 = 10 + 2.5 fee = 12.5 admin, 90.0 store)
        $this->assertTrue(OrderLogic::create_transaction($order->fresh(), 'admin'));
        $this->assertEquals(90.0, (float) StoreWallet::where('vendor_id', $store->vendor_id)->first()->total_earning);
        $this->assertEquals(12.5, (float) AdminWallet::first()->total_commission_earning);
        $this->assertEquals(102.5, (float) AdminWallet::first()->digital_received);

        // 2. Bind fake Telr Debit API and execute refund_order()
        Http::fake([
            'https://secure.telr.com/api/v1/accounts/32423/debit' => Http::response([
                'credit' => ['accountId' => 23422, 'balance' => 1090.0],
                'debit' => ['accountId' => 32423, 'balance' => 10.0],
            ], 201),
        ]);
        $this->app->instance(
            TelrSubMerchantDebitService::class,
            new TelrSubMerchantDebitService(new TelrAccountsApiService([
                'merchant_id' => '36034',
                'service_api_key' => 'secret-key',
            ]))
        );

        $this->assertTrue(OrderLogic::refund_order($order->fresh()));

        // 3. Verify wallets & transaction reversed cleanly (digital_received, NOT manual_received!)
        $tx = OrderTransaction::where('order_id', $order->id)->firstOrFail();
        $this->assertSame('refunded_without_delivery_charge', $tx->status);
        $this->assertEquals(0.0, (float) StoreWallet::where('vendor_id', $store->vendor_id)->first()->total_earning);
        $this->assertEquals(0.0, (float) AdminWallet::first()->total_commission_earning);
        $this->assertEquals(2.5, (float) AdminWallet::first()->digital_received); // 102.5 - 100.0 refund
        $this->assertEquals(0.0, (float) AdminWallet::first()->manual_received);

        // 4. Verify Telr Sub-Merchant Debit API was called for exact 90.00 AED vendor split share
        $debit = TelrAccountDebit::where('order_id', $order->id)->firstOrFail();
        $this->assertSame(TelrAccountDebit::STATUS_SUCCEEDED, $debit->status);
        $this->assertSame(TelrAccountDebit::TRIGGER_ORDER_REFUND, $debit->trigger_type);
        $this->assertEquals(90.0, (float) $debit->amount);
        $this->assertEquals(10.0, (float) $debit->debit_balance_after);
    }
}
