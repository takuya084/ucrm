<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}">
    <head>
        <meta charset="utf-8">
        <meta name="viewport" content="width=device-width, initial-scale=1">
        <meta name="csrf-token" content="{{ csrf_token() }}">

        <title inertia>{{ config('app.name', 'Laravel') }}</title>

        <!-- Favicon -->
        <link rel="icon" href="{{ asset('hagukumu_favicon.ico') }}">
        <link rel="icon" type="image/png" sizes="32x32" href="{{ asset('hagukumu_favicon-32x32.png') }}">
        <link rel="icon" type="image/png" sizes="16x16" href="{{ asset('hagukumu_favicon-16x16.png') }}">
        <link rel="apple-touch-icon" sizes="180x180" href="{{ asset('hagukumu_apple-touch-icon.png') }}">
        <link rel="icon" type="image/svg+xml" href="{{ asset('hagukumu.svg') }}" sizes="any">

        @unless(request()->routeIs('billing.experience'))
        <!-- Fonts -->
        <link rel="stylesheet" href="https://fonts.googleapis.com/css2?family=Noto+Sans+JP:wght@400;500;700&display=swap">

        <!-- Scripts -->
        <!-- Stripe.js -->
        <script src="https://js.stripe.com/v3/"></script>

        @endunless
        @routes
        @vite('resources/js/app.js')
        @inertiaHead
    </head>
    <body class="font-sans antialiased">
        @inertia
    </body>
</html>
