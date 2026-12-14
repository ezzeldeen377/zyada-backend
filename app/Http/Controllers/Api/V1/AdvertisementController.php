<?php
namespace App\Http\Controllers\Api\V1;

use App\Models\Advertisement;
use App\CentralLogics\Helpers;
use App\Http\Controllers\Controller;
use App\Support\ApiCache;
use Illuminate\Http\Request;

class AdvertisementController extends Controller
{
    public function get_adds(Request $request)
    {
        $zone_ids = Helpers::format_zone_id($request->header('zoneId'));
        $moduleId = config('module.current_module_data')['id'] ?? 'default';
        $cacheSuffix = 'list_' . implode(',', $zone_ids) . '_' . $moduleId . '_' . app()->getLocale();

        $Advertisement = ApiCache::remember('ads', $cacheSuffix, 600, function () use ($zone_ids) {
            $Advertisement = Advertisement::valid()
                ->when(config('module.current_module_data'), function($query) {
                    $query->where('module_id', config('module.current_module_data')['id']);
                })
                ->with('store')
                ->whereHas('store', function ($query) use ($zone_ids) {
                    if (!empty($zone_ids)) {
                        $query->whereIn('zone_id', $zone_ids);
                    }
                    $query->active();
                })
                ->orderByRaw('ISNULL(priority), priority ASC')
                ->get();

            try {
                $Advertisement->each(function ($advertisement) {
                    $advertisement->reviews_comments_count = (int) $advertisement?->store?->reviews_comments()->count();
                    $reviewsInfo = $advertisement?->store?->reviews()
                        ->selectRaw('avg(reviews.rating) as average_rating, count(reviews.id) as total_reviews, items.store_id')
                        ->groupBy('items.store_id')
                        ->first();

                    $advertisement->average_rating = (float)  $reviewsInfo?->average_rating ?? 0;
                });
            } catch (\Exception $e) {
                info($e->getMessage());
            }

            return $Advertisement->toArray();
        }, ['stores', 'modules']);

        return response()->json($Advertisement, 200);
    }

}
