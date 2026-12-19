<?php

namespace App\Listeners;

use Illuminate\Auth\Events\Login;
use Illuminate\Auth\SessionGuard;
use Illuminate\Support\Facades\Auth;

/**
 * Keeps the time of the last real sign-in in the session as `login_at`
 * (password, Google or Apple: every one of them fires Login).
 *
 * A session that was brought back by the "keep me signed in" cookie gets no
 * time at all. "Sign in with Divers Hub" (TopsideSignInController) asks for
 * a sign-in no older than 30 minutes before it shows a diver's details to an
 * operator, so the next person at a shared tablet cannot share the previous
 * diver's details with one click.
 */
class RecordSignInTime
{
    public const SESSION_KEY = 'login_at';

    public function handle(Login $event): void
    {
        $guard = Auth::guard($event->guard);
        if (!$guard instanceof SessionGuard) {
            return;
        }
        $session = $guard->getSession();
        if ($guard->viaRemember()) {
            $session->forget(self::SESSION_KEY);
            return;
        }
        $session->put(self::SESSION_KEY, now()->getTimestamp());
    }
}
