@extends('topside.layout', ['pageTitle' => $title])

@section('card')
    <h1 class="dh-auth-title">{{ $title }}</h1>
    <p class="dh-ts-text">{{ $message }}</p>
@endsection
