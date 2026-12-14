<?php

namespace App\Http\Controllers\Api\V1;

use App\CentralLogics\Helpers;
use App\Http\Controllers\Controller;
use App\Models\Module;
use App\Support\ApiCache;
use Illuminate\Http\Request;


class ModuleController extends Controller
{

    public function index(Request $request)
    {
        $hasHeader = $request->hasHeader('zoneId');
        $zoneHeader = $hasHeader ? Helpers::format_zone_id($request->header('zoneId')) : [];
        $zoneParam = $request->zone_id;
        $cacheSuffix = 'list_' . ($hasHeader ? 'h:' . implode(',', $zoneHeader) : 'q:' . (string) $zoneParam) . '_' . app()->getLocale();

        $modules = ApiCache::remember('modules', $cacheSuffix, 600, function () use ($hasHeader, $zoneHeader, $zoneParam) {
            if ($hasHeader) {
                $modules = Module::with('zones')
                    ->withCount([
                        'items',
                        'stores' => function ($query) use ($zoneHeader) {
                            $query->whereIn('zone_id', $zoneHeader);
                        }
                    ])
                    ->whereHas('zones', function ($query) use ($zoneHeader) {
                        $query->whereIn('zone_id', $zoneHeader);
                    })
                    ->active()
                    ->get();
            } else {
                $modules = Module::withCount([
                    'items',
                    'stores' => function ($query) use ($zoneParam) {
                        $query->when($zoneParam, function ($q) use ($zoneParam) {
                            $q->where('zone_id', $zoneParam);
                        });
                    }
                ])
                ->when($zoneParam, function ($query) use ($zoneParam) {
                    $query->whereHas('zones', function ($query) use ($zoneParam) {
                        $query->where('zone_id', $zoneParam);
                    })->notParcel();
                })
                ->active()
                ->get();
            }

            return $modules->toArray();
        }, ['zones', 'stores', 'items']);

        return response()->json($modules);
    }

}
