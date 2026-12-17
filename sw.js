// Service Worker: empfängt den (leeren) Push und holt die Aufträge vom Server.
self.addEventListener('install', () => self.skipWaiting());
self.addEventListener('activate', (e) => e.waitUntil(self.clients.claim()));

self.addEventListener('push', (event) => {
  event.waitUntil((async () => {
    let shown = false;
    try {
      const sub = await self.registration.pushManager.getSubscription();
      const res = await fetch('api.php?action=pending', {
        method: 'POST',
        headers: { 'Content-Type': 'application/json' },
        body: JSON.stringify({ endpoint: sub && sub.endpoint }),
        cache: 'no-store',
      });
      const data = await res.json();
      for (const m of (data.messages || [])) {
        await self.registration.showNotification('🧹 Neuer Auftrag', {
          body: (m.from ? m.from + ': ' : '') + m.text,
          tag: 'auftrag-' + m.id,
          icon: 'icon-192.png',
          badge: 'icon-192.png',
          requireInteraction: true,
          data: { url: './' },
        });
        shown = true;
      }
    } catch (e) { /* fällt unten auf generische Meldung zurück */ }
    if (!shown) {
      // Browser verlangen bei jedem Push eine sichtbare Benachrichtigung
      await self.registration.showNotification('🧹 Neuer Auftrag', {
        body: 'Öffne die App, um den Auftrag zu sehen.',
        tag: 'auftrag-generisch',
        icon: 'icon-192.png',
        data: { url: './' },
      });
    }
  })());
});

self.addEventListener('notificationclick', (event) => {
  event.notification.close();
  event.waitUntil((async () => {
    const all = await self.clients.matchAll({ type: 'window', includeUncontrolled: true });
    for (const c of all) { if ('focus' in c) return c.focus(); }
    return self.clients.openWindow(event.notification.data?.url || './');
  })());
});
