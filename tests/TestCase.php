<?php

namespace NepalPay\Tests;

use Illuminate\Foundation\Testing\RefreshDatabase;
use NepalPay\NepalPayServiceProvider;
use Orchestra\Testbench\TestCase as Orchestra;

abstract class TestCase extends Orchestra
{
    use RefreshDatabase;

    protected function getPackageProviders($app): array
    {
        return [NepalPayServiceProvider::class];
    }

    protected function defineEnvironment($app): void
    {
        $app['config']->set('app.key', 'base64:'.base64_encode(str_repeat('k', 32)));
        $app['config']->set('app.url', 'https://shop.test');
        $app['config']->set('app.env', 'testing');
        $app['config']->set('database.default', 'testing');
        $app['config']->set('nepal-pay.sandbox', true);
        $app['config']->set('nepal-pay.http.retries', 0);
        $app['config']->set('nepal-pay.gateways.khalti.secret_key', 'test_khalti_secret');
        $app['config']->set('nepal-pay.gateways.khalti.website_url', 'https://shop.test');
    }
}
