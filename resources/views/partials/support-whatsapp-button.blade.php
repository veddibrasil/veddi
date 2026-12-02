@php
    $supportWhatsappNumber = config('services.support.whatsapp_number');
@endphp

{{-- Nas telas operacionais do PDV o botão flutuante cobria a ação principal (barra "Ir para pagamento"
     no mobile, rodapé do carrinho no desktop). Suporte segue disponível nas demais telas. --}}
@if ($supportWhatsappNumber && ! request()->routeIs('admin.pdv.checkout', 'admin.pdv.tabs'))
    <a
        href="https://wa.me/{{ $supportWhatsappNumber }}"
        target="_blank"
        rel="noopener noreferrer"
        class="max-lg:hidden fixed bottom-4 right-5 z-50 flex items-center gap-2 pl-3 pr-4 py-3 rounded-full bg-green-500 hover:bg-green-600 shadow-lg transition-colors"
        title="Suporte via WhatsApp"
    >
        <svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 32 32" class="w-6 h-6 fill-white shrink-0">
            <path d="M16.001 3C9.373 3 4 8.373 4 15c0 2.386.7 4.607 1.905 6.472L4 29l7.72-1.865A11.94 11.94 0 0016.001 27C22.627 27 28 21.627 28 15S22.627 3 16.001 3zm0 21.818a9.78 9.78 0 01-4.99-1.37l-.358-.213-4.584 1.107 1.132-4.47-.234-.372A9.79 9.79 0 016.182 15c0-5.415 4.404-9.818 9.819-9.818 5.414 0 9.818 4.403 9.818 9.818 0 5.414-4.404 9.818-9.818 9.818zm5.35-7.35c-.293-.147-1.734-.856-2.003-.955-.269-.098-.464-.147-.66.147-.195.293-.757.955-.928 1.15-.171.196-.342.22-.635.073-.293-.147-1.236-.456-2.354-1.453-.87-.776-1.457-1.735-1.629-2.028-.171-.293-.018-.451.129-.598.132-.132.293-.342.44-.514.146-.171.195-.293.293-.489.098-.196.049-.367-.024-.514-.073-.147-.66-1.59-.904-2.178-.238-.572-.48-.494-.66-.503l-.562-.01c-.196 0-.514.073-.783.367-.269.293-1.026 1.003-1.026 2.446 0 1.443 1.05 2.837 1.196 3.033.147.196 2.067 3.156 5.008 4.427.7.302 1.246.483 1.672.618.702.223 1.341.192 1.847.117.563-.084 1.734-.709 1.978-1.394.244-.685.244-1.272.171-1.394-.073-.122-.269-.196-.562-.343z"/>
        </svg>
        <span class="text-white text-sm font-semibold whitespace-nowrap">Suporte</span>
    </a>
@endif
