const scope = '__SCOPE__'
const offline = scope + '/offline.html'
const cacheName = 'veddi-v2-' + scope
self.addEventListener('install', event => {
    event.waitUntil(caches.open(cacheName).then(cache => cache.add(offline)).then(() => self.skipWaiting()))
})
self.addEventListener('activate', event => {
    event.waitUntil(
        caches.keys()
            .then(keys => Promise.all(keys.filter(k => k.endsWith('-' + scope) && k !== cacheName).map(k => caches.delete(k))))
            .then(() => self.clients.claim())
    )
})
self.addEventListener('fetch', event => {
    if (event.request.mode !== 'navigate') return
    event.respondWith(fetch(event.request, {cache:'no-store'}).catch(() => caches.match(offline)))
})
self.addEventListener('push', event => {
    if (!event.data || scope !== '/gestor') return
    const payload = event.data.json()
    event.waitUntil(self.registration.showNotification('Veddi Gestão', {
        body:payload.title, tag:payload.key, data:payload.url, icon:'/favicon/web-app-manifest-192x192.png'
    }))
})
self.addEventListener('notificationclick', event => {
    event.notification.close()
    const url = new URL(event.notification.data, self.location.origin)
    if (url.origin === self.location.origin) event.waitUntil(clients.openWindow(url.href))
})
