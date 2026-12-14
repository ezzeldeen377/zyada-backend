<?php

namespace App\Providers;

use App\Models\BusinessSetting;
use App\Models\Setting;
use Carbon\CarbonImmutable;
use Carbon\Translator;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\ServiceProvider;

class ConfigServiceProvider extends ServiceProvider
{
    /**
     * Register services.
     *
     * @return void
     */
    public function register()
    {
        //
    }

    /**
     * Bootstrap services.
     *
     * @return void
     */
    public function boot()
    {
        $mode = env('APP_MODE');
        try {
            Translator::get(config('app.locale'))->setTranslations([
                'first_day_of_week' => CarbonImmutable::MONDAY,
                'weekend' => [CarbonImmutable::SUNDAY],
            ]);

            $bootPayload = Cache::remember('app_boot_config_payload', 600, function () {
                $businessKeys = [
                    'mail_config',
                    'order_delivery_verification',
                    'default_pagination',
                    'digit_after_decimal_point',
                    'dm_maximum_orders',
                    'order_confirmation_model',
                    'timezone',
                    'timeformat',
                    'canceled_by_store',
                    'canceled_by_deliveryman',
                    'toggle_veg_non_veg',
                    's3_credential',
                    'local_storage',
                    'openai_config',
                ];

                $gateways = [
                    'paytm',
                    'razor_pay',
                    'flutterwave',
                    'paypal',
                    'ssl_commerz',
                    'paystack',
                ];

                return [
                    'business' => BusinessSetting::whereIn('key', $businessKeys)->pluck('value', 'key')->toArray(),
                    'gateways' => Setting::whereIn('key_name', $gateways)->pluck('live_values', 'key_name')->toArray(),
                ];
            });

            $business = $bootPayload['business'] ?? [];
            $data = $bootPayload['gateways'] ?? [];

            $emailServices = isset($business['mail_config']) ? json_decode($business['mail_config'], true) : null;
            if ($emailServices) {
                $config = [
                    'status' => (bool) (isset($emailServices['status']) ? $emailServices['status'] : 1),
                    'driver' => $emailServices['driver'],
                    'host' => $emailServices['host'],
                    'port' => $emailServices['port'],
                    'username' => $emailServices['username'],
                    'password' => $emailServices['password'],
                    'encryption' => $emailServices['encryption'],
                    'from' => ['address' => $emailServices['email_id'], 'name' => $emailServices['name']],
                    'sendmail' => '/usr/sbin/sendmail -bs',
                    'pretend' => false,
                ];
                Config::set('mail', $config);
            }

            if (isset($data['paystack'])) {
                $config = [
                    'publicKey' => env('PAYSTACK_PUBLIC_KEY', data_get($data, 'paystack.public_key', null)),
                    'secretKey' => env('PAYSTACK_SECRET_KEY', data_get($data, 'paystack.secret_key', null)),
                    'paymentUrl' => env('PAYSTACK_PAYMENT_URL', data_get($data, 'paystack.callback_url', null)),
                    'merchantEmail' => env('MERCHANT_EMAIL', data_get($data, 'paystack.merchant_email', null)),
                ];
                Config::set('paystack', $config);
            }

            if (data_get($data, 'ssl_commerz', null)) {
                if (data_get($data, 'ssl_commerz.mode', null) == 'live') {
                    $url = 'https://securepay.sslcommerz.com';
                    $host = false;
                } else {
                    $url = 'https://sandbox.sslcommerz.com';
                    $host = true;
                }
                $config = [
                    'projectPath' => env('PROJECT_PATH'),
                    'apiDomain' => env('API_DOMAIN_URL', $url),
                    'apiCredentials' => [
                        'store_id' => data_get($data, 'ssl_commerz.store_id', null),
                        'store_password' => data_get($data, 'ssl_commerz.store_password', null),
                    ],
                    'apiUrl' => [
                        'make_payment' => '/gwprocess/v4/api.php',
                        'transaction_status' => '/validator/api/merchantTransIDvalidationAPI.php',
                        'order_validate' => '/validator/api/validationserverAPI.php',
                        'refund_payment' => '/validator/api/merchantTransIDvalidationAPI.php',
                        'refund_status' => '/validator/api/merchantTransIDvalidationAPI.php',
                    ],
                    'connect_from_localhost' => env('IS_LOCALHOST', $host),
                    'success_url' => '/success',
                    'failed_url' => '/fail',
                    'cancel_url' => '/cancel',
                    'ipn_url' => '/ipn',
                ];
                Config::set('sslcommerz', $config);
            }

            if (data_get($data, 'paypal', null)) {
                $paypal_mode = data_get($data, 'paypal.mode', null) == 'live' ? 'live' : 'sandbox';
                $config = [
                    'client_id' => data_get($data, 'paypal.client_id', null),
                    'secret' => data_get($data, 'paypal.client_secret', null),
                    'settings' => [
                        'mode' => env('PAYPAL_MODE', $paypal_mode),
                        'http.ConnectionTimeOut' => 30,
                        'log.LogEnabled' => true,
                        'log.FileName' => storage_path().'/logs/paypal.log',
                        'log.LogLevel' => 'ERROR',
                    ],
                ];
                Config::set('paypal', $config);
            }

            if (data_get($data, 'flutterwave', null)) {
                $config = [
                    'publicKey' => env('FLW_PUBLIC_KEY', data_get($data, 'flutterwave.public_key', null)),
                    'secretKey' => env('FLW_SECRET_KEY', data_get($data, 'flutterwave.secret_key', null)),
                    'secretHash' => env('FLW_SECRET_HASH', data_get($data, 'flutterwave.hash', null)),
                ];
                Config::set('flutterwave', $config);
            }

            if (data_get($data, 'razor_pay', null)) {
                $config = [
                    'razor_key' => env('RAZOR_KEY', data_get($data, 'razor_pay.api_key', null)),
                    'razor_secret' => env('RAZOR_SECRET', data_get($data, 'razor_pay.api_secret', null)),
                ];
                Config::set('razor', $config);
            }

            if (data_get($data, 'paytm', null)) {
                $PAYTM_STATUS_QUERY_NEW_URL = 'https://securegw-stage.paytm.in/merchant-status/getTxnStatus';
                $PAYTM_TXN_URL = 'https://securegw-stage.paytm.in/theia/processTransaction';
                if (data_get($data, 'paytm.mode', null) == 'live') {
                    $PAYTM_STATUS_QUERY_NEW_URL = 'https://securegw.paytm.in/merchant-status/getTxnStatus';
                    $PAYTM_TXN_URL = 'https://securegw.paytm.in/theia/processTransaction';
                }
                $config = [
                    'PAYTM_ENVIRONMENT' => ($mode == 'live') ? 'PROD' : 'TEST',
                    'PAYTM_MERCHANT_KEY' => env('PAYTM_MERCHANT_KEY', data_get($data, 'paytm.merchant_key', null)),
                    'PAYTM_MERCHANT_MID' => env('PAYTM_MERCHANT_MID', data_get($data, 'paytm.merchant_id', null)),
                    'PAYTM_MERCHANT_WEBSITE' => env('PAYTM_MERCHANT_WEBSITE', data_get($data, 'paytm.merchant_website_link', null)),
                    'PAYTM_REFUND_URL' => env('PAYTM_REFUND_URL', data_get($data, 'paytm.paytm_refund_url', null)),
                    'PAYTM_STATUS_QUERY_URL' => env('PAYTM_STATUS_QUERY_URL', $PAYTM_STATUS_QUERY_NEW_URL),
                    'PAYTM_STATUS_QUERY_NEW_URL' => env('PAYTM_STATUS_QUERY_NEW_URL', $PAYTM_STATUS_QUERY_NEW_URL),
                    'PAYTM_TXN_URL' => env('PAYTM_TXN_URL', $PAYTM_TXN_URL),
                ];

                Config::set('config_paytm', $config);
            }

            Config::set('order_delivery_verification', $business['order_delivery_verification'] ?? 0);
            Config::set('default_pagination', $business['default_pagination'] ?? 25);
            Config::set('round_up_to_digit', $business['digit_after_decimal_point'] ?? 2);
            Config::set('dm_maximum_orders', $business['dm_maximum_orders'] ?? 1);
            Config::set('order_confirmation_model', $business['order_confirmation_model'] ?? 'deliveryman');

            if (!empty($business['timezone'])) {
                Config::set('timezone', $business['timezone']);
                date_default_timezone_set($business['timezone']);
            }

            if (($business['timeformat'] ?? null) == '12') {
                Config::set('timeformat', 'h:i:a');
            } else {
                Config::set('timeformat', 'H:i');
            }

            if (array_key_exists('canceled_by_store', $business)) {
                Config::set('canceled_by_store', (bool) $business['canceled_by_store']);
            }

            if (array_key_exists('canceled_by_deliveryman', $business)) {
                Config::set('canceled_by_deliveryman', (bool) $business['canceled_by_deliveryman']);
            }

            Config::set('toggle_veg_non_veg', (bool) ($business['toggle_veg_non_veg'] ?? false));

            $credentials = !empty($business['s3_credential']) ? json_decode($business['s3_credential'], true) : null;
            $localStorage = (bool) ($business['local_storage'] ?? false);
            if ($credentials) {
                Config::set('filesystems.default', $localStorage ? ($localStorage == 0 ? 's3' : 'local') : 'local');
                Config::set('filesystems.disks.s3.key', $credentials['key']);
                Config::set('filesystems.disks.s3.secret', $credentials['secret']);
                Config::set('filesystems.disks.s3.region', $credentials['region']);
                Config::set('filesystems.disks.s3.bucket', $credentials['bucket']);
                Config::set('filesystems.disks.s3.url', $credentials['url']);
                Config::set('filesystems.disks.s3.endpoint', $credentials['end_point']);
            }

            $openAi = !empty($business['openai_config']) ? json_decode($business['openai_config'], true) : null;
            if ($openAi) {
                Config::set('openai.api_key', $openAi['OPENAI_API_KEY']);
                Config::set('openai.organization', $openAi['OPENAI_ORGANIZATION']);
            }
        } catch (\Exception $exception) {
            info([$exception->getFile(), $exception->getLine(), $exception->getMessage()]);
        }
    }
}
