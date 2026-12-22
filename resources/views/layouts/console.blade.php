<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}" class="dark">
    <head>
        @include('partials.head')
        <meta name="csrf-token" content="{{ csrf_token() }}">
    </head>
    <body>
        {{ $slot }}

        @livewireScripts
        @fluxScripts(['nonce' => Vite::cspNonce()])
    </body>
</html>
