<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('payment_requests')) {
            Schema::table('payment_requests', function (Blueprint $table) {
                if (! Schema::hasColumn('payment_requests', 'telr_split_id')) {
                    $table->string('telr_split_id', 64)->nullable()->index();
                }
                if (! Schema::hasColumn('payment_requests', 'telr_split_platform_amount')) {
                    $table->decimal('telr_split_platform_amount', 24, 3)->nullable();
                }
                if (! Schema::hasColumn('payment_requests', 'telr_split_vendor_amount')) {
                    $table->decimal('telr_split_vendor_amount', 24, 3)->nullable();
                }
                if (! Schema::hasColumn('payment_requests', 'telr_split_payload')) {
                    $table->json('telr_split_payload')->nullable();
                }
            });
        }

        if (Schema::hasTable('orders')) {
            Schema::table('orders', function (Blueprint $table) {
                if (! Schema::hasColumn('orders', 'telr_split_applied')) {
                    $table->boolean('telr_split_applied')->default(false)->index();
                }
                if (! Schema::hasColumn('orders', 'telr_split_vendor_amount')) {
                    $table->decimal('telr_split_vendor_amount', 24, 3)->nullable();
                }
            });
        }

        if (! Schema::hasTable('telr_account_debits')) {
            Schema::create('telr_account_debits', function (Blueprint $table) {
                $table->id();
                $table->string('idempotency_key', 128)->unique();
                $table->unsignedBigInteger('order_id')->nullable()->index();
                $table->unsignedBigInteger('store_id')->nullable()->index();
                $table->unsignedBigInteger('vendor_id')->nullable()->index();
                $table->string('telr_account_id', 64)->index();
                $table->decimal('amount', 24, 3);
                $table->string('currency', 10)->default('AED');
                $table->string('notes', 255)->nullable();
                $table->string('trigger_type', 32)->default('manual_admin')->index();
                $table->string('status', 32)->default('pending')->index();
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
    }

    public function down(): void
    {
        Schema::dropIfExists('telr_account_debits');

        if (Schema::hasTable('orders')) {
            Schema::table('orders', function (Blueprint $table) {
                $cols = array_values(array_filter(
                    ['telr_split_applied', 'telr_split_vendor_amount'],
                    static fn (string $c): bool => Schema::hasColumn('orders', $c)
                ));
                if (! empty($cols)) {
                    $table->dropColumn($cols);
                }
            });
        }

        if (Schema::hasTable('payment_requests')) {
            Schema::table('payment_requests', function (Blueprint $table) {
                $cols = array_values(array_filter(
                    ['telr_split_id', 'telr_split_platform_amount', 'telr_split_vendor_amount', 'telr_split_payload'],
                    static fn (string $c): bool => Schema::hasColumn('payment_requests', $c)
                ));
                if (! empty($cols)) {
                    $table->dropColumn($cols);
                }
            });
        }
    }
};
