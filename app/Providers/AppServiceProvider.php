<?php

namespace App\Providers;

use App\Models\Admin;
use App\Models\Customer;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Http\Middleware\TrustProxies;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\ServiceProvider;

/**
 * App-wide setup: morph names, rate limiters, trusted proxies and route parameter rules.
 */
class AppServiceProvider extends ServiceProvider
{
    /**
     * Register container bindings (none needed: services are auto-resolved).
     */
    public function register(): void
    {
        //
    }

    /**
     * Runs on every request, after all providers are registered.
     */
    public function boot(): void
    {
        // Short, stable names stored in polymorphic columns instead of class names:
        // personal_access_tokens.tokenable_type and miner_audit_logs.actor_type
        // hold "admin" or "customer". Renaming a class can't break stored rows.
        Relation::enforceMorphMap([
            'admin' => Admin::class,
            'customer' => Customer::class,
        ]);

        $this->configureRateLimiting();
        $this->configureTrustedProxies();
        $this->configureDateOutput();

        // Route IDs are numeric; anything else is a 404 before it reaches a controller.
        Route::pattern('customer', '[0-9]+');
        Route::pattern('miner', '[0-9]+');
        Route::pattern('pendingChange', '[0-9]+');
    }

    /**
     * Named rate limiters used by routes/api.php.
     *
     * Every limiter that keys on ip() needs the real client IP: behind a load
     * balancer set TRUSTED_PROXIES (see configureTrustedProxies()).
     */
    private function configureRateLimiting(): void
    {
        // Login (numbers in config/rate_limits.php):
        // - per email + IP: slows password guessing on one account
        //   without locking out everyone behind the same office IP;
        // - per IP: one machine can't try many different emails (credential stuffing).
        RateLimiter::for('login', function (Request $request) {
            $email = strtolower((string) $request->input('email'));
            $clientIp = $request->ip();

            $perAccount = Limit::perMinute(config('rate_limits.login.per_account_per_minute'))->by("login:{$email}|{$clientIp}");
            $perIp = Limit::perMinute(config('rate_limits.login.per_ip_per_minute'))->by("login-ip:{$clientIp}");

            return [$perAccount, $perIp];
        });

        // Token refresh, keyed by the token owner (auth runs before this limiter),
        // so many users behind one IP never share a budget. A normal client
        // refreshes once every 15 minutes; the IP cap is only a backstop.
        RateLimiter::for('refresh', function (Request $request) {
            $owner = $request->user();
            $ownerKey = $owner?->getMorphClass().':'.$owner?->id; // e.g. "customer:7"
            $clientIp = $request->ip();

            $perOwner = Limit::perMinute(config('rate_limits.refresh.per_account_per_minute'))->by("refresh:{$ownerKey}");
            $perIp = Limit::perMinute(config('rate_limits.refresh.per_ip_per_minute'))->by("refresh-ip:{$clientIp}");

            return [$perOwner, $perIp];
        });

        // Pool change request + confirm share one budget:
        // - per customer: one stolen token can't spam codes or guess them quickly;
        // - per IP: one machine using many stolen tokens is still capped.
        RateLimiter::for('pool-change', function (Request $request) {
            $customerId = $request->user()?->id;
            $clientIp = $request->ip();

            $perCustomer = Limit::perMinute(config('rate_limits.pool_change.per_customer_per_minute'))->by("pool-change:{$customerId}");
            $perIp = Limit::perMinute(config('rate_limits.pool_change.per_ip_per_minute'))->by("pool-change-ip:{$clientIp}");

            return [$perCustomer, $perIp];
        });

        // New codes only (request step), per customer per hour and per day.
        // Together with the 5-wrong-tries limit per code, a stolen token gets at
        // most (codes per day x 5) guesses a day against 1,000,000 codes.
        RateLimiter::for('pool-change-request', function (Request $request) {
            $customerId = $request->user()?->id;

            $perHour = Limit::perHour(config('rate_limits.pool_change_request.per_customer_per_hour'))->by("pool-change-request-hour:{$customerId}");
            $perDay = Limit::perDay(config('rate_limits.pool_change_request.per_customer_per_day'))->by("pool-change-request-day:{$customerId}");

            return [$perHour, $perDay];
        });
    }

    /**
     * Dates in JSON responses keep the app timezone (APP_TIMEZONE, e.g.
     * Asia/Dubai) with its offset, for example "2026-12-01T12:37:43+04:00".
     * Without this, Laravel would convert every date in JSON to UTC.
     */
    private function configureDateOutput(): void
    {
        Carbon::serializeUsing(function (Carbon $date) {
            return $date->toIso8601String();
        });
    }

    /**
     * Trust the load balancer in front of the app, so ip() (used by the rate
     * limiters and the audit log) is the real client IP and not the balancer's.
     * TRUSTED_PROXIES: comma-separated IPs/CIDRs, or "*" (only if the app is
     * reachable through the balancer alone). Empty = trust nobody (local development).
     */
    private function configureTrustedProxies(): void
    {
        $configuredProxies = config('app.trusted_proxies');

        if (blank($configuredProxies)) {
            return;
        }

        if ($configuredProxies === '*') {
            TrustProxies::at('*');

            return;
        }

        $proxyList = array_map('trim', explode(',', $configuredProxies));
        TrustProxies::at($proxyList);
    }
}
