const CACHE='paint-room-shell-PAINT_SHELL_REVISION';
const SHELL=['/offline.html','/manifest.webmanifest','/icons/icon-192.png','/brand/wordmark.svg',
    '/css/management.css','/css/components.css','/design/tokens.css','/css/paint-room.css','/css/entry.css',
    '/js/offline.js','/js/pwa.js','/js/client.js','/js/entry.js','/js/management.js','/design/texte-de.json',
    '/fonts/instrumentsans.woff2','/fonts/bricolagegrotesque.woff2'];
self.addEventListener('install',event=>{
    event.waitUntil(caches.open(CACHE).then(cache=>cache.addAll(SHELL)));
});
self.addEventListener('activate',event=>{
    event.waitUntil((async()=>{
        for (const key of await caches.keys()) if (key.startsWith('paint-room-shell-') && key!==CACHE) await caches.delete(key);
        await self.clients.claim();
    })());
});
self.addEventListener('message',event=>{
    if (event.data==='SKIP_WAITING') event.waitUntil(self.skipWaiting());
});
self.addEventListener('fetch',event=>{
    const {request}=event;
    const url=new URL(request.url);
    if (request.method!=='GET' || url.origin!==self.location.origin || url.pathname.startsWith('/auth/') || url.pathname.endsWith('/socket')) return;
    if (request.mode==='navigate') {
        event.respondWith(fetch(request).catch(async()=>await caches.match('/offline.html') || Response.error()));
    } else if (SHELL.includes(url.pathname) && !url.search) {
        event.respondWith(caches.open(CACHE).then(async cache=>await cache.match(request) || fetch(request)));
    }
});
