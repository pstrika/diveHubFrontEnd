{{--
    "Share your details with (operator) for this booking?"
    (docs/app-api/TOPSIDE-SIGNIN.md, "The consent screen").

    Asked every booking. Name and email are the minimum and the only items
    ticked to start with; nothing else is sent unless the diver ticks it.
    Variables: $state, $operatorName, $listed, $user, $offer (key => label
    and detail), $lastAlso (labels), $test.
--}}
@extends('topside.layout', ['pageTitle' => 'Share your details with ' . $operatorName])

@section('card')
    @if($test)
        <div class="dh-ts-test">TEST: shares go to the Topside test site, not to a real operator.</div>
    @endif

    <div class="dh-ts-who">
        Signed in as {{ $user->name }}.
        Not you?
        <form method="POST" action="{{ route('TopsideSignIn.switch') }}">
            @csrf
            <input type="hidden" name="state" value="{{ $state }}">
            <button type="submit">Sign out</button>
        </form>
    </div>

    <h1 class="dh-auth-title">Share your details with {{ $operatorName }}@unless($listed) (not a Divers Hub listed operator)@endunless for this booking?</h1>

    <p class="dh-ts-text">
        {{ $operatorName }} uses Topside for bookings. Ticked items fill in the booking form, and you can change them there before you book.
        {{ $operatorName }} keeps what you book with, like any booking. Other operators see nothing.
    </p>

    <form method="POST" action="{{ route('TopsideSignIn.decide') }}">
        @csrf
        <input type="hidden" name="state" value="{{ $state }}">

        <ul class="dh-ts-items">
            <li>
                <input type="checkbox" checked disabled id="ts-name">
                <label for="ts-name">Name and email<small>{{ $user->name }}, {{ $user->email }}. Needed to sign in with Divers Hub.</small></label>
            </li>
            @foreach($offer as $key => $item)
                <li>
                    <input type="checkbox" name="share[]" value="{{ $key }}" id="ts-{{ $key }}">
                    <label for="ts-{{ $key }}">{{ $item['label'] }}<small>{{ $item['detail'] }}</small></label>
                </li>
            @endforeach
        </ul>

        @if($lastAlso)
            <p class="dh-ts-text"><em>Last time you also shared: {{ implode(', ', $lastAlso) }}.</em></p>
        @endif

        <div class="dh-ts-buttons">
            <button type="submit" name="choice" value="share" class="dh-btn dh-btn-primary dh-btn-block">Share and continue</button>
            <button type="submit" name="choice" value="decline" class="dh-btn dh-btn-block">No thanks, I'll type it</button>
        </div>
    </form>

    <p class="dh-ts-foot">
        Change these on <a href="{{ route('user-profile') }}">your profile</a>.
        Divers Hub keeps a list of what you shared and with whom.
        To take back something an operator already has, ask the operator.
    </p>
@endsection
