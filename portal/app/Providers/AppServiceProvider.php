<?php

namespace App\Providers;

use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;
use Resend\Client;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        $this->app->bind(Client::class, fn () => \Resend::client(config('services.resend.key')));
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        RateLimiter::for('oral', fn (Request $request) => [
            Limit::perMinute(2400)->by('ip:'.$request->ip()),
            Limit::perMinute(120)->by('attempt:'.hash('sha256', $request->route('token') ?? '')),
        ]);
    }
}
