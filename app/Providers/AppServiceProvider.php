<?php

namespace App\Providers;

use App\Exceptions\ApiException;
use App\Models\User;
use App\Services\HealthService;
use App\Support\Permissions;
use Illuminate\Auth\Access\Response;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Events\DiagnosingHealth;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\ServiceProvider;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;

class AppServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        //
    }

    public function boot(): void
    {
        /*
        |--------------------------------------------------------------------------
        | Rate Limiting
        |--------------------------------------------------------------------------
        */

        RateLimiter::for('api', function (Request $request) {
            // Screens refresh every few seconds, and several devices may share one login.
            return Limit::perMinute(600)
                ->by($request->user()?->id ?: $request->ip());
        });

        RateLimiter::for('auth', function (Request $request) {
            $email = $request->input('email');

            // Per account, so one person's typos do not lock out everyone
            // sharing the restaurant's internet address.
            return [
                Limit::perMinute(5)->by(Str::lower(is_string($email) ? $email : '').'|'.$request->ip()),
                Limit::perMinute(30)->by('ip:'.$request->ip()),
            ];
        });

        // Per table and address: all guests may share the restaurant's one internet address.
        RateLimiter::for('guest-orders', fn (Request $request) => Limit::perMinute(10)->by($request->route('token').'|'.$request->ip()));

        // For an outside service that watches /up. It says only that something is wrong, not what.
        Event::listen(function (DiagnosingHealth $event) {
            if (array_diff(array_column(app(HealthService::class)->problems(), 'key'), ['errors'])) {
                throw new ApiException('See Settings in the app.', 503);
            }
        });

        foreach (Permissions::ROLES as $permission => $roles) {
            Gate::define($permission, fn (User $user) => $user->hasAnyRole($roles)
                ? Response::allow()
                : Response::deny('Your role does not allow this.'));
        }

        // A deactivated employee loses access at once, even with a valid token.
        Sanctum::authenticateAccessTokensUsing(
            fn ($token, bool $isValid) => $isValid && (bool) $token->tokenable?->is_active
        );

        /*
        |--------------------------------------------------------------------------
        | Eloquent Strict Mode
        |--------------------------------------------------------------------------
        |
        | Detect N+1 queries, lazy loading and mass-assignment problems
        | during development.
        |
        */

        Model::shouldBeStrict(
            ! $this->app->isProduction()
        );

        /*
        |--------------------------------------------------------------------------
        | Force HTTPS in Production
        |--------------------------------------------------------------------------
        */

        if ($this->app->isProduction()) {
            URL::forceScheme('https');
        }
    }
}