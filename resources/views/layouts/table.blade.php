<!DOCTYPE html>
<html lang="pt-BR" class="h-full">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0, viewport-fit=cover">
    <meta name="csrf-token" content="{{ csrf_token() }}">
    {{-- Link do QR é secreto por mesa: fora de buscadores e sem vazar no Referer. --}}
    <meta name="robots" content="noindex, nofollow">
    <meta name="referrer" content="no-referrer">
    <title>{{ $title ?? (isset($currentCompany) ? $currentCompany->name.' · Mesa' : config('app.name')) }}</title>
    @vite(['resources/css/app.css', 'resources/js/app.js'])
    @isset($currentCompany)
        <x-company-theme :company="$currentCompany" />
    @endisset
    <link rel="icon" type="image/svg+xml" href="/favicon/favicon.svg" />
    <link rel="preconnect" href="https://fonts.bunny.net" crossorigin>
    <link href="https://fonts.bunny.net/css?family=nunito-sans:400,600,700&display=swap" rel="stylesheet" media="print" onload="this.media='all'">
</head>
<body class="min-h-full bg-neutral-50 font-sans text-neutral-900 antialiased">
    {{ $slot }}
</body>
</html>
