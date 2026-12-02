<?php

namespace App\Providers;

use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        // keeps the business in use for the whole request (see TenantModel)
        $this->app->singleton(\App\Services\TenantManager::class);
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        // Behind a load balancer / CDN (e.g. Cloudflare) list its IPs in TRUSTED_PROXIES
        // so client IPs (rate limits) and HTTPS are detected correctly.
        if ($proxies = config('portal.trusted_proxies')) {
            \Illuminate\Http\Middleware\TrustProxies::at($proxies === '*' ? '*' : array_map('trim', explode(',', $proxies)));
        }

        // Generated links use https in production
        if (config('portal.scheme') === 'https') {
            \Illuminate\Support\Facades\URL::forceScheme('https');
        }
    }
}
