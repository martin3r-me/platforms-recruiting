/*
 * Service Worker des Mitarbeiterportals (Spec Jobs anbieten 6.6/6.7, Markus 13.11.2026).
 *
 * Bewusst NUR zwei Ereignisse: Push anzeigen und das Antippen beantworten.
 * Kein Abfangen von Anfragen, kein Cache — das Portal laedt immer frisch vom Server.
 * Ausgeliefert ueber PortalAppController::sw (Service-Worker-Allowed: /recruiting/).
 */

var PORTAL = '/recruiting/';

// Anmeldeseite der Mitarbeiter. NICHT der nackte Portal-Anfang: der gehoert der Plattform und fuehrt
// zur Microsoft-Anmeldung des Bueros (Sebastian 10.12.2026).
var ANMELDUNG = '/recruiting/konto';

// Nur Ziele im Portal dieser Seite; alles andere faellt auf die Anmeldeseite der Mitarbeiter.
// Nimmt Pfade UND volle Adressen: beim Anzeigen wird das Ziel als volle Adresse an die Benachrichtigung
// gehaengt, beim Antippen laeuft genau diese volle Adresse noch einmal hier durch. Vorher galt nur ein
// Pfad als Portal-Ziel — jeder Tipp auf eine Benachrichtigung landete deshalb auf dem Portal-Anfang.
function ziel(url) {
    try {
        if (typeof url === 'string' && url !== '') {
            var u = new URL(url, self.location.origin);
            if (u.origin === self.location.origin && u.pathname.indexOf(PORTAL) === 0 && u.pathname.length > PORTAL.length) {
                return u.href;
            }
        }
    } catch (e) {}
    return new URL(ANMELDUNG, self.location.origin).href;
}

// Eine neue Fassung gilt sofort, nicht erst, wenn alle Portal-Fenster zu sind — auf dem iPhone schlaeft die
// App oft nur. Gefahrlos, weil hier nichts abgefangen und nichts zwischengespeichert wird.
self.addEventListener('install', function () {
    self.skipWaiting();
});

self.addEventListener('push', function (event) {
    var daten = {};
    try {
        daten = event.data ? event.data.json() : {};
    } catch (e) {
        daten = {};
    }

    event.waitUntil(self.registration.showNotification(daten.title || 'Mein Rheingedeck', {
        body: daten.body || '',
        icon: '/recruiting/portal-app/icon-192.png',
        data: { url: ziel(daten.url) }
    }));
});

self.addEventListener('notificationclick', function (event) {
    event.notification.close();
    var url = ziel(event.notification.data && event.notification.data.url);

    event.waitUntil(self.clients.matchAll({ type: 'window', includeUncontrolled: true }).then(function (fenster) {
        var vorhanden = fenster.find(function (f) {
            return f.url.indexOf(self.location.origin + PORTAL) === 0 && 'focus' in f;
        });
        if (!vorhanden) {
            return self.clients.openWindow(url);
        }
        // navigate() geht nur bei Fenstern unter Kontrolle dieses Workers —
        // sonst lieber ein neues Fenster als gar keins.
        return vorhanden.focus().then(function (f) {
            var c = f || vorhanden;
            return c.navigate ? c.navigate(url) : self.clients.openWindow(url);
        }).catch(function () {
            return self.clients.openWindow(url);
        });
    }));
});
