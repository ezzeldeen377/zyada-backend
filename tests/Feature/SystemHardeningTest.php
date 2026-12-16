<?php

namespace Tests\Feature;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Tests\TestCase;

class SystemHardeningTest extends TestCase
{
    public function test_all_routes_have_unique_names_and_no_unserializable_app_closures(): void
    {
        $seenNames = [];
        foreach (app('router')->getRoutes() as $route) {
            $name = $route->getName();
            if ($name !== null && $name !== '') {
                $this->assertArrayNotHasKey(
                    $name,
                    $seenNames,
                    "Duplicate route name [{$name}] detected on URI [{$route->uri()}]"
                );
                $seenNames[$name] = $route->uri();
            }

            $uses = $route->getAction()['uses'] ?? null;
            if ($uses instanceof \Closure && $route->uri() !== 'up') {
                $this->fail("Closure route [{$route->uri()}] prevents php artisan route:cache");
            }
        }

        $this->assertNotEmpty($seenNames);
    }

    public function test_tiered_rate_limiters_are_registered(): void
    {
        foreach (['api', 'auth', 'otp', 'checkout'] as $limiterName) {
            $limiter = RateLimiter::limiter($limiterName);
            $this->assertNotNull($limiter, "Expected RateLimiter [{$limiterName}] to be registered");

            $request = Request::create('/api/v1/test-api', 'POST', ['phone' => '+971500000000']);
            $result = $limiter($request);
            $this->assertNotEmpty($result);
        }
    }

    public function test_image_proxy_blocks_private_and_non_http_ssrf_targets(): void
    {
        $this->get('/image-proxy?url=http://127.0.0.1:3306')->assertStatus(403);
        $this->get('/image-proxy?url=http://169.254.169.254/latest/meta-data')->assertStatus(403);
        $this->get('/image-proxy?url=file:///etc/passwd')->assertStatus(400);
    }
}
