{{--
    The plain shell for the "Sign in with Divers Hub" pages
    (docs/app-api/TOPSIDE-SIGNIN.md): the account pages' card and colours,
    without the app's menus, chat button or install prompts. Someone here is
    in the middle of a booking on an operator's site and has one question to
    answer.
--}}
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex, nofollow">
    <title>{{ $pageTitle ?? 'Divers Hub' }}</title>
    <link rel="icon" href="{{ asset('assets') }}/img/favicon.ico">
    <link rel="stylesheet" href="https://fonts.googleapis.com/css?family=Roboto:300,400,500,700">
    <link href="{{ asset('assets') }}/css/material-dashboard.css?v=3.0.1" rel="stylesheet">
    <link href="{{ asset('assets') }}/css/divershub.css?v={{ config('divehub.version') }}" rel="stylesheet">
    <style>
        .dh-ts-test { background: #b0532a; color: #fff; font-weight: 700; text-align: center; padding: 8px 12px; border-radius: 12px; margin-bottom: 14px; font-size: .85rem; }
        .dh-ts-who { font-size: .85rem; margin-bottom: 14px; }
        .dh-ts-who form { display: inline; }
        .dh-ts-who button { background: none; border: 0; padding: 0; color: inherit; text-decoration: underline; cursor: pointer; }
        .dh-ts-items { list-style: none; padding: 0; margin: 0 0 14px; text-align: left; }
        .dh-ts-items li { display: flex; gap: 10px; align-items: flex-start; padding: 10px 0; border-bottom: 1px solid rgba(0,0,0,.08); }
        .dh-ts-items input { margin-top: 4px; width: 18px; height: 18px; flex: none; }
        .dh-ts-items small { display: block; opacity: .75; }
        .dh-ts-text { font-size: .9rem; text-align: left; }
        .dh-ts-foot { font-size: .8rem; opacity: .8; margin-top: 14px; text-align: left; }
        .dh-ts-buttons { display: grid; gap: 10px; }
    </style>
</head>
<body class="dh-auth-body">
<div class="dh-auth">
    <main class="dh-auth-main">
        <div class="dh-auth-card">
            <img class="dh-auth-logo" src="{{ asset('assets') }}/img/logos/logo_circle.png" alt="" width="72" height="72">
            @yield('card')
        </div>
    </main>
</div>
</body>
</html>
