<?php

namespace App\Http\Middleware;
use Closure;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Config;
use App\Models\Module;

class ModuleCheckMiddleware
{
    /**
     * Handle an incoming request.
     *
     * @param  \Illuminate\Http\Request  $request
     * @param  \Closure  $next
     * @return mixed
     */
    public function handle($request, Closure $next)
    {
        $except = [
                        'api/v1/customer*', 'api/v1/banners', 'api/v1/stores/get-stores/*', 'api/v1/stores/near-by-stores', 'api/v1/coupon/list', 'api/v1/categories', 'api/v1/items/reviews/submit', 'api/v1/delivery-man/reviews/submit'

        ];

         foreach ($except as $route) {
            if ($request->fullUrlIs($route) || $request->is($route)) {
                if(!$request->hasHeader('moduleId')) {
                    return $next($request);
                }
            }
        }

        // Check header request and determine localizaton
        if(!$request->hasHeader('moduleId'))
        {
            $errors = [];
            array_push($errors, ['code' => 'moduleId', 'message' => translate('messages.module_id_required')]);
            return response()->json([
                'errors' => $errors
            ], 403);
        }
        $moduleId = $request->header('moduleId');
        $module = Cache::remember('module_by_id_' . $moduleId, 600, function () use ($moduleId) {
            return Module::find($moduleId);
        });
        if(!$module) {
            $errors = [];
            array_push($errors, ['code' => 'moduleId', 'message' => translate('messages.not_found')]);
            return response()->json([
                'errors' => $errors
            ], 403);
        }
        Config::set('module.current_module_data', $module);
        return $next($request);
    }
}
