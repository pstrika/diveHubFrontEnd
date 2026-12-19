<?php

namespace App\Support;

use Symfony\Component\HttpFoundation\Response;

/**
 * The pages "Sign in with Divers Hub" shows on Divers Hub, with the headers
 * they all need: never inside another site's frame (so a page cannot be
 * laid under a hidden "Share" click), never cached, and no Referer sent on.
 */
final class TopsideSignInPages
{
    public static function view(string $view, array $data = [], int $status = 200): Response
    {
        return self::guard(response()->view($view, $data, $status));
    }

    public static function problem(string $title, string $message, int $status): Response
    {
        return self::view('topside.problem', ['title' => $title, 'message' => $message], $status);
    }

    public static function guard(Response $response): Response
    {
        $response->headers->set('Content-Security-Policy', "frame-ancestors 'none'");
        $response->headers->set('X-Frame-Options', 'DENY');
        $response->headers->set('Cache-Control', 'no-store, private');
        $response->headers->set('Referrer-Policy', 'no-referrer');
        return $response;
    }
}
