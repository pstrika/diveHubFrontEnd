<?php

namespace App\Http;

use Illuminate\Foundation\Http\Kernel as HttpKernel;

class Kernel extends HttpKernel
{
    /**
     * The application's global HTTP middleware stack.
     *
     * These middleware are run during every request to your application.
     *
     * @var array
     */
    protected $middleware = [
        \App\Http\Middleware\BlockBotTripFilters::class,
        \App\Http\Middleware\EnforceCanonicalHost::class,
        \App\Http\Middleware\NoindexOtherHosts::class,
        \App\Http\Middleware\LogSlowRequests::class,
        // \App\Http\Middleware\TrustHosts::class,
        \App\Http\Middleware\TrustProxies::class,
        \Fruitcake\Cors\HandleCors::class,
        \App\Http\Middleware\PreventRequestsDuringMaintenance::class,
        \Illuminate\Foundation\Http\Middleware\ValidatePostSize::class,
        \App\Http\Middleware\TrimStrings::class,
        \Illuminate\Foundation\Http\Middleware\ConvertEmptyStringsToNull::class,
    ];

    /**
     * The application's route middleware groups.
     *
     * @var array
     */
    protected $middlewareGroups = [
        'web' => [
            \App\Http\Middleware\EncryptCookies::class,
            \Illuminate\Cookie\Middleware\AddQueuedCookiesToResponse::class,
            \Illuminate\Session\Middleware\StartSession::class,
            // \Illuminate\Session\Middleware\AuthenticateSession::class,
            \Illuminate\View\Middleware\ShareErrorsFromSession::class,
            \App\Http\Middleware\VerifyCsrfToken::class,
            \Illuminate\Routing\Middleware\SubstituteBindings::class,
            \App\Http\Middleware\UpdateLastSeen::class,
            // Shop portal (2026-11-13): finishes a shop invite or QR scan
            // after sign in. Does nothing unless one of its two cookies is set.
            \App\Http\Middleware\PendingShopLinks::class,
        ],

        'api' => [
            // \Laravel\Sanctum\Http\Middleware\EnsureFrontendRequestsAreStateful::class,
            'throttle:api',
            \Illuminate\Routing\Middleware\SubstituteBindings::class,
        ],
    ];

    /**
     * The application's route middleware.
     *
     * These middleware may be assigned to groups or used individually.
     *
     * @var array
     */
    protected $routeMiddleware = [
        'auth' => \App\Http\Middleware\Authenticate::class,
        // Stock Laravel auth middleware, used only by stateless API routes
        // (Pablo, 2026-09-20, blog API). 'auth' above is this app's own
        // override, which unconditionally touches the session and ignores
        // its own guard argument - fine for the web routes it was written
        // for, but it crashes ("Session store not set") on the api
        // middleware group, which never starts one. Sanctum-guarded routes
        // need the real thing, not that override.
        'auth.api' => \Illuminate\Auth\Middleware\Authenticate::class,
        'topside' => \App\Http\Middleware\TopsideToken::class,
        'topside.signin' => \App\Http\Middleware\TopsideSignInGate::class,
        'auth.basic' => \Illuminate\Auth\Middleware\AuthenticateWithBasicAuth::class,
        'cache.headers' => \Illuminate\Http\Middleware\SetCacheHeaders::class,
        'can' => \Illuminate\Auth\Middleware\Authorize::class,
        //'guest' => \App\Http\Middleware\RedirectIfAuthenticated::class,
        'password.confirm' => \Illuminate\Auth\Middleware\RequirePassword::class,
        'signed' => \Illuminate\Routing\Middleware\ValidateSignature::class,
        'throttle' => \Illuminate\Routing\Middleware\ThrottleRequests::class,
        'verified' => \Illuminate\Auth\Middleware\EnsureEmailIsVerified::class,
        'admin' => \App\Http\Middleware\AdminMiddleware::class,
        'logbook' => \App\Http\Middleware\LogbookGate::class,
        'early' => \App\Http\Middleware\EarlyAccessGate::class,
        'guest' => \App\Http\Middleware\AuthenticateAsGuest::class,
        'not_guest' => \App\Http\Middleware\EnsureNotGuest::class,
        'operator.admin' => \App\Http\Middleware\OperatorAdminGate::class,
        'home.shop' => \App\Http\Middleware\HomeShopGate::class,
    ];
}
