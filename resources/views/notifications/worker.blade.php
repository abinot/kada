self.addEventListener('push', event => {
    const message = event.data?.json() ?? {};
    event.waitUntil(self.registration.showNotification(message.title || 'کادا', {
        body: message.body,
        tag: message.tag,
        lang: 'fa',
        dir: 'rtl',
    }));
});

self.addEventListener('notificationclick', event => {
    event.notification.close();
    event.waitUntil(clients.openWindow(@js(route('notifications.index', [], false))));
});
