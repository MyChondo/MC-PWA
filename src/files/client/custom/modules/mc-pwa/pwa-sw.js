/**
 * MC PWA – service worker.
 * Served via ?entryPoint=pwaServiceWorker so its scope covers the whole app.
 */
'use strict';

self.addEventListener('install', function () {
    self.skipWaiting();
});

self.addEventListener('activate', function (event) {
    event.waitUntil(self.clients.claim());
});

// A push message that can carry text (the user turned this on) is shown with its text only while
// the session on this device is alive. Without a session, or when this cannot be checked in time,
// the neutral text from the payload is shown.
var SESSION_CHECK_TIMEOUT = 4000;

var isSessionAlive = function () {
    var check = fetch(new URL('api/v1/McPwa/session', self.registration.scope).href, {
        credentials: 'same-origin',
        cache: 'no-store',
        headers: {'X-Requested-With': 'XMLHttpRequest'},
    })
        .then(function (response) {
            return response.ok;
        })
        .catch(function () {
            return false;
        });

    var timeout = new Promise(function (resolve) {
        setTimeout(function () {
            resolve(false);
        }, SESSION_CHECK_TIMEOUT);
    });

    return Promise.race([check, timeout]);
};

self.addEventListener('push', function (event) {
    var data = {};

    try {
        data = event.data ? event.data.json() : {};
    } catch (e) {
        data = {title: 'CRM', body: event.data ? event.data.text() : ''};
    }

    var title = data.title || 'CRM';

    var options = {
        body: data.body || '',
        tag: data.tag || undefined,
        data: {url: data.url || ''},
        icon: new URL('?entryPoint=pwaIcon&size=192', self.registration.scope).href,
    };

    if (!data.genericBody) {
        event.waitUntil(self.registration.showNotification(title, options));

        return;
    }

    event.waitUntil(
        isSessionAlive().then(function (alive) {
            if (alive) {
                return self.registration.showNotification(title, options);
            }

            return self.registration.showNotification(data.genericTitle || 'CRM', {
                body: data.genericBody,
                tag: data.tag || undefined,
                data: {url: ''},
                icon: options.icon,
            });
        })
    );
});

self.addEventListener('notificationclick', function (event) {
    event.notification.close();

    var scope = self.registration.scope;
    var url = (event.notification.data && event.notification.data.url) || '';
    var targetUrl = scope;

    // Only open same-origin http(s) targets, whatever the push payload says.
    try {
        var resolved = new URL(url || '', scope);

        if (resolved.origin === self.location.origin && /^https?:$/.test(resolved.protocol)) {
            targetUrl = resolved.href;
        } else {
            url = '';
        }
    } catch (e) {
        url = '';
    }

    event.waitUntil(
        self.clients.matchAll({type: 'window', includeUncontrolled: true})
            .then(function (clientList) {
                for (var i = 0; i < clientList.length; i++) {
                    var client = clientList[i];

                    if (client.url.indexOf(scope) === 0 && 'focus' in client) {
                        if ('navigate' in client && url) {
                            client.navigate(targetUrl).catch(function () {});
                        }

                        return client.focus();
                    }
                }

                return self.clients.openWindow(targetUrl);
            })
    );
});

self.addEventListener('pushsubscriptionchange', function (event) {
    var subscription = event.oldSubscription || event.subscription;

    if (!subscription || !subscription.options) {
        return;
    }

    event.waitUntil(
        self.registration.pushManager
            .subscribe(subscription.options)
            .then(function (newSubscription) {
                return fetch(new URL('api/v1/McPwa/subscription', self.registration.scope).href, {
                    method: 'POST',
                    credentials: 'same-origin',
                    headers: {
                        'Content-Type': 'application/json',
                        'X-Requested-With': 'XMLHttpRequest',
                    },
                    body: JSON.stringify({
                        action: 'subscribe',
                        subscription: newSubscription.toJSON(),
                    }),
                });
            })
            .catch(function () {})
    );
});

// Network-first navigation with a minimal offline fallback page.
self.addEventListener('fetch', function (event) {
    if (event.request.mode !== 'navigate') {
        return;
    }

    event.respondWith(
        fetch(event.request).catch(function () {
            return new Response(
                '<!DOCTYPE html><html><head><meta charset="utf-8">' +
                '<meta name="viewport" content="width=device-width, initial-scale=1">' +
                '<title>Offline</title></head>' +
                '<body style="font-family:sans-serif;text-align:center;padding-top:30vh;color:#555">' +
                '<h2>&#128268; Offline</h2>' +
                '<p>No connection. Try again later.</p>' +
                '</body></html>',
                {headers: {'Content-Type': 'text/html; charset=utf-8'}}
            );
        })
    );
});
