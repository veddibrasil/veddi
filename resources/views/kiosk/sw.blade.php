// Service worker do PWA (totem ou fila de senhas). Só garante a tela de "sem conexão": nada de Livewire,
// pagamento ou dados do cliente passa por cache. Troque a versão para forçar a atualização nos aparelhos.
const CACHE_PREFIX = '{{ $cachePrefix }}';
const CACHE = CACHE_PREFIX + '{{ $version }}';
const OFFLINE_URL = '{{ $offlineUrl }}';

self.addEventListener('install', (event) => {
    event.waitUntil(
        caches.open(CACHE)
            .then((cache) => cache.add(new Request(OFFLINE_URL, { cache: 'reload' })))
            .then(() => self.skipWaiting()),
    );
});

self.addEventListener('activate', (event) => {
    event.waitUntil(
        caches.keys()
            // Os caches são da origem inteira: apagar só os deste app, nunca os do outro PWA.
            .then((keys) => Promise.all(keys.filter((key) => key.startsWith(CACHE_PREFIX) && key !== CACHE).map((key) => caches.delete(key))))
            .then(() => self.clients.claim()),
    );
});

self.addEventListener('fetch', (event) => {
    // Só navegação: se a rede cair, mostra a página de espera em vez do erro do navegador.
    if (event.request.mode !== 'navigate') {
        return;
    }

    event.respondWith(fetch(event.request).catch(() => caches.match(OFFLINE_URL, { cacheName: CACHE })));
});
