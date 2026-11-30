<!DOCTYPE html>
<html lang="pt-BR">
<head>
    <meta charset="UTF-8">
    {{-- Zoom desabilitado de propósito (quiosque): texto já nasce >= 24 px e pinça atrapalharia o cliente seguinte. --}}
    <meta name="viewport" content="width=device-width, initial-scale=1, maximum-scale=1, user-scalable=no">
    <meta name="csrf-token" content="{{ csrf_token() }}">
    <meta name="robots" content="noindex, nofollow">
    <title>{{ isset($currentCompany) ? $currentCompany->name.' · Totem' : 'Totem' }}</title>
    <link rel="preconnect" href="https://fonts.bunny.net" crossorigin>
    <link href="https://fonts.bunny.net/css?family=nunito-sans:600,700&display=swap" rel="stylesheet">
    @vite(['resources/css/kiosk.css', 'resources/js/kiosk/kiosk.js'])
    @livewireStyles
</head>
<body oncontextmenu="return false">
    {{ $slot }}
    @livewireScripts
</body>
</html>
