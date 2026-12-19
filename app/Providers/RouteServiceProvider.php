<?php

namespace App\Providers;

use App\Http\Middleware\TopsideToken;
use App\Http\Middleware\TopsideSignInGate;
use App\Support\TopsideSignInSettings;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Foundation\Support\Providers\RouteServiceProvider as ServiceProvider;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Route;

class RouteServiceProvider extends ServiceProvider
{
    /**
     * The path to the "home" route for your application.
     *
     * This is used by Laravel authentication to redirect users after login.
     *
     * @var string
     */
    public const HOME = '/user-profile';

    /**
     * The controller namespace for the application.
     *
     * When present, controller route declarations will automatically be prefixed with this namespace.
     *
     * @var string|null
     */
    // protected $namespace = 'App\\Http\\Controllers';

    /**
     * Define your route model bindings, pattern filters, etc.
     *
     * @return void
     */
    public function boot()
    {
        $this->configureRateLimiting();

        $this->routes(function () {
            Route::prefix('api')
                ->middleware('api')
                ->namespace($this->namespace)
                ->group(base_path('routes/api.php'));

            Route::middleware('web')
                ->namespace($this->namespace)
                ->group(base_path('routes/web.php'));
        });
    }

    /**
     * Configure the rate limiters for the application.
     *
     * @return void
     */
    protected function configureRateLimiting()
    {
        RateLimiter::for('api', function (Request $request) {
            return Limit::perMinute(60)->by(optional($request->user())->id ?: $request->ip());
        });

        // Bearer-authenticated logbook sync (routes/api.php /dives*): a fresh
        // app install pulls every dive it doesn't hold, so a 66-dive logbook
        // tripped the generic 60/min above (iOS session, 2026-10-15). The
        // cost here is per-dive JSON, not authentication - the token
        // exchange keeps its own tight limit.
        RateLimiter::for('logbook-sync', function (Request $request) {
            return Limit::perMinute(600)->by(optional($request->user())->id ?: $request->ip());
        });

        // The read-only Topside routes (docs/app-api/TOPSIDE.md). Every
        // operator using Topside reaches us from Topside's one server, so
        // the generic limit above (60 a minute per address) would have them
        // throttle each other. A call with the right token counts against
        // that token, 600 a minute. Any other call (no token, wrong token)
        // counts against its address, 60 a minute, in a separate count: it
        // can never use up Topside's allowance, and guessing is slow.
        RateLimiter::for('topside', function (Request $request) {
            if (TopsideToken::accepts($request)) {
                return Limit::perMinute(600)->by('topside|token|' . hash('sha256', (string) $request->bearerToken()));
            }
            return Limit::perMinute(60)->by('topside|refused|' . $request->ip());
        });

        // "Sign in with Divers Hub" exchange (docs/app-api/TOPSIDE-SIGNIN.md).
        // Every exchange comes from Topside's one server, so a limit per
        // address would have all operators' sign-ins share 60 a minute
        // (review finding H3). A correctly signed call counts against this
        // server's client, 600 a minute; anything else 60 a minute per address.
        RateLimiter::for('topside-signin', function (Request $request) {
            if (TopsideSignInSettings::enabled() && TopsideSignInGate::exchangeSigned($request)) {
                return Limit::perMinute(600)->by('topside-signin|signed|' . TopsideSignInSettings::client());
            }
            return Limit::perMinute(60)->by('topside-signin|refused|' . $request->ip());
        });
    }
}
