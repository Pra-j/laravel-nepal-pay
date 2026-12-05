<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Sandbox mode
    |--------------------------------------------------------------------------
    |
    | When true, payments go to the gateways' test environments. It is off
    | unless you turn it on, and it is refused when APP_ENV is "production"
    | unless you also set `allow_sandbox_in_production`, because an app in
    | sandbox mode accepts payments made with free test wallets.
    |
    */

    'sandbox' => (bool) env('NEPAL_PAY_SANDBOX', false),

    'allow_sandbox_in_production' => false,

    'gateways' => [

        'esewa' => [
            // Leave both empty in sandbox mode to use eSewa's public test merchant.
            'product_code' => env('ESEWA_PRODUCT_CODE'),
            'secret_key' => env('ESEWA_SECRET_KEY'),
        ],

        'khalti' => [
            // The "live secret key" from admin.khalti.com (or test-admin.khalti.com in sandbox).
            'secret_key' => env('KHALTI_SECRET_KEY'),
            'website_url' => env('KHALTI_WEBSITE_URL', env('APP_URL')),
        ],

    ],

    /*
    |--------------------------------------------------------------------------
    | Callback routes
    |--------------------------------------------------------------------------
    |
    | The gateways send the customer back to these routes. Every callback is
    | confirmed with a server-to-server status check before anything changes.
    |
    */

    'routes' => [
        'enabled' => true,
        'prefix' => 'nepal-pay',
        'middleware' => ['web', 'throttle:nepal-pay'],
        // Callback requests allowed per minute per IP address.
        'rate_limit' => 30,
    ],

    /*
    |--------------------------------------------------------------------------
    | Redirects after payment
    |--------------------------------------------------------------------------
    |
    | Defaults used when checkout() gets no success or failure URL. Absolute
    | URLs must point at APP_URL's host or a host listed in `allowed_hosts`,
    | which prevents the callback routes from being used as open redirects.
    |
    */

    'redirects' => [
        'success' => '/',
        'failure' => '/',
        'allowed_hosts' => [],
    ],

    'http' => [
        'timeout' => 15,
        // Retries for status lookups on connection errors. Initiation is never retried.
        'retries' => 2,
    ],

    // Minutes after which a payment the gateway has no record of is marked expired.
    // An expired payment still moves to completed if the gateway later confirms it.
    'pending_expiry_minutes' => 60,

    // Log channel for warnings such as rejected callbacks. Null uses the default channel.
    'log_channel' => env('NEPAL_PAY_LOG_CHANNEL'),

];
