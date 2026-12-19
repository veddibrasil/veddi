<!doctype html>
<html lang="pt-BR">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
<meta name="csrf-token" content="{{ csrf_token() }}">
<title>{{ $title }} · Veddi</title>
@isset($scope)<link rel="manifest" href="/{{ $scope }}/manifest.webmanifest">@endisset
@vite(['resources/css/app.css','resources/js/app.js'])
@livewireStyles
</head>
<body class="min-h-screen bg-slate-950 text-slate-50 antialiased">
{{ $slot }}
@livewireScripts
@isset($scope)<script>navigator.serviceWorker?.register('/{{ $scope }}/sw.js',{scope:'/{{ $scope }}'})</script>@endisset
</body></html>
