<?php

namespace App\Providers;

use App\Support\ApacheReview\AnthropicApiReviewer;
use App\Support\ApacheReview\ClaudeCliReviewer;
use App\Support\ApacheReview\Reviewer;
use App\Support\DisplaySettings;
use App\Support\TrustedProxyList;
use Filament\Schemas\Schema;
use Filament\Support\Facades\FilamentTimezone;
use Filament\Tables\Table;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Middleware\TrustProxies;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        // AI review of the Apache configuration: claude -p (development, staging) or the Messages API (production).
        $this->app->bind(Reviewer::class, fn () => match (config('discover.ai.driver')) {
            'api' => new AnthropicApiReviewer(config('discover.ai.api_key')),
            'cli' => new ClaudeCliReviewer,
            default => throw new \RuntimeException('Analyse IA désactivée (DISCOVER_AI_DRIVER)'),
        });
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        // Only named proxies are believed, and only for the address and scheme: never the Host header.
        if ($proxies = TrustedProxyList::parse(config('discover.trusted_proxies'))) {
            TrustProxies::at($proxies);
            TrustProxies::withHeaders(Request::HEADER_X_FORWARDED_FOR | Request::HEADER_X_FORWARDED_PORT | Request::HEADER_X_FORWARDED_PROTO);
        }

        // The panel shows dates as the settings say; lazy, so nothing is read while artisan boots.
        FilamentTimezone::set(fn () => DisplaySettings::timezone());
        Table::configureUsing(fn (Table $table) => $table
            ->defaultDateDisplayFormat(fn () => DisplaySettings::dateFormat())
            ->defaultDateTimeDisplayFormat(fn () => DisplaySettings::dateTimeFormat()));
        Schema::configureUsing(fn (Schema $schema) => $schema
            ->defaultDateDisplayFormat(fn () => DisplaySettings::dateFormat())
            ->defaultDateTimeDisplayFormat(fn () => DisplaySettings::dateTimeFormat()));

        // Enrollment tokens are guessable only by brute force: keep it slow.
        RateLimiter::for('enroll', fn (Request $request) => Limit::perMinute(10)->by($request->ip()));

        RateLimiter::for('inventory', fn (Request $request) => Limit::perMinute(30)
            ->by($request->user()?->currentAccessToken()?->id ?: $request->ip()));

        // Enough to read every section of about 8 servers in a minute. Laravel authenticates before it
        // throttles, so a wrong token is not counted: a 40-character random token cannot be guessed anyway.
        RateLimiter::for('read-api', fn (Request $request) => Limit::perMinute(120)->by($request->ip()));
    }
}
