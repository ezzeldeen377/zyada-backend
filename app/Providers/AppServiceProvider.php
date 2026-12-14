<?php

namespace App\Providers;

use App\Database\Connectors\ResilientMySqlConnector;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\ServiceProvider;
use App\Traits\AddonHelper;
use Illuminate\Pagination\Paginator;
use Illuminate\Support\Facades\Config;
use App\CentralLogics\Helpers;

class AppServiceProvider extends ServiceProvider
{
    use AddonHelper;
    /**
     * Register any application services.
     *
     * @return void
     */
    public function register()
    {
        $this->app->bind('db.connector.mysql', ResilientMySqlConnector::class);
    }

    /**
     * Bootstrap any application services.
     *
     * @return void
     */
    public function boot()
    {

        try
        {
            Config::set('addon_admin_routes', Cache::remember('app_addon_admin_routes', 600, fn () => $this->get_addon_admin_routes()));
            Config::set('get_payment_publish_status', Cache::remember('app_payment_publish_status', 600, fn () => $this->get_payment_publish_status()));
            Paginator::useBootstrap();

            if (!$this->app->runningInConsole() && !request()->is('api/*')) {
                foreach (Helpers::get_view_keys() as $key => $value) {
                    view()->share($key, $value);
                }
            }
        }
        catch(\Exception $e)
        {

        }

    }
}
