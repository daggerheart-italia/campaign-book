<?php

namespace App\Providers;

use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;
use Illuminate\Support\Str;
use RuntimeException;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        //
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        if (! config('app.version')) {
            $version = @file_get_contents(base_path('VERSION'));

            if ($version === false) {
                throw new RuntimeException('Unable to read the application version from VERSION.');
            }

            config(['app.version' => trim($version)]);
        }

        RateLimiter::for('auth-login', function (Request $request): Limit {
            $email = Str::transliterate(Str::lower((string) $request->input('email', '')));

            return Limit::perMinute((int) config('throttle.guest_login', 10))
                ->by($email.'|'.$request->ip());
        });

        RateLimiter::for('auth-register', function (Request $request): Limit {
            return Limit::perMinute((int) config('throttle.guest_register', 10))
                ->by((string) $request->ip());
        });

        RateLimiter::for('auth-password', function (Request $request): Limit {
            $email = Str::transliterate(Str::lower((string) $request->input('email', '')));

            return Limit::perMinute((int) config('throttle.guest', 5))
                ->by($email.'|'.$request->ip());
        });
    }
}
