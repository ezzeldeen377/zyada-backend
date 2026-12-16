<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    private function addIndexIfMissing(string $table, string $indexName, string $columnsSql): void
    {
        if (!Schema::hasTable($table)) {
            return;
        }

        $exists = DB::select("SHOW INDEX FROM `{$table}` WHERE Key_name = ?", [$indexName]);
        if (!empty($exists)) {
            return;
        }

        try {
            DB::statement("ALTER TABLE `{$table}` ADD INDEX `{$indexName}` ({$columnsSql})");
        } catch (\Throwable $e) {
            // Skip gracefully if column type/version differs across environments
            info("Skipped index {$indexName} on {$table}: " . $e->getMessage());
        }
    }

    private function dropIndexIfExists(string $table, string $indexName): void
    {
        if (!Schema::hasTable($table)) {
            return;
        }

        $exists = DB::select("SHOW INDEX FROM `{$table}` WHERE Key_name = ?", [$indexName]);
        if (empty($exists)) {
            return;
        }

        try {
            DB::statement("ALTER TABLE `{$table}` DROP INDEX `{$indexName}`");
        } catch (\Throwable $e) {
            info("Skipped dropping index {$indexName} on {$table}: " . $e->getMessage());
        }
    }

    public function up(): void
    {
        // payment_requests (previously had 0 indexes)
        $this->addIndexIfMissing('payment_requests', 'idx_payment_requests_id', '`id`(64)');
        $this->addIndexIfMissing('payment_requests', 'idx_payment_requests_attr_lookup', '`attribute`(50), `attribute_id`(50), `payment_method`(50), `is_paid`');
        $this->addIndexIfMissing('payment_requests', 'idx_payment_requests_tx', '`transaction_id`(100)');

        // carts
        $this->addIndexIfMissing('carts', 'idx_carts_user_guest_module', '`user_id`, `is_guest`, `module_id`');

        // orders
        $this->addIndexIfMissing('orders', 'idx_orders_user_guest_status', '`user_id`, `is_guest`, `order_status`(30)');
        $this->addIndexIfMissing('orders', 'idx_orders_store_status', '`store_id`, `order_status`(30)');
        $this->addIndexIfMissing('orders', 'idx_orders_created_at', '`created_at`');

        // order_details
        $this->addIndexIfMissing('order_details', 'idx_order_details_order_id', '`order_id`');
        $this->addIndexIfMissing('order_details', 'idx_order_details_item_id', '`item_id`');

        // stores
        $this->addIndexIfMissing('stores', 'idx_stores_zone_module_status', '`zone_id`, `module_id`, `status`, `active`');
        $this->addIndexIfMissing('stores', 'idx_stores_vendor_id', '`vendor_id`');

        // items
        $this->addIndexIfMissing('items', 'idx_items_module_status_store', '`module_id`, `status`, `is_approved`, `store_id`');
        $this->addIndexIfMissing('items', 'idx_items_recommended_active', '`recommended`, `status`, `is_approved`');

        // business_settings
        $this->addIndexIfMissing('business_settings', 'idx_business_settings_key', '`key`(100)');

        // translations & storages (global scopes on almost every model)
        $this->addIndexIfMissing('translations', 'idx_translations_morph_locale', '`translationable_type`(100), `translationable_id`, `locale`(10)');
        $this->addIndexIfMissing('storages', 'idx_storages_morph', '`data_type`(100), `data_id`(50)');
    }

    public function down(): void
    {
        $this->dropIndexIfExists('payment_requests', 'idx_payment_requests_id');
        $this->dropIndexIfExists('payment_requests', 'idx_payment_requests_attr_lookup');
        $this->dropIndexIfExists('payment_requests', 'idx_payment_requests_tx');
        $this->dropIndexIfExists('carts', 'idx_carts_user_guest_module');
        $this->dropIndexIfExists('orders', 'idx_orders_user_guest_status');
        $this->dropIndexIfExists('orders', 'idx_orders_store_status');
        $this->dropIndexIfExists('orders', 'idx_orders_created_at');
        $this->dropIndexIfExists('order_details', 'idx_order_details_order_id');
        $this->dropIndexIfExists('order_details', 'idx_order_details_item_id');
        $this->dropIndexIfExists('stores', 'idx_stores_zone_module_status');
        $this->dropIndexIfExists('stores', 'idx_stores_vendor_id');
        $this->dropIndexIfExists('items', 'idx_items_module_status_store');
        $this->dropIndexIfExists('items', 'idx_items_recommended_active');
        $this->dropIndexIfExists('business_settings', 'idx_business_settings_key');
        $this->dropIndexIfExists('translations', 'idx_translations_morph_locale');
        $this->dropIndexIfExists('storages', 'idx_storages_morph');
    }
};
