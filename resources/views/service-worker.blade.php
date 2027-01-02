// Shows a page of ours when Onse can't be reached. Stores nothing, on purpose.
const OFFLINE = {{ Illuminate\Support\Js::from($offline) }};

self.addEventListener('install', () => self.skipWaiting());
self.addEventListener('activate', (event) => event.waitUntil(self.clients.claim()));
self.addEventListener('fetch', (event) => {
    if (event.request.mode !== 'navigate' || event.request.method !== 'GET') {
        return;
    }
    event.respondWith(
        fetch(event.request).catch(
            () => new Response(OFFLINE, { status: 503, headers: { 'Content-Type': 'text/html; charset=utf-8', 'Cache-Control': 'no-store' } }),
        ),
    );
});
