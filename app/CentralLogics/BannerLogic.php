<?php

namespace App\CentralLogics;

use App\Models\Banner;
use App\Models\Item;
use App\Models\Store;
use App\Support\ApiCache;

class BannerLogic
{
    public static function get_banners($zone_id, $featured = false)
    {
        $zone_id_arr = Helpers::format_zone_id($zone_id);
        $moduleData = config('module.current_module_data');
        $moduleId = isset($moduleData['id']) ? $moduleData['id'] : 'default';
        $cacheSuffix = 'formatted_' . implode(',', $zone_id_arr) . '_' . ($featured ? '1' : '0') . '_' . $moduleId . '_' . app()->getLocale();

        return ApiCache::remember('banners', $cacheSuffix, 600, function () use ($zone_id_arr, $featured, $moduleId) {
            $banners = Banner::active()
                ->when($featured, function ($query) {
                    $query->featured();
                })
                ->whereHas('module', function ($query) {
                    $query->active();
                })
                ->where('created_by', 'admin')
                ->where(function ($query) use ($zone_id_arr) {
                    $query->where(function ($query) use ($zone_id_arr) {
                        $query->whereIn('type', ['store_wise', 'item_wise'])
                            ->whereIn('zone_id', $zone_id_arr);
                    })->orWhere('type', 'default');
                });

            if (config('module.current_module_data')) {
                $banners = $banners->whereHas('zone.modules', function ($query) use ($moduleId) {
                    $query->where('modules.id', $moduleId);
                })->module($moduleId);
            }

            $banners = $banners->get();
            $storeIds = $banners->where('type', 'store_wise')->pluck('data')->filter()->unique()->values()->all();
            $itemIds = $banners->where('type', 'item_wise')->pluck('data')->filter()->unique()->values()->all();

            $storesById = !empty($storeIds)
                ? Store::active()
                    ->with(['storeConfig', 'module', 'schedules'])
                    ->when(config('module.current_module_data'), function ($query) {
                        $query->whereHas('zone.modules', function ($query) {
                            $query->where('modules.id', config('module.current_module_data')['id']);
                        });
                    })
                    ->whereIn('id', $storeIds)
                    ->get()
                    ->keyBy('id')
                : collect();

            $itemsById = !empty($itemIds)
                ? Item::active()
                    ->when(config('module.current_module_data'), function ($query) use ($zone_id_arr) {
                        $query->whereHas('module.zones', function ($query) use ($zone_id_arr) {
                            $query->whereIn('zones.id', $zone_id_arr);
                        });
                    })
                    ->whereIn('id', $itemIds)
                    ->get()
                    ->keyBy('id')
                : collect();

            $data = [];
            foreach ($banners ?? [] as $banner) {
                if ($banner->type == 'store_wise') {
                    $store = $storesById->get($banner->data);
                    if ($store) {
                        $data[] = [
                            'id' => $banner->id,
                            'title' => $banner->title,
                            'type' => $banner->type,
                            'image' => $banner->image,
                            'link' => null,
                            'store' => Helpers::store_data_formatting($store, false),
                            'item' => null,
                            'image_full_url' => $banner->image_full_url,
                        ];
                    }
                }
                if ($banner->type == 'item_wise') {
                    $item = $itemsById->get($banner->data);
                    $data[] = [
                        'id' => $banner->id,
                        'title' => $banner->title,
                        'type' => $banner->type,
                        'image' => $banner->image,
                        'link' => null,
                        'store' => null,
                        'item' => $item ? Helpers::product_data_formatting($item, false, false, app()->getLocale()) : null,
                        'image_full_url' => $banner->image_full_url,
                    ];
                }
                if ($banner->type == 'default') {
                    $data[] = [
                        'id' => $banner->id,
                        'title' => $banner->title,
                        'type' => $banner->type,
                        'image' => $banner->image,
                        'link' => $banner->default_link,
                        'store' => null,
                        'item' => null,
                        'image_full_url' => $banner->image_full_url,
                    ];
                }
                if ($banner->type == null) {
                    $data[] = [
                        'id' => $banner->id,
                        'title' => $banner->title,
                        'type' => $banner->type,
                        'image' => $banner->image,
                        'link' => null,
                        'store' => null,
                        'item' => null,
                        'image_full_url' => $banner->image_full_url,
                    ];
                }
            }

            return $data;
        }, ['stores', 'items', 'modules']);
    }
}
