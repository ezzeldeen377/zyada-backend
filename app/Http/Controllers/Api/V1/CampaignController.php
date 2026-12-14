<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\Campaign;
use App\Models\ItemCampaign;
use Illuminate\Http\Request;
use App\CentralLogics\Helpers;
use App\Support\ApiCache;
use Illuminate\Support\Facades\Validator;

class CampaignController extends Controller
{
    private function getUserAddressCoordinates(Request $request)
    {
        return Helpers::getItemDistanceCoordinates($request);
    }

    public function get_basic_campaigns(Request $request){
        if (!$request->hasHeader('zoneId')) {
            $errors = [];
            array_push($errors, ['code' => 'zoneId', 'message' => translate('messages.zone_id_required')]);
            return response()->json([
                'errors' => $errors
            ], 200);
        }
        $zone_id = Helpers::format_zone_id($request->header('zoneId'));
        $moduleId = config('module.current_module_data')['id'] ?? 'default';
        $cacheSuffix = 'basic_' . $moduleId . '_' . implode(',', $zone_id) . '_' . app()->getLocale();
        try {
            $campaigns = ApiCache::remember('campaigns', $cacheSuffix, 300, function () use ($zone_id) {
                $campaigns = Campaign::
                whereHas('module.zones',function($query)use($zone_id){
                    $query->whereIn('zones.id', $zone_id);
                })
                ->when(config('module.current_module_data'), function($query)use($zone_id){
                    $query->module(config('module.current_module_data')['id']);
                    if(!config('module.current_module_data')['all_zone_service']) {
                        $query->whereHas('stores', function($q)use($zone_id){
                            $q->whereIn('zone_id', $zone_id);
                        });
                    }
                })
                ->running()->active()->get();
                return Helpers::basic_campaign_data_formatting($campaigns, true);
            }, ['stores', 'modules']);
            return response()->json($campaigns, 200);
        } catch (\Exception $e) {
            return response()->json([], 200);
        }
    }
    public function basic_campaign_details(Request $request){
        if (!$request->hasHeader('zoneId')) {
            $errors = [];
            array_push($errors, ['code' => 'zoneId', 'message' => translate('messages.zone_id_required')]);
            return response()->json([
                'errors' => $errors
            ], 200);
        }
        $zone_id = Helpers::format_zone_id($request->header('zoneId'));
        $longitude= $request->header('longitude');
        $latitude= $request->header('latitude');
        $validator = Validator::make($request->all(), [
            'basic_campaign_id' => 'required',
        ]);

        if ($validator->fails()) {
            return response()->json(['errors' => Helpers::error_processor($validator)], 403);
        }
        try {
            $campaign = Campaign::with(['stores'=>function($q)use($zone_id,$longitude,$latitude){
                $q->withOpen($longitude??0,$latitude??0)->Active()->where('campaign_status','confirmed')->when(config('module.current_module_data'), function($query){
                    $query->where('module_id', config('module.current_module_data')['id'])->whereHas('zone.modules',function($query){
                        $query->where('modules.id', config('module.current_module_data')['id']);
                    });
                })->whereIn('zone_id', $zone_id);
                if(config('module.current_module_data') && !config('module.current_module_data')['all_zone_service']) {
                    $q->whereIn('zone_id', $zone_id);
                }
            }])
            ->whereHas('module.zones', function($query)use($zone_id){
                $query->whereIn('zones.id', $zone_id);
            })
            ->running()->active()->whereId($request->basic_campaign_id)->first();

            $campaign=Helpers::basic_campaign_data_formatting($campaign, false);

            $campaign['stores'] = Helpers::store_data_formatting($campaign['stores'], true);

            return response()->json($campaign, 200);
        } catch (\Exception $e) {
            return response()->json([], 200);
        }
    }
    public function get_item_campaigns(Request $request){
        if (!$request->hasHeader('zoneId')) {
            $errors = [];
            array_push($errors, ['code' => 'zoneId', 'message' => translate('messages.zone_id_required')]);
            return response()->json([
                'errors' => $errors
            ], 200);
        }
        $zone_id = Helpers::format_zone_id($request->header('zoneId'));
        $moduleId = config('module.current_module_data')['id'] ?? 'default';
        $coords = $this->getUserAddressCoordinates($request);
        $coordBucket = ApiCache::coordBucket($coords['latitude'] ?? null, $coords['longitude'] ?? null, 2);
        $cacheSuffix = 'items_' . $moduleId . '_' . implode(',', $zone_id) . '_' . $coordBucket . '_' . app()->getLocale();
        try {
            $campaigns = ApiCache::remember('campaigns', $cacheSuffix, 300, function () use ($zone_id, $coords) {
                $item_campaign_default_status = Helpers::get_business_settings('item_campaign_default_status') ?? 1;
                $item_campaign_sort_by_general = Helpers::getPriorityList(name: 'item_campaign_sort_by_general', type: 'general') ?? '';
                $query = ItemCampaign::active()
                ->whereHas('module.zones', function($query)use($zone_id){
                    $query->whereIn('zones.id', $zone_id);
                })
                ->whereHas('store', function($query)use($zone_id){
                    $query->Active()->when(config('module.current_module_data'), function($query){
                        $query->where('module_id', config('module.current_module_data')['id'])->whereHas('zone.modules',function($query){
                            $query->where('modules.id', config('module.current_module_data')['id']);
                        });
                    })->whereIn('zone_id', $zone_id);
                })
                ->running();

                if($item_campaign_default_status == 1){
                    $query = $query->latest();

                } else{
                    if ($item_campaign_sort_by_general == 'order_count') {
                        $query = $query->withCount([
                            'orderdetails' => function ($query) {
                                    $query->whereHas('order', function ($query) {
                                        return $query->whereIn('order_status', ['delivered', 'refund_requested', 'refund_request_canceled']);
                                    });
                            },
                        ])->orderByDesc('orderdetails_count');
                    } elseif ($item_campaign_sort_by_general == 'a_to_z') {
                        $query = $query->orderBy('title');
                    } elseif ($item_campaign_sort_by_general == 'z_to_a') {
                        $query = $query->orderByDesc('title');
                    } elseif ($item_campaign_sort_by_general == 'end_first') {
                        $query = $query->orderBy('end_date');
                    } elseif ($item_campaign_sort_by_general == 'latest_created') {
                        $query = $query->latest();
                    }
                }

                $campaigns = $query->get();
                return Helpers::product_data_formatting($campaigns, true, false, app()->getLocale(), false, $coords['latitude'] ?? null, $coords['longitude'] ?? null);
            }, ['stores', 'items', 'modules', 'settings']);
            return response()->json($campaigns, 200);
        } catch (\Exception $e) {
            return response()->json([], 200);
        }
    }
}
