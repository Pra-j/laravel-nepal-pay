<?php

namespace NepalPay;

use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\ServiceProvider;
use NepalPay\Console\ReconcileCommand;

final class NepalPayServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->mergeConfigFrom(__DIR__.'/../config/nepal-pay.php', 'nepal-pay');

        $this->app->singleton(NepalPay::class);
    }

    public function boot(): void
    {
        $this->loadViewsFrom(__DIR__.'/../resources/views', 'nepal-pay');
        $this->loadMigrationsFrom(__DIR__.'/../database/migrations');

        $this->registerRoutes();

        if ($this->app->runningInConsole()) {
            $this->publishes([__DIR__.'/../config/nepal-pay.php' => config_path('nepal-pay.php')], 'nepal-pay-config');
            $this->publishes([__DIR__.'/../resources/views' => resource_path('views/vendor/nepal-pay')], 'nepal-pay-views');
            $this->publishesMigrations([__DIR__.'/../database/migrations' => database_path('migrations')], 'nepal-pay-migrations');

            $this->commands([ReconcileCommand::class]);
        }
    }

    private function registerRoutes(): void
    {
        if (! config('nepal-pay.routes.enabled', true)) {
            return;
        }

        RateLimiter::for('nepal-pay', fn (Request $request) => Limit::perMinute((int) config('nepal-pay.routes.rate_limit', 30))->by((string) $request->ip()));

        if ($this->app->routesAreCached()) {
            return;
        }

        Route::prefix((string) config('nepal-pay.routes.prefix', 'nepal-pay'))
            ->middleware((array) config('nepal-pay.routes.middleware', ['web', 'throttle:nepal-pay']))
            ->name('nepal-pay.')
            ->group(__DIR__.'/../routes/nepal-pay.php');
    }
}
