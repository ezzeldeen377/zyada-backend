<?php

namespace App\Providers;

use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Foundation\Support\Providers\RouteServiceProvider as ServiceProvider;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Route;

class RouteServiceProvider extends ServiceProvider
{
    /**
     * This namespace is applied to your controller routes.
     *
     * In addition, it is set as the URL generator's root namespace.
     *
     * @var string
     */
    protected $namespace = 'App\Http\Controllers';


    /**
     * The path to the "home" route for your application.
     *
     * This is used by Laravel authentication to redirect users after login.
     *
     * @var string
     */
    public const HOME = '/home';

    /**
     * The controller namespace for the application.
     *
     * When present, controller route declarations will automatically be prefixed with this namespace.
     *
     * @var string|null
     */
    // protected $namespace = 'App\\Http\\Controllers';

    /**
     * Define your route model bindings, pattern filters, etc.
     *
     * @return void
     */
    public function boot()
    {
        $this->configureRateLimiting();

        $this->routes(function () {

            Route::middleware('web')
                ->namespace($this->namespace)
                ->group(base_path('routes/web.php'));

            Route::prefix('admin')
                ->middleware('web')
                ->namespace($this->namespace)
                ->group(base_path('routes/admin.php'));

            Route::prefix('vendor-panel')
                ->middleware('web')
                ->namespace($this->namespace)
                ->group(base_path('routes/vendor.php'));

            Route::prefix('api/v1')
                ->middleware('api')
                ->namespace($this->namespace)
                ->group(base_path('routes/api/v1/api.php'));

            Route::prefix('api/v2')
                ->middleware('api')
                ->namespace($this->namespace)
                ->group(base_path('routes/api/v2/api.php'));


            //new routes
            Route::prefix('admin')
                ->middleware('web')
                ->namespace($this->namespace)
                ->group(base_path('routes/admin/routes.php'));
        });
    }

    /**
     * Configure the rate limiters for the application.
     *
     * @return void
     */
    protected function configureRateLimiting()
    {
        $jsonThrottleResponse = function (Request $request, array $headers) {
            return response()->json([
                'errors' => [
                    [
                        'code' => 'too_many_requests',
                        'message' => 'Too many requests. Please wait a moment and try again.',
                    ],
                ],
            ], 429, $headers);
        };

        RateLimiter::for('api', function (Request $request) use ($jsonThrottleResponse) {
            $key = $request->user()?->id ?? $request->user?->id ?? $request->ip();
            return Limit::perMinute(600)->by((string) $key)->response($jsonThrottleResponse);
        });

        RateLimiter::for('auth', function (Request $request) use ($jsonThrottleResponse) {
            $identifier = strtolower(trim((string) (
                $request->input('email_or_phone')
                ?? $request->input('phone')
                ?? $request->input('email')
                ?? ''
            )));
            $ip = (string) $request->ip();

            return [
                Limit::perMinute(10)->by($ip . '|' . $identifier)->response($jsonThrottleResponse),
                Limit::perMinute(30)->by($ip)->response($jsonThrottleResponse),
            ];
        });

        RateLimiter::for('otp', function (Request $request) use ($jsonThrottleResponse) {
            $identifier = strtolower(trim((string) (
                $request->input('phone')
                ?? $request->input('email')
                ?? $request->input('email_or_phone')
                ?? ''
            )));
            $ip = (string) $request->ip();

            return [
                Limit::perMinute(5)->by($ip . '|' . $identifier)->response($jsonThrottleResponse),
                Limit::perMinute(15)->by($ip)->response($jsonThrottleResponse),
            ];
        });

        RateLimiter::for('checkout', function (Request $request) use ($jsonThrottleResponse) {
            $actor = $request->user()?->id
                ?? $request->user?->id
                ?? $request->input('guest_id')
                ?? $request->ip();

            return Limit::perMinute(15)->by('checkout|' . $actor)->response($jsonThrottleResponse);
        });
    }
}
