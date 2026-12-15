/* New-order push for the admin panel. The push carries no data: the worker asks the server what is new, then shows it. */
self.addEventListener('install', function () { self.skipWaiting(); });
self.addEventListener('activate', function (e) { e.waitUntil(self.clients.claim()); });

self.addEventListener('push', function (event) {
    event.waitUntil(
        fetch('/admin/order-alerts/latest', { credentials: 'same-origin', headers: { 'Accept': 'application/json' } })
            .then(function (r) { return r.ok ? r.json() : null; })
            .catch(function () { return null; })
            .then(function (d) {
                d = d || {};
                return self.registration.showNotification(d.title || 'New order', {
                    body: d.body || 'A new order has arrived.',
                    tag: d.tag || 'new-order',
                    renotify: true,
                    requireInteraction: true,
                    vibrate: [250, 120, 250, 120, 400],
                    data: { url: d.url || '/admin' }
                });
            })
    );
});

self.addEventListener('notificationclick', function (event) {
    event.notification.close();
    var url = (event.notification.data && event.notification.data.url) || '/admin';
    event.waitUntil(self.clients.matchAll({ type: 'window', includeUncontrolled: true }).then(function (list) {
        for (var i = 0; i < list.length; i++) {
            if ('focus' in list[i]) { list[i].navigate(url); return list[i].focus(); }
        }
        return self.clients.openWindow(url);
    }));
});
