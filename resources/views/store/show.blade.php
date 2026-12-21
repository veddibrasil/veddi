<!DOCTYPE html>
<html lang="pt-BR">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>{{ $company->name }} — Cardápio Online</title>
    <meta name="description" content="{{ $company->tagline ?: 'Confira o cardápio completo e faça seu pedido online em '.$company->name }}">
    <link rel="canonical" href="{{ $canonical }}">
    <meta property="og:type" content="website">
    <meta property="og:title" content="{{ $company->name }} — Cardápio Online">
    <meta property="og:description" content="{{ $company->tagline ?: 'Peça online em '.$company->name }}">
    <meta property="og:url" content="{{ $canonical }}">
    <meta name="twitter:card" content="summary">
    <meta name="twitter:title" content="{{ $company->name }}">
    <script type="application/ld+json">{!! json_encode($jsonLd, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) !!}</script>
    @vite(['resources/css/app.css'])
</head>
<body class="bg-surface text-ink antialiased">
    <main class="mx-auto max-w-4xl px-4 py-8 space-y-8">
        <header class="flex flex-col gap-4 rounded-2xl border border-zinc-200 bg-white p-6 sm:flex-row sm:items-center sm:justify-between">
            <div>
                <h1 class="text-2xl font-bold">{{ $company->name }}</h1>
                @if ($company->tagline)
                    <p class="mt-1 text-sm text-zinc-600">{{ $company->tagline }}</p>
                @endif
                @if ($reviewsCount > 0)
                    <p class="mt-2 text-xs font-medium text-emerald-700">
                        ★ {{ number_format($reviewsAvg, 1, ',', '.') }} ({{ $reviewsCount }} avaliações)
                    </p>
                @endif
            </div>
            <div class="flex flex-col gap-2 sm:items-end">
                @if (filled($orderUrl ?? null))
                    <a href="{{ $orderUrl }}" class="inline-flex min-h-12 items-center justify-center rounded-xl bg-brand-500 px-6 py-3 text-sm font-semibold text-white hover:bg-brand-600 focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-brand-500">
                        Fazer pedido
                    </a>
                @endif
                @if (! empty($reservationsUrl))
                    <a href="{{ $reservationsUrl }}" class="inline-flex min-h-11 items-center justify-center rounded-xl border border-zinc-300 px-6 py-2 text-sm font-semibold text-zinc-800 hover:bg-zinc-50 focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-brand-500">
                        Reservar mesa
                    </a>
                @endif
            </div>
        </header>

        @if ($branches->isNotEmpty())
            <section class="grid gap-4 sm:grid-cols-2">
                @foreach ($branches as $branch)
                    <div class="rounded-xl border border-zinc-200 bg-white p-4 text-sm">
                        <h2 class="font-semibold">{{ $branch->name }}</h2>
                        <p class="text-zinc-600">{{ $branch->address }} {{ $branch->city ? '— '.$branch->city : '' }}</p>
                        @if ($branch->phone)
                            <p class="text-zinc-600">Tel: <a href="tel:+55{{ preg_replace('/\D/', '', $branch->phone) }}" class="inline-flex min-h-11 items-center font-medium text-brand-700 underline-offset-2 hover:underline sm:min-h-0">{{ $branch->phone }}</a></p>
                        @endif
                        @if ($branch->opens_at && $branch->closes_at)
                            @php $opens = substr($branch->opens_at, 0, 5); $closes = substr($branch->closes_at, 0, 5); @endphp
                            <p class="text-xs text-zinc-600">Horário: {{ $opens === '00:00' && $closes >= '23:59' ? 'aberto 24 horas' : $opens.' às '.$closes }}</p>
                        @endif
                    </div>
                @endforeach
            </section>
        @endif

        <section class="space-y-6">
            @foreach ($categories as $category)
                <div class="space-y-3">
                    <h2 class="text-lg font-bold">{{ $category->name }}</h2>
                    <div class="grid gap-3 sm:grid-cols-2">
                        @foreach ($category->products as $product)
                            <div class="flex items-start justify-between gap-3 rounded-xl border border-zinc-200 bg-white p-4">
                                <div>
                                    <h3 class="font-medium">{{ $product->name }}</h3>
                                    @if ($product->description)
                                        <p class="mt-0.5 text-xs text-zinc-600">{{ $product->description }}</p>
                                    @endif
                                </div>
                                <span class="num shrink-0 font-semibold text-brand-700">
                                    R$ {{ number_format((float) $product->price, 2, ',', '.') }}
                                </span>
                            </div>
                        @endforeach
                    </div>
                </div>
            @endforeach
        </section>

        @if (filled($orderUrl ?? null) && $branches->isNotEmpty() && $categories->sum(fn ($category) => $category->products->count()) >= 10)
            <div class="flex flex-col sm:items-end">
                <a href="{{ $orderUrl }}" class="inline-flex min-h-12 items-center justify-center rounded-xl bg-brand-500 px-6 py-3 text-sm font-semibold text-white hover:bg-brand-600 focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-brand-500">
                    Fazer pedido
                </a>
            </div>
        @endif

        @if ($neighborhoods !== [])
            <section class="rounded-xl border border-zinc-200 bg-white p-4 text-xs text-zinc-600">
                <strong class="block text-sm text-zinc-800 mb-1">Bairros atendidos</strong>
                {{ implode(' · ', $neighborhoods) }}
            </section>
        @endif
    </main>
</body>
</html>
