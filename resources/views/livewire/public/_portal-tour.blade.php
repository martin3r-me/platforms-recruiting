{{--
    Kurze Tour durch das neue Portal (Sebastian 11.12.2026).

    Nur eingebunden, wenn die Person freigeschaltet ist ($tourFreigegeben,
    recruiting:portal-tour). Startet einmal von selbst ($tourAuto), danach nur
    noch über „Kurze Tour ansehen“ im Profil (Ereignis rg-tour-start).

    Bewusst ohne Bibliothek: ein abgedunkelter Hintergrund mit einem „Loch“ um
    das gezeigte Element (box-shadow) und eine Sprechblase daneben. Gezeigt
    werden die Reiter-Knöpfe (data-tour="nav-…"), nicht deren Inhalt — ein
    leerer Bereich soll die Tour nicht ins Leere zeigen lassen. Am Handy steht
    die Reiterleiste unten, am Rechner die Seitenleiste links: es zählt das
    Element mit data-tour, das gerade sichtbar ist.

    Das Komponenten-Objekt steht im x-data selbst (wie bei der App-Karte): nach
    der Anmeldung kommt dieses Markup per Livewire-Morph, <script> liefe dabei
    nicht. Den Reiter wechselt die Tour über das Ereignis rg-tour-reiter, auf
    das der äußere Zustand hört.
--}}
@php
    // Vorschuss (Sebastian 11.12.2026: „das vermisse ich noch“): eigener Schritt als Höhepunkt am
    // Schluss, nur wenn der Vorschuss-Kasten überhaupt erscheint (Funktion an, Firma passt). Steht
    // für genau eine Anstellung schon ein Betrag bereit, nennt die Tour ihn — das macht es greifbar.
    $tourVorschuss = isset($vorschuss) && is_array($vorschuss) && $vorschuss !== [];
    $tourVorschussBetrag = null;
    if ($tourVorschuss) {
        $frei = array_values(array_filter($vorschuss, static fn ($v) => ($v['hinweis'] ?? null) === null && ($v['verfuegbar'] ?? null) !== null));
        if (count($frei) === 1 && count($vorschuss) === 1) {
            $tourVorschussBetrag = $frei[0]['verfuegbar'] . ' € für ' . $frei[0]['monat'];
        }
    }
    // Ein- und Auschecken (Sebastian 14.12.2026): nur bei eingeschaltetem Stempeln. Die Kachel gibt es
    // nur rund um einen Einsatz — ist sie gerade da, zeigt die Tour auf sie, sonst auf „Start“, wo
    // der Knopf am Einsatztag erscheint. Die Stunden zählen auch für den Vorschuss: das sagt die Tour,
    // wenn sie den Vorschuss danach zeigt.
    $tourStempeln = !empty($stempelnAktiv);
    $tourStempelDa = $tourStempeln && !empty($stempelZeilen);
    $tourStempelVorschuss = $tourVorschuss
        ? ($duzen ? ' So stimmen deine Stunden, und nach denen richtet sich auch dein Vorschuss.' : ' So stimmen Ihre Stunden, und nach denen richtet sich auch Ihr Vorschuss.')
        : ($duzen ? ' So stimmen deine Stunden.' : ' So stimmen Ihre Stunden.');
    $tourSchritte = [
        [
            'ziel' => null,
            'reiter' => null,
            'titel' => $duzen ? 'Willkommen in deinem neuen Portal' : 'Willkommen in Ihrem neuen Portal',
            'text' => $duzen
                ? 'Wir zeigen dir kurz, wo du was findest. Dauert keine Minute.' . ($tourVorschuss ? ' Und am Ende gibt’s noch etwas Neues.' : '')
                : 'Wir zeigen Ihnen kurz, wo Sie was finden. Dauert keine Minute.' . ($tourVorschuss ? ' Und am Ende gibt’s noch etwas Neues.' : ''),
        ],
        [
            'ziel' => 'nav',
            'reiter' => null,
            'titel' => 'Vier Bereiche',
            'text' => $duzen
                ? 'Hier wechselst du zwischen den Bereichen deines Portals.'
                : 'Hier wechseln Sie zwischen den Bereichen Ihres Portals.',
        ],
        [
            'ziel' => 'nav-start',
            'reiter' => 'start',
            'titel' => 'Start',
            'text' => $duzen
                ? 'Deine Übersicht: was gerade ansteht und was noch von dir fehlt. Die rote Zahl zeigt, wie viele Punkte offen sind.'
                : 'Ihre Übersicht: was gerade ansteht und was noch von Ihnen fehlt. Die rote Zahl zeigt, wie viele Punkte offen sind.',
        ],
        [
            'ziel' => 'nav-jobs',
            'reiter' => 'jobs',
            'titel' => 'Einsätze',
            'text' => $duzen
                ? 'Freie Einsätze, für die du dich melden kannst, und deine gebuchten Einsätze mit Ort, Zeit und allen Infos.'
                : 'Freie Einsätze, für die Sie sich melden können, und Ihre gebuchten Einsätze mit Ort, Zeit und allen Infos.',
        ],
        [
            'ziel' => 'nav-docs',
            'reiter' => 'docs',
            // „und“ statt „&“: x-text kann das .amp-Span nicht setzen, und das & der Display-Schrift ist kaum lesbar.
            'titel' => 'Dokumente und Infos',
            'text' => $duzen
                ? 'Infos vom Büro, Dokumente und deine Verträge — auch die, die du noch unterschreiben musst.'
                : 'Infos vom Büro, Dokumente und Ihre Verträge — auch die, die Sie noch unterschreiben müssen.',
        ],
        [
            'ziel' => 'nav-me',
            'reiter' => 'me',
            'titel' => 'Profil',
            'text' => $duzen
                ? 'Deine Angaben, Ausweis und Nachweise. Hier ergänzt oder änderst du deine Daten.'
                : 'Ihre Angaben, Ausweis und Nachweise. Hier ergänzen oder ändern Sie Ihre Daten.',
        ],
        ...($tourStempeln ? [[
            'ziel' => $tourStempelDa ? 'stempel' : 'nav-start',
            // Verschwindet die Kachel, während die Tour läuft (Fenster zu), zeigt sie auf „Start“.
            'ersatz' => $tourStempelDa ? 'nav-start' : null,
            'reiter' => 'start',
            'titel' => 'Ein- und Auschecken',
            'text' => ($tourStempelDa
                ? ($duzen
                    ? 'Hier checkst du zu deinem Einsatz ein, wenn du anfängst, und aus, wenn du fertig bist.'
                    : 'Hier checken Sie zu Ihrem Einsatz ein, wenn Sie anfangen, und aus, wenn Sie fertig sind.')
                : ($duzen
                    ? 'Am Tag deines Einsatzes erscheint auf der Startseite der Knopf „Einchecken“. Tipp ihn an, wenn du anfängst, und „Auschecken“, wenn du fertig bist.'
                    : 'Am Tag Ihres Einsatzes erscheint auf der Startseite der Knopf „Einchecken“. Tippen Sie ihn an, wenn Sie anfangen, und „Auschecken“, wenn Sie fertig sind.'))
                . $tourStempelVorschuss,
        ]] : []),
        [
            // Nur, wenn die App-Karte gerade zu sehen ist (läuft schon als App mit Benachrichtigungen ⇒ weg).
            'ziel' => 'app',
            'reiter' => 'start',
            'optional' => true,
            'titel' => 'Tipp: als App aufs Handy',
            'text' => $duzen
                ? 'Leg dir das Portal auf den Startbildschirm und schalte Benachrichtigungen ein — dann verpasst du nichts.'
                : 'Legen Sie sich das Portal auf den Startbildschirm und schalten Sie Benachrichtigungen ein — dann verpassen Sie nichts.',
        ],
        ...($tourVorschuss ? [[
            // Optional nur zur Sicherheit: fehlt der Kasten im Browser doch, geht es ohne ihn weiter.
            'ziel' => 'vorschuss',
            'reiter' => 'start',
            'optional' => true,
            'neu' => true,
            'titel' => 'Vorschuss per Klick',
            'text' => ($duzen
                ? 'Brauchst du zwischendurch Geld? Ist alles erledigt, was bei dir ansteht, forderst du hier einen Vorschuss auf deine geleisteten Stunden an: Betrag eingeben, „Anfordern“ tippen, fertig. Kein Anruf, kein Formular.'
                : 'Brauchen Sie zwischendurch Geld? Ist alles erledigt, was bei Ihnen ansteht, fordern Sie hier einen Vorschuss auf Ihre geleisteten Stunden an: Betrag eingeben, „Anfordern“ tippen, fertig. Kein Anruf, kein Formular.')
                . ($tourVorschussBetrag !== null ? ' Gerade sind bis zu ' . $tourVorschussBetrag . ' drin.' : ''),
        ]] : []),
        [
            'ziel' => null,
            'reiter' => null,
            'titel' => 'Das war’s!',
            'text' => $duzen
                ? 'Die Tour findest du jederzeit wieder im Profil unter „Kurze Tour ansehen“.'
                : 'Die Tour finden Sie jederzeit wieder im Profil unter „Kurze Tour ansehen“.',
        ],
    ];
    $tourUeberspringen = 'Überspringen';
@endphp

<div class="rg-tour" x-cloak
     x-data="{
        schritte: @js($tourSchritte),
        auto: @js($tourAuto),
        einsatz: {{ ($stempelZeilen ?? []) !== [] ? 'true' : 'false' }},
        offen: false,
        i: 0,
        richtung: 1,
        vorher: 'start',
        loch: '',
        blase: '',
        init() {
            var neu = () => { if (this.offen) { this.messen(); } };
            window.addEventListener('resize', neu);
            window.addEventListener('orientationchange', neu);
            window.addEventListener('scroll', neu, true);
        },
        autoStart(aktuell) {
            // Am Einsatztag (Stempel-Zeile da) geht einchecken vor: die Tour kommt beim nächsten Öffnen.
            if (!this.auto || this.einsatz) { return; }
            setTimeout(() => {
                if (!this.auto) { return; }
                // Ist gerade ein Blatt offen (Nachweis, Dokument), nicht dazwischenfunken — dann beim nächsten Öffnen.
                // Liegt die Seite „Portal als App“ darüber, wartet die Tour, bis sie zu ist (rg-tour-auto).
                if (document.querySelector('.upload-overlay') || window.rgAppSeiteOffen === true) { return; }
                this.starte(aktuell);
            }, 700);
        },
        starte(aktuell) {
            if (this.offen) { return; }
            this.vorher = aktuell || 'start';
            this.i = 0;
            this.richtung = 1;
            this.offen = true;
            this.zeige();
        },
        get schritt() { return this.schritte[this.i] || {}; },
        get letzter() { return this.i >= this.schritte.length - 1; },
        ziel(name) {
            if (!name) { return null; }
            var els = document.querySelectorAll('[data-tour=' + name + ']');
            for (var k = 0; k < els.length; k++) {
                var r = els[k].getBoundingClientRect();
                if (r.width > 0 && r.height > 0) { return els[k]; }
            }
            return null;
        },
        zeige() {
            var s = this.schritt, nr = this.i;
            if (s.reiter) { this.$dispatch('rg-tour-reiter', s.reiter); }
            // Ein Reiterwechsel blendet den Bereich 0,22 s ein (und schiebt ihn dabei) — erst danach messen.
            this.$nextTick(() => setTimeout(() => {
                // Inzwischen weitergetippt (Doppeltipp): dieser Aufruf ist überholt, der neuere misst selbst.
                if (!this.offen || this.i !== nr) { return; }
                var el = this.ziel(s.ziel) || this.ziel(s.ersatz);
                if (s.ziel && !el) {
                    if (this.richtung < 0 && this.i > 0) { this.i--; this.zeige(); return; }
                    if (this.richtung > 0 && !this.letzter) { this.i++; this.zeige(); return; }
                }
                if (el) {
                    var r = el.getBoundingClientRect(), unten = window.innerHeight;
                    // Am Handy verdeckt die Reiterleiste den unteren Rand: wer darunter reicht, wird hochgeholt.
                    var leiste = document.querySelector('.tabbar');
                    if (leiste && !leiste.contains(el)) {
                        var lr = leiste.getBoundingClientRect();
                        if (lr.height > 0 && lr.top < unten) { unten = lr.top; }
                    }
                    if (r.top < 0 || r.bottom > unten) { el.scrollIntoView({ block: 'center' }); }
                }
                this.messen();
                this.$nextTick(() => { try { this.$refs.weiter.focus({ preventScroll: true }); } catch (e) {} });
            }, s.reiter ? 260 : 60));
        },
        // Zweiter Blick nach dem Zeichnen: die Höhe der Blase steht erst fest, wenn Text und Breite
        // gesetzt sind. Ragt sie dann noch aus dem Bild, wird sie hereingeholt.
        klemmen() {
            var b = this.$refs.blase;
            if (!b || !this.offen) { return; }
            var r = b.getBoundingClientRect(), vh = window.innerHeight, rand = 12;
            if (r.height <= 0) { return; }
            var t = r.top;
            if (r.bottom > vh - rand) { t = vh - rand - r.height; }
            if (t < rand) { t = rand; }
            if (Math.abs(t - r.top) > 1) {
                this.blase = this.blase.replace(/(^|;)(top|bottom|transform):[^;]*/g, '$1').replace(/;+/g, ';').replace(/^;/, '') + ';top:' + Math.round(t) + 'px';
            }
        },
        messen() {
            this.messenRoh();
            this.$nextTick(() => this.klemmen());
        },
        messenRoh() {
            var vw = window.innerWidth, vh = window.innerHeight, rand = 12, p = 6;
            var breite = Math.min(340, vw - 2 * rand);
            var el = this.ziel(this.schritt.ziel) || this.ziel(this.schritt.ersatz);
            if (!el) {
                this.loch = '';
                this.blase = 'left:' + Math.round((vw - breite) / 2) + 'px;top:50%;transform:translateY(-50%);width:' + breite + 'px';
                return;
            }
            var r = el.getBoundingClientRect();
            // Rahmen im Fenster halten: der Profil-Knopf sitzt am Handy ganz rechts am Rand.
            var l = Math.max(3, r.left - p), o = Math.max(3, r.top - p);
            var re = Math.min(vw - 3, r.right + p), u = Math.min(vh - 3, r.bottom + p);
            this.loch = 'top:' + Math.round(o) + 'px;left:' + Math.round(l) + 'px;width:' + Math.round(re - l) + 'px;height:' + Math.round(u - o) + 'px';
            // Rechner: Seitenleiste links ⇒ Blase rechts daneben. Handy: über oder unter dem Element.
            if (r.left < vw / 3 && r.right + p + 14 + breite <= vw - rand) {
                var hoeheSeite = 260;
                try { if (this.$refs.blase && this.$refs.blase.offsetHeight > 0) { hoeheSeite = this.$refs.blase.offsetHeight; } } catch (e) {}
                var oben = Math.max(rand, Math.min(r.top + r.height / 2 - 90, vh - hoeheSeite - rand));
                this.blase = 'left:' + Math.round(r.right + p + 14) + 'px;top:' + Math.round(oben) + 'px;width:' + breite + 'px';
                return;
            }
            var links = Math.max(rand, Math.min(r.left + r.width / 2 - breite / 2, vw - breite - rand));
            // Die Blase bleibt IMMER ganz im Bild (21.12.2026, Meldung „komme nicht raus, kann nicht
            // scrollen oder schließen“): ist das gezeigte Element hoch (Vorschuss-Kasten) oder das Handy
            // klein, lag sie vorher ober- oder unterhalb des Bildschirms — samt „Weiter“ und
            // „Überspringen“, und die Sperre fing jeden Tipp ab. Lieber liegt sie über dem Element.
            var hoch = 260;
            try { if (this.$refs.blase && this.$refs.blase.offsetHeight > 0) { hoch = this.$refs.blase.offsetHeight; } } catch (e) {}
            var oben2 = (r.top + r.height / 2 > vh / 2) ? r.top - p - 10 - hoch : r.bottom + p + 10;
            oben2 = Math.max(rand, Math.min(oben2, vh - hoch - rand));
            this.blase = 'left:' + Math.round(links) + 'px;top:' + Math.round(oben2) + 'px;width:' + breite + 'px';
        },
        weiter() {
            if (this.letzter) { this.ende(); return; }
            this.richtung = 1;
            this.i++;
            this.zeige();
        },
        zurueck() {
            if (this.i === 0) { return; }
            this.richtung = -1;
            this.i--;
            this.zeige();
        },
        ende() {
            this.offen = false;
            this.loch = '';
            this.$dispatch('rg-tour-reiter', this.vorher);
            if (this.auto) {
                this.auto = false;
                try { this.$wire.tourGesehen(); } catch (e) {}
            }
        }
     }"
     x-init="autoStart(tab)"
     @rg-tour-start.window="starte(tab)"
     @rg-tour-auto.window="autoStart(tab)"
     @keydown.escape.window="offen && ende()"
     @keydown.arrow-right.window="offen && weiter()"
     @keydown.arrow-left.window="offen && zurueck()">

    <div x-show="offen" style="display:none">
        {{-- Fängt jeden Tipp neben der Blase ab: während der Tour wird nichts darunter ausgelöst. --}}
        <div class="rg-tour-sperre" :class="loch === '' && 'dunkel'"></div>
        <div class="rg-tour-loch" :class="{ aus: loch === '', glanz: !!schritt.neu }" :style="loch"></div>

        <div class="rg-tour-blase" x-ref="blase" :class="schritt.neu && 'neu'" role="dialog" aria-modal="true" :aria-label="schritt.titel" :style="blase">
            <span class="rg-tour-plakette" x-show="schritt.neu" style="display:none">Neu</span>
            <h3 x-text="schritt.titel"></h3>
            <p x-text="schritt.text"></p>
            <div class="rg-tour-knoepfe">
                <button type="button" class="rg-tour-weg" x-show="!letzter" @click="ende()">{{ $tourUeberspringen }}</button>
                <span class="rg-tour-luecke"></span>
                <button type="button" class="btn" x-show="i > 0 && !letzter" @click="zurueck()">Zurück</button>
                <button type="button" class="btn primary" x-ref="weiter" @click="weiter()" x-text="i === 0 ? 'Los geht’s' : (letzter ? 'Fertig' : 'Weiter')"></button>
            </div>
        </div>
    </div>
</div>
