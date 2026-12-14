<?php

namespace App\Providers;

use App\Models\Advertisement;
use App\Models\Banner;
use App\Models\Box;
use App\Models\BusinessSetting;
use App\Models\Campaign;
use App\Models\Category;
use App\Models\Currency;
use App\Models\DataSetting;
use App\Models\Discount;
use App\Models\Item;
use App\Models\ItemCampaign;
use App\Models\Module;
use App\Models\ModuleWiseBanner;
use App\Models\PriorityList;
use App\Models\Setting;
use App\Models\SocialMedia;
use App\Models\Store;
use App\Models\Zone;
use App\Support\ApiCache;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\ServiceProvider;

class CacheInvalidationServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        //
    }

    public function boot(): void
    {
        $invalidateSettings = static function (): void {
            ApiCache::bump('settings');
            Cache::forget('app_boot_config_payload');
            Cache::forget('app_payment_publish_status');
            Cache::forget('business_settings_all_data');
            Cache::forget('priority_settings_all_data');
            Cache::forget('business_settings_config_keys');
            Cache::forget('business_settings_currency_symbol');
            Cache::forget('data_settings_flutter_landing_page');
        };

        foreach ([BusinessSetting::class, Setting::class, DataSetting::class, Currency::class, SocialMedia::class, PriorityList::class] as $modelClass) {
            $modelClass::saved($invalidateSettings);
            $modelClass::deleted($invalidateSettings);
        }

        $invalidateModule = static function ($module): void {
            ApiCache::bump('modules', 'settings');
            if ($module && isset($module->id)) {
                Cache::forget('module_by_id_' . $module->id);
            }
            Cache::forget('module_config');
        };
        Module::saved($invalidateModule);
        Module::deleted($invalidateModule);

        $bindGroup = static function (string $modelClass, array $groups): void {
            $handler = static function () use ($groups): void {
                ApiCache::bump(...$groups);
            };
            $modelClass::saved($handler);
            $modelClass::deleted($handler);
        };

        $bindGroup(Zone::class, ['zones', 'modules', 'stores']);
        $bindGroup(Category::class, ['categories']);
        $bindGroup(Banner::class, ['banners']);
        $bindGroup(ModuleWiseBanner::class, ['banners']);
        $bindGroup(Campaign::class, ['campaigns', 'banners']);
        $bindGroup(ItemCampaign::class, ['campaigns']);
        $bindGroup(Store::class, ['stores', 'banners', 'items', 'boxes']);
        $bindGroup(Discount::class, ['stores', 'items']);
        $bindGroup(Item::class, ['items', 'banners']);
        $bindGroup(Box::class, ['boxes']);
        $bindGroup(Advertisement::class, ['ads']);
    }
}
