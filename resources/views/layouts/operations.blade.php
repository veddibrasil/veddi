<!doctype html>
<html lang="pt-BR" @class(['dark' => ! ($light ?? false)]) @if(! ($light ?? false)) style="color-scheme: dark;" @endif>
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
<meta name="theme-color" content="{{ ($light ?? false) ? '#ffffff' : '#020617' }}">
<meta name="csrf-token" content="{{ csrf_token() }}">
@isset($scope)
<meta name="apple-mobile-web-app-capable" content="yes">
<meta name="apple-mobile-web-app-status-bar-style" content="black-translucent">
<link rel="apple-touch-icon" href="/favicon/web-app-manifest-192x192.png">
<link rel="manifest" href="/{{ $scope }}/manifest.webmanifest">
@endisset
<title>{{ $title }} · Veddi</title>
@vite(['resources/css/app.css','resources/js/app.js'])
@livewireStyles
</head>
<body @class(['ops-body min-h-screen antialiased', 'bg-neutral-50 text-neutral-900' => $light ?? false, 'bg-slate-950 text-slate-50' => ! ($light ?? false)])>
{{ $slot }}
@livewireScripts
@isset($scope)<script>navigator.serviceWorker?.register('/{{ $scope }}/sw.js',{scope:'/{{ $scope }}'})</script>@endisset
</body></html>
