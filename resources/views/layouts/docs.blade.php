@props([
    'title' => null,
])

<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}" class="scroll-smooth" style="color-scheme: light">
    <head>
        <meta name="color-scheme" content="light" />
        <script>
            (() => {
                const forceLight = () => {
                    document.documentElement.classList.remove('dark');
                    document.documentElement.style.colorScheme = 'light';
                    document.body?.classList.remove('dark');
                };
                forceLight();
                window.addEventListener('pageshow', forceLight);
                document.addEventListener('livewire:navigated', () => {
                    if (document.body?.hasAttribute('data-docs-light')) {
                        forceLight();
                    }
                });
            })();
        </script>
        @include('partials.head', ['title' => $title, 'disableAppearance' => true])
    </head>
    <body data-docs-light class="min-h-screen bg-[#f8f8fb] font-sans text-zinc-800">
        {{ $slot }}
    </body>
</html>
