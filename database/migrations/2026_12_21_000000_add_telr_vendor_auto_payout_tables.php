<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('stores')) {
            Schema::table('stores', function (Blueprint $table) {
                if (! Schema::hasColumn('stores', 'telr_split_id')) {
                    $table->string('telr_split_id', 64)->nullable()->index();
                }
                if (! Schema::hasColumn('stores', 'telr_account_id')) {
                    $table->string('telr_account_id', 64)->nullable()->index();
                }
                if (! Schema::hasColumn('stores', 'telr_payout_enabled')) {
                    $table->boolean('telr_payout_enabled')->default(false);
                }
                if (! Schema::hasColumn('stores', 'telr_linked_by_admin_id')) {
                    $table->unsignedBigInteger('telr_linked_by_admin_id')->nullable();
                }
                if (! Schema::hasColumn('stores', 'telr_linked_at')) {
                    $table->timestamp('telr_linked_at')->nullable();
                }
            });
        }

        if (! Schema::hasTable('telr_vendor_payouts')) {
            Schema::create('telr_vendor_payouts', function (Blueprint $table) {
                $table->id();
                $table->string('telr_payout_id', 128)->unique();
                $table->unsignedBigInteger('store_id')->nullable()->index();
                $table->unsignedBigInteger('vendor_id')->nullable()->index();
                $table->string('telr_account_id', 64)->index();
                $table->decimal('webhook_amount', 24, 3)->nullable();
                $table->decimal('verified_amount', 24, 3)->nullable();
                $table->string('currency', 10)->default('AED');
                $table->string('status', 40)->default('received')->index();
                $table->text('mismatch_reason')->nullable();
                $table->timestamp('telr_payout_date')->nullable();
                $table->json('verified_transaction_refs')->nullable();
                $table->unsignedBigInteger('withdraw_request_id')->nullable()->index();
                $table->longText('raw_webhook_payload')->nullable();
                $table->longText('raw_api_verification_payload')->nullable();
                $table->timestamp('deducted_at')->nullable();
                $table->timestamps();
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('telr_vendor_payouts');

        if (Schema::hasTable('stores')) {
            Schema::table('stores', function (Blueprint $table) {
                $cols = array_values(array_filter([
                    'telr_split_id',
                    'telr_account_id',
                    'telr_payout_enabled',
                    'telr_linked_by_admin_id',
                    'telr_linked_at',
                ], static fn (string $c): bool => Schema::hasColumn('stores', $c)));

                if (! empty($cols)) {
                    $table->dropColumn($cols);
                }
            });
        }
    }
};
