/*
 * Datei-Ansicht im Portal (Sebastian 10.12.2026).
 *
 * Anlass: Liegt das Portal als App auf dem iPhone-Startbildschirm, oeffnet „PDF öffnen“ die Datei im
 * selben Fenster — ohne Adressleiste und ohne Zurueck. Der Mitarbeiter kam nur durch Schliessen der
 * App wieder heraus. Hier wird die Datei stattdessen IM Portal gezeigt, mit eigenem „Zurück“.
 *
 * Greift NUR in der iPhone-App (navigator.standalone) und NUR bei Links, die ein neues Fenster
 * wollen und auf das eigene Portal zeigen. Im Browser und auf Android bleibt alles wie es war.
 * Jeder Fehler faellt auf das alte Verhalten zurueck (Datei direkt oeffnen) — nie eine Sackgasse.
 */
(function () {
    'use strict';

    var BASIS = '/recruiting/';
    var BIBLIOTHEK = '/recruiting/portal-app/pdf.min.mjs';
    var HELFER = '/recruiting/portal-app/pdf.worker.min.mjs';
    var STUFEN = [1, 1.6, 2.3];
    var MAX_BREITE = 2600; // Pixel je Seite — iPhones verweigern sehr grosse Zeichenflaechen.

    /** Adresse, die hier gezeigt werden darf — sonst null. */
    function ziel(href, herkunft) {
        try {
            var u = new URL(String(href || ''), herkunft);
            if (u.origin !== herkunft || u.pathname.indexOf(BASIS) !== 0) {
                return null;
            }
            return u.href;
        } catch (e) {
            return null;
        }
    }

    /** Soll dieser Tipp abgefangen werden? link = { href, target }. */
    function abfangen(link, alsApp, herkunft) {
        if (!alsApp || !link || String(link.target || '').toLowerCase() !== '_blank') {
            return null;
        }
        return ziel(link.href, herkunft);
    }

    function alsApp() {
        try {
            return window.navigator.standalone === true;
        } catch (e) {
            return false;
        }
    }

    var offen = null;

    function stil() {
        if (document.getElementById('rg-datei-stil')) {
            return;
        }
        var s = document.createElement('style');
        s.id = 'rg-datei-stil';
        s.textContent =
            '.rg-datei{position:fixed;inset:0;z-index:2147483000;background:#525659;display:flex;flex-direction:column}' +
            '.rg-datei-kopf{flex:none;display:flex;align-items:center;gap:8px;background:#0e535e;color:#fff;' +
            'padding:calc(env(safe-area-inset-top,0px) + 8px) 10px 8px}' +
            '.rg-datei-kopf button{font:600 16px/1 system-ui,-apple-system,sans-serif;color:#fff;background:rgba(255,255,255,.16);' +
            'border:0;border-radius:10px;padding:12px 14px;min-height:44px;cursor:pointer}' +
            '.rg-datei-titel{flex:1;min-width:0;font:600 15px/1.2 system-ui,-apple-system,sans-serif;white-space:nowrap;' +
            'overflow:hidden;text-overflow:ellipsis;text-align:center}' +
            '.rg-datei-inhalt{flex:1;overflow:auto;-webkit-overflow-scrolling:touch;' +
            'padding:10px 0 calc(env(safe-area-inset-bottom,0px) + 10px)}' +
            '.rg-datei-seite{position:relative;margin:0 auto 10px;background:#fff;box-shadow:0 1px 4px rgba(0,0,0,.35)}' +
            '.rg-datei-seite canvas,.rg-datei-inhalt img{position:absolute;inset:0;width:100%;height:100%;display:block}' +
            '.rg-datei-inhalt img.rg-datei-bild{position:static;height:auto;margin:0 auto;background:#fff}' +
            '.rg-datei-meldung{color:#fff;font:500 16px/1.45 system-ui,-apple-system,sans-serif;text-align:center;padding:40px 24px}' +
            '.rg-datei-meldung button{display:block;margin:18px auto 0;font:600 16px/1 system-ui,-apple-system,sans-serif;' +
            'color:#0e535e;background:#fff;border:0;border-radius:10px;padding:14px 18px;min-height:44px}';
        document.head.appendChild(s);
    }

    function schliessen() {
        if (!offen) {
            return;
        }
        var o = offen;
        offen = null;
        try { if (o.beobachter) { o.beobachter.disconnect(); } } catch (e) {}
        try { if (o.pdf) { o.pdf.destroy(); } } catch (e) {}
        try { if (o.bildAdresse) { URL.revokeObjectURL(o.bildAdresse); } } catch (e) {}
        try { o.wurzel.parentNode.removeChild(o.wurzel); } catch (e) {}
        document.documentElement.style.overflow = o.vorher;
    }

    function meldung(text, adresse) {
        if (!offen) {
            return;
        }
        offen.inhalt.innerHTML = '';
        var m = document.createElement('div');
        m.className = 'rg-datei-meldung';
        m.textContent = text;
        if (adresse) {
            var b = document.createElement('button');
            b.type = 'button';
            b.textContent = 'Trotzdem öffnen';
            b.addEventListener('click', function () { window.location.href = adresse; });
            m.appendChild(b);
        }
        offen.inhalt.appendChild(m);
    }

    var geladen = null;

    function bibliothek() {
        if (!geladen) {
            geladen = import(BIBLIOTHEK).then(function (lib) {
                if (!lib || typeof lib.getDocument !== 'function') { throw new Error('Bibliothek unvollstaendig'); }
                lib.GlobalWorkerOptions.workerSrc = HELFER;
                return lib;
            });
            // Ein Fehlschlag (z. B. kurz kein Netz) darf den naechsten Versuch nicht blockieren.
            geladen.catch(function () { geladen = null; });
        }
        return geladen;
    }

    function zeichne(o, eintrag) {
        if (eintrag.laeuft || eintrag.stufe === o.stufe) {
            return;
        }
        eintrag.laeuft = true;
        var stufe = o.stufe;
        o.pdf.getPage(eintrag.nr).then(function (seite) {
            var basis = seite.getViewport({ scale: 1 });
            var cssBreite = eintrag.kasten.clientWidth || 320;
            var pixel = Math.min(cssBreite * (window.devicePixelRatio || 1), MAX_BREITE);
            var sicht = seite.getViewport({ scale: pixel / basis.width });
            var flaeche = document.createElement('canvas');
            flaeche.width = Math.floor(sicht.width);
            flaeche.height = Math.floor(sicht.height);
            return seite.render({ canvasContext: flaeche.getContext('2d'), viewport: sicht }).promise.then(function () {
                if (offen !== o) { return; }
                leere(eintrag);
                eintrag.kasten.appendChild(flaeche);
                eintrag.stufe = stufe;
            });
        }).catch(function () {}).then(function () {
            eintrag.laeuft = false;
            // Waehrend des Zeichnens wurde die Groesse gewechselt: noch einmal.
            if (offen === o && eintrag.sichtbar && eintrag.stufe !== o.stufe) { zeichne(o, eintrag); }
        });
    }

    /** Zeichenflaeche freigeben — sonst geht langen Dokumenten am Handy der Speicher aus. */
    function leere(eintrag) {
        var alt = eintrag.kasten.querySelector('canvas');
        if (alt) {
            alt.width = 0;
            alt.height = 0;
            eintrag.kasten.removeChild(alt);
        }
        eintrag.stufe = 0;
    }

    function breiten(o) {
        var breite = Math.max(200, o.inhalt.clientWidth - 16) * STUFEN[o.stufe - 1];
        o.seiten.forEach(function (e) {
            e.kasten.style.width = breite + 'px';
            e.kasten.style.height = (breite * e.verhaeltnis) + 'px';
        });
    }

    function zeigePdf(o, daten) {
        return bibliothek().then(function (lib) {
            // isEvalSupported:false — die PDF darf NIE Programmcode im Portal ausfuehren (CVE-2024-4367, in aelteren
            // pdf.js-Fassungen ueber praeparierte Schriften moeglich; Review 10.12.). Die mitgelieferte Fassung
            // 4.10.38 ist bereinigt, der Schalter bleibt als zweite Sicherung.
            return lib.getDocument({ data: daten, isEvalSupported: false, enableXfa: false }).promise;
        }).then(function (pdf) {
            if (offen !== o) { pdf.destroy(); return; }
            o.pdf = pdf;
            o.seiten = [];
            var kette = Promise.resolve();
            var n;
            for (n = 1; n <= pdf.numPages; n++) {
                kette = kette.then((function (nr) {
                    return function () {
                        return pdf.getPage(nr).then(function (seite) {
                            var v = seite.getViewport({ scale: 1 });
                            var kasten = document.createElement('div');
                            kasten.className = 'rg-datei-seite';
                            o.seiten.push({ nr: nr, kasten: kasten, verhaeltnis: v.height / v.width, stufe: 0, laeuft: false, sichtbar: false });
                        });
                    };
                })(n));
            }
            return kette.then(function () {
                if (offen !== o) { return; }
                o.inhalt.innerHTML = '';
                o.seiten.forEach(function (e) { o.inhalt.appendChild(e.kasten); });
                breiten(o);
                o.groesser.hidden = false;
                o.beobachter = new IntersectionObserver(function (treffer) {
                    treffer.forEach(function (t) {
                        var e = o.seiten.filter(function (x) { return x.kasten === t.target; })[0];
                        if (!e) { return; }
                        e.sichtbar = t.isIntersecting;
                        if (e.sichtbar) { zeichne(o, e); } else if (!e.laeuft) { leere(e); }
                    });
                }, { root: o.inhalt, rootMargin: '900px 0px' });
                o.seiten.forEach(function (e) { o.beobachter.observe(e.kasten); });
            });
        });
    }

    function oeffne(adresse, titel) {
        schliessen();
        stil();
        var wurzel = document.createElement('div');
        wurzel.className = 'rg-datei';
        wurzel.setAttribute('role', 'dialog');
        wurzel.setAttribute('aria-modal', 'true');
        var kopf = document.createElement('div');
        kopf.className = 'rg-datei-kopf';
        var zurueck = document.createElement('button');
        zurueck.type = 'button';
        zurueck.textContent = '‹ Zurück';
        zurueck.addEventListener('click', schliessen);
        var name = document.createElement('div');
        name.className = 'rg-datei-titel';
        name.textContent = titel || 'Dokument';
        var groesser = document.createElement('button');
        groesser.type = 'button';
        groesser.textContent = 'Größer';
        groesser.hidden = true;
        var inhalt = document.createElement('div');
        inhalt.className = 'rg-datei-inhalt';
        kopf.appendChild(zurueck);
        kopf.appendChild(name);
        kopf.appendChild(groesser);
        wurzel.appendChild(kopf);
        wurzel.appendChild(inhalt);
        document.body.appendChild(wurzel);

        var o = { wurzel: wurzel, inhalt: inhalt, groesser: groesser, stufe: 1, seiten: [], vorher: document.documentElement.style.overflow };
        offen = o;
        document.documentElement.style.overflow = 'hidden';
        groesser.addEventListener('click', function () {
            o.stufe = o.stufe >= STUFEN.length ? 1 : o.stufe + 1;
            groesser.textContent = o.stufe >= STUFEN.length ? 'Kleiner' : 'Größer';
            breiten(o);
            o.seiten.forEach(function (e) { if (e.sichtbar) { zeichne(o, e); } });
        });
        meldung('Wird geladen …', null);

        return fetch(adresse, { credentials: 'same-origin' }).then(function (antwort) {
            var art = String(antwort.headers.get('Content-Type') || '').toLowerCase();
            if (offen !== o) {
                return; // inzwischen „Zurück“ getippt oder etwas anderes geoeffnet: nichts mehr tun
            }
            if (antwort.status === 401 || antwort.status === 403 || antwort.status === 419) {
                // Sitzung abgelaufen: „Trotzdem öffnen“ fuehrte nur auf eine Fehlerseite ohne Rueckweg.
                meldung('Deine Anmeldung ist abgelaufen. Bitte geh zurück und melde dich neu an.', null);
                return;
            }
            if (!antwort.ok) {
                throw new Error('Status ' + antwort.status);
            }
            if (art.indexOf('application/pdf') === 0) {
                return antwort.arrayBuffer().then(function (daten) { return zeigePdf(o, daten); });
            }
            if (art.indexOf('image/') === 0) {
                return antwort.blob().then(function (blob) {
                    if (offen !== o) { return; }
                    o.bildAdresse = URL.createObjectURL(blob);
                    var bild = document.createElement('img');
                    bild.className = 'rg-datei-bild';
                    bild.alt = titel || '';
                    bild.src = o.bildAdresse;
                    bild.style.maxWidth = '100%';
                    inhalt.innerHTML = '';
                    inhalt.appendChild(bild);
                });
            }
            // Eine Seite oder ein anderes Dateiformat: wie bisher direkt oeffnen.
            schliessen();
            window.location.href = adresse;
        }).catch(function () {
            if (offen === o) {
                meldung('Die Datei lässt sich hier gerade nicht anzeigen.', adresse);
            }
        });
    }

    function beimTipp(ereignis) {
        if (ereignis.defaultPrevented || ereignis.button > 0) {
            return;
        }
        var el = ereignis.target;
        while (el && el.nodeType === 1 && String(el.tagName).toLowerCase() !== 'a') {
            el = el.parentNode;
        }
        if (!el || el.nodeType !== 1) {
            return;
        }
        var adresse = abfangen({ href: el.getAttribute('href'), target: el.getAttribute('target') }, alsApp(), window.location.origin);
        if (!adresse) {
            return;
        }
        ereignis.preventDefault();
        oeffne(adresse, el.getAttribute('data-datei-titel') || '');
    }

    var api = { ziel: ziel, abfangen: abfangen, oeffne: oeffne, schliessen: schliessen };
    if (typeof module !== 'undefined' && module.exports) {
        module.exports = api;
        return;
    }
    window.RgDateiAnsicht = api;
    document.addEventListener('click', beimTipp);
})();
