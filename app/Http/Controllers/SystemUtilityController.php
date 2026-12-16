<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;
use Modules\AI\app\Services\ProductAutoFillService;

class SystemUtilityController extends Controller
{
    public function authenticationFailed()
    {
        return response()->json([
            'errors' => [
                ['code' => 'auth-001', 'message' => 'Unauthenticated.'],
            ],
        ], 401);
    }

    public function testApi()
    {
        return response()->json(['message' => 'API is working']);
    }

    public function imageProxy(Request $request)
    {
        $url = (string) $request->query('url', '');
        if ($url === '') {
            abort(400, 'Missing url parameter');
        }

        $parsed = parse_url($url);
        $scheme = strtolower((string) ($parsed['scheme'] ?? ''));
        $host = (string) ($parsed['host'] ?? '');
        if (! in_array($scheme, ['http', 'https'], true) || $host === '') {
            abort(400, 'Invalid url parameter');
        }

        // Block SSRF against loopback, private, and link-local addresses
        $resolvedIps = @gethostbynamel($host) ?: [];
        if (filter_var($host, FILTER_VALIDATE_IP)) {
            $resolvedIps[] = $host;
        }
        foreach ($resolvedIps as $ip) {
            if (! filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE)) {
                abort(403, 'Forbidden target host');
            }
        }

        $response = Http::timeout(10)
            ->withHeaders(['User-Agent' => 'Laravel-Image-Proxy'])
            ->get($url);

        return response($response->body(), $response->status())
            ->header('Content-Type', $response->header('Content-Type') ?: 'application/octet-stream')
            ->header('Access-Control-Allow-Origin', '*');
    }

    public function systemAddonsRedirect()
    {
        return to_route('admin.system-addon.index');
    }

    public function adminStoreReport()
    {
        return view('store_report');
    }

    public function debugTest()
    {
        abort_if(app()->environment('live', 'production'), 404);
        return response('OK');
    }

    public function moduleTest()
    {
        abort_if(app()->environment('live', 'production'), 404);
        return response('');
    }

    public function adminTest()
    {
        abort_if(app()->environment('live', 'production'), 404);
        return view('admin-views.test.React_Landing.popular-clients');
    }

    public function testAi()
    {
        abort_if(app()->environment('live', 'production'), 404);

        $service = new ProductAutoFillService();
        $result = $service->askQuestion('Hello');

        return response()->json([
            'success' => true,
            'data' => $result,
        ]);
    }
}
