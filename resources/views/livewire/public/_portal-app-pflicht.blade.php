{{--
    Portal als App am Handy — Pflicht-Seite (Check-in-Nachbesserungen 12/2026, Baustein D).
    Markus 16.12.2026: Pflicht am Handy; „werden wir merken ob sie genervt sind“.

    Nur eingebunden, wenn der Schalter an ist ($appPflicht !== 'aus'). $appPflicht kommt vom Server
    (PortalAppRegel::stand, gesperrte Eigenschaft): pflicht | hinweis | frei. Ob das Geraet ein Handy
    ist und ob das Portal gerade als App laeuft, weiss nur der Browser:
      · pflicht + Beruehrungsgeraet + nicht als App ⇒ Seite ueber dem ganzen Portal.
      · hinweis (hat die App schon, oeffnet aber einen Link im Browser) ⇒ schmaler Hinweis oben.
      · laeuft als App und Benachrichtigungen weder erlaubt noch abgelehnt ⇒ zweite Seite mit „Später“.
    Niemand steht vor verschlossenem Portal: „Geht bei mir nicht“ → Grund → Hilfe → „Trotzdem weiter
    im Browser“ laesst fuer diesen Besuch durch (nur im Speicher der Seite, weg beim Neuladen) und wird
    gespeichert; nach dem dritten Mal oder bei „kein eigenes Handy“ kommt die Seite nicht mehr.
    Am Einsatztag (es gibt eine Stempel-Zeile) kommt die Pflicht-Seite nicht: einchecken geht vor.
    Die Seite ist im Browser umgehbar — bekannt und fuer den Zweck in Ordnung.

    Objekt im x-data selbst (Morph, wie App-Karte). Jeder Zugriff in try/catch; ohne Alpine bleibt
    alles unsichtbar (x-cloak) und das Portal normal benutzbar.
--}}
@php
    $apTitel = $duzen ? 'Leg dir das Portal als App aufs Handy' : 'Legen Sie sich das Portal als App aufs Handy';
    $apWarum = $duzen
        ? 'So hast du es mit einem Tipp zur Hand und bekommst Bescheid, wenn es etwas Neues für dich gibt.'
        : 'So haben Sie es mit einem Tipp zur Hand und bekommen Bescheid, wenn es etwas Neues für Sie gibt.';
    $apIos = $duzen
        ? ['Tippe unten auf das Teilen-Symbol', 'Wähle „Zum Home-Bildschirm“', 'Öffne das Portal ab jetzt über das neue Symbol']
        : ['Tippen Sie unten auf das Teilen-Symbol', 'Wählen Sie „Zum Home-Bildschirm“', 'Öffnen Sie das Portal ab jetzt über das neue Symbol'];
    $apAndroid = $duzen
        ? ['Tippe oben rechts auf die drei Punkte ⋮', 'Wähle „Zum Startbildschirm hinzufügen“ oder „App installieren“', 'Öffne das Portal ab jetzt über das neue Symbol']
        : ['Tippen Sie oben rechts auf die drei Punkte ⋮', 'Wählen Sie „Zum Startbildschirm hinzufügen“ oder „App installieren“', 'Öffnen Sie das Portal ab jetzt über das neue Symbol'];
    $apSafari = $duzen ? 'Öffne das Portal in Safari, nicht in WhatsApp, Instagram oder einer anderen App.' : 'Öffnen Sie das Portal in Safari, nicht in WhatsApp, Instagram oder einer anderen App.';
    $apChrome = $duzen ? 'Öffne das Portal in Chrome, nicht in WhatsApp, Instagram oder einer anderen App.' : 'Öffnen Sie das Portal in Chrome, nicht in WhatsApp, Instagram oder einer anderen App.';
    $apHinweis = $duzen ? 'Du hast das Portal als App – öffne es am besten dort.' : 'Sie haben das Portal als App – öffnen Sie es am besten dort.';
    $apGrundFrage = $duzen ? 'Woran liegt es?' : 'Woran liegt es?';
    $apKeinHandy = $duzen ? 'Kein Problem. Du kannst das Portal im Browser nutzen.' : 'Kein Problem. Sie können das Portal im Browser nutzen.';
    $apAnderes = $duzen
        ? 'Du kannst das Portal erst einmal im Browser nutzen. Wenn du Hilfe brauchst, melde dich bei uns.'
        : 'Sie können das Portal erst einmal im Browser nutzen. Wenn Sie Hilfe brauchen, melden Sie sich bei uns.';
    $apPushText = $duzen
        ? 'Wir sagen dir Bescheid, wenn es neue Einsätze gibt oder du noch eingecheckt bist.'
        : 'Wir sagen Ihnen Bescheid, wenn es neue Einsätze gibt oder Sie noch eingecheckt sind.';
    $apGruende = [];
    foreach (\Platform\Recruiting\Support\PortalAppRegel::GRUENDE as $apCode => $apTexte) {
        $apGruende[$apCode] = $apTexte[$duzen ? 'du' : 'sie'];
    }
    $apSeite = 'position:fixed;inset:0;z-index:60;background:var(--bg, #f6f5f2);overflow-y:auto;align-items:flex-start;justify-content:center;padding:28px 17px';
    $apListe = 'margin:0;padding-left:20px;color:var(--ink-2);font-size:15px;line-height:1.8';
@endphp

{{-- Flex nur über Klassen: x-show nimmt beim Einblenden ein eigenes display am Element weg (Prüf-Lauf 17.12.). --}}
<style>
    .rg-ap-zeile { display: flex; }
    .rg-ap-spalte { display: flex; flex-direction: column; }
</style>

<div x-cloak
     x-data="{
        stand: '{{ in_array($appPflicht, ['pflicht', 'hinweis', 'frei'], true) ? $appPflicht : 'frei' }}',
        pushServer: {{ $pushAktiv && ($vapidPublic ?? '') !== '' ? 'true' : 'false' }},
        einsatz: {{ ($stempelZeilen ?? []) !== [] ? 'true' : 'false' }},
        alsApp: false,
        ios: false,
        android: false,
        inApp: false,
        beruehrung: false,
        nachfrage: null,
        durch: false,
        hinweisWeg: false,
        schritt: 'start',
        grund: '',
        pushOffen: false,
        pushSpaeter: false,
        pushFehler: false,
        init() {
            window.rgAppPflichtAn = true;
            try { this.alsApp = window.matchMedia('(display-mode: standalone)').matches || window.navigator.standalone === true; } catch (e) {}
            try {
                var ua = navigator.userAgent || '';
                this.ios = /iPad|iPhone|iPod/.test(ua) || (navigator.platform === 'MacIntel' && navigator.maxTouchPoints > 1);
                this.android = /Android/.test(ua);
                this.inApp = /FBAN|FBAV|Instagram|Line\/|GSA|WhatsApp/.test(ua);
            } catch (e) {}
            try { this.beruehrung = window.matchMedia('(pointer: coarse)').matches; } catch (e) {}
            try {
                this.nachfrage = window.rgInstallNachfrage || null;
                window.addEventListener('rg-install-bereit', () => { this.nachfrage = window.rgInstallNachfrage || null; });
                window.addEventListener('beforeinstallprompt', (e) => { e.preventDefault(); window.rgInstallNachfrage = e; this.nachfrage = e; });
                window.addEventListener('appinstalled', () => { this.nachfrage = null; this.durch = true; });
                window.addEventListener('rg-push-stand', (e) => {
                    var s = e && e.detail;
                    if (s === 'an' || s === 'abgelehnt') { this.pushSpaeter = true; }
                    if (s === 'fehler' || s === 'aus') { this.pushFehler = true; }
                });
            } catch (e) {}
            try {
                this.pushOffen = this.pushServer && ('serviceWorker' in navigator) && ('PushManager' in window)
                    && ('Notification' in window) && Notification.permission === 'default';
            } catch (e) { this.pushOffen = false; }
        },
        get geraet() { return this.ios ? 'iphone' : (this.android ? 'android' : 'sonstiges'); },
        get zeigePflicht() { return this.stand === 'pflicht' && !this.einsatz && this.beruehrung && !this.alsApp && !this.durch; },
        get zeigeHinweis() { return this.stand === 'hinweis' && this.beruehrung && !this.alsApp && !this.hinweisWeg; },
        get zeigePush() { return this.alsApp && this.pushOffen && !this.pushSpaeter; },
        async ablegen() {
            var n = this.nachfrage;
            if (!n) { return; }
            try { n.prompt(); var wahl = await n.userChoice; if (wahl && wahl.outcome === 'accepted') { this.durch = true; } } catch (e) {}
            this.nachfrage = null;
            window.rgInstallNachfrage = null;
        },
        tourAbstimmen() {
            var offen = this.zeigePflicht || this.zeigePush;
            var war = window.rgAppSeiteOffen === true;
            window.rgAppSeiteOffen = offen;
            if (war && !offen) { window.dispatchEvent(new Event('rg-tour-auto')); }
        },
        waehle(g) { this.grund = g; this.schritt = 'hilfe'; },
        weiter() {
            this.durch = true;
            try { this.$wire.appGehtNicht(this.grund, this.geraet); } catch (e) {}
        },
        pushEinschalten() {
            this.pushFehler = false;
            try { window.dispatchEvent(new CustomEvent('rg-push-einschalten')); } catch (e) { this.pushFehler = true; }
        }
     }"
     x-effect="tourAbstimmen()">

    {{-- Schmaler Hinweis: hat die App schon, ist aber gerade im Browser (z. B. ueber einen WhatsApp-Link). --}}
    <div x-show="zeigeHinweis" class="rg-ap-zeile" style="position:fixed;top:0;left:0;right:0;z-index:30;background:var(--surface, #fff);border-bottom:1px solid var(--line, #e4e2dc);padding:9px 14px;align-items:center;gap:11px;font-size:13px;color:var(--ink-2)">
        <span style="flex:1">{{ $apHinweis }}</span>
        <button type="button" aria-label="Hinweis ausblenden" @click="hinweisWeg = true" style="border:0;background:transparent;font-size:20px;line-height:1;color:var(--ink-3);padding:2px 6px">×</button>
    </div>

    {{-- Pflicht-Seite: liegt ueber dem ganzen Portal. --}}
    <div x-show="zeigePflicht" role="dialog" aria-modal="true" aria-label="{{ $apTitel }}" class="rg-ap-zeile" style="{{ $apSeite }}">
        <div class="card kachel" style="width:100%;max-width:440px">

            <div x-show="schritt === 'start'" class="rg-ap-spalte" style="gap:13px">
                <h3 style="margin:0;font-size:19px">{{ $apTitel }}</h3>
                <p>{{ $apWarum }}</p>

                <p class="klein" x-show="inApp && ios">{{ $apSafari }}</p>
                <p class="klein" x-show="inApp && !ios">{{ $apChrome }}</p>

                <div x-show="nachfrage !== null">
                    <button type="button" class="btn primary" @click="ablegen()">Jetzt als App ablegen</button>
                </div>

                <div x-show="nachfrage === null && ios" class="rg-ap-spalte" style="gap:7px">
                    <p style="font-weight:600;color:var(--ink)">{{ $duzen ? 'So geht es auf deinem iPhone:' : 'So geht es auf Ihrem iPhone:' }}</p>
                    <ol style="{{ $apListe }}">
                        <li>
                            {{ $apIos[0] }}
                            <svg width="16" height="18" viewBox="0 0 16 18" fill="none" stroke="currentColor" stroke-width="1.6" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" style="vertical-align:-3px">
                                <path d="M8 11V1.5M4.5 5 8 1.5 11.5 5"/>
                                <path d="M5.5 7.5H3a1 1 0 0 0-1 1V16a1 1 0 0 0 1 1h10a1 1 0 0 0 1-1V8.5a1 1 0 0 0-1-1h-2.5"/>
                            </svg>
                        </li>
                        <li>{{ $apIos[1] }}</li>
                        <li>{{ $apIos[2] }}</li>
                    </ol>
                </div>

                <div x-show="nachfrage === null && !ios" class="rg-ap-spalte" style="gap:7px">
                    <p style="font-weight:600;color:var(--ink)">{{ $duzen ? 'So geht es auf deinem Handy:' : 'So geht es auf Ihrem Handy:' }}</p>
                    <ol style="{{ $apListe }}">
                        <?php foreach ($apAndroid as $apZeile): ?>
                            <li>{{ $apZeile }}</li>
                        <?php endforeach; ?>
                    </ol>
                </div>

                <button type="button" class="btn" @click="schritt = 'gruende'">Geht bei mir nicht</button>
            </div>

            <div x-show="schritt === 'gruende'" class="rg-ap-spalte" style="gap:11px">
                <h3 style="margin:0;font-size:19px">{{ $apGrundFrage }}</h3>
                <?php foreach ($apGruende as $apCode => $apText): ?>
                    <button type="button" class="btn" style="text-align:left" @click="waehle('{{ $apCode }}')">{{ $apText }}</button>
                <?php endforeach; ?>
                <button type="button" class="btn" style="border:0;background:transparent;color:var(--ink-3)" @click="schritt = 'start'">Zurück</button>
            </div>

            <div x-show="schritt === 'hilfe'" class="rg-ap-spalte" style="gap:13px">
                <h3 style="margin:0;font-size:19px" x-text="({{ \Illuminate\Support\Js::from($apGruende) }})[grund] || ''"></h3>

                <div x-show="grund === 'finde_nicht' || grund === 'gibt_es_nicht'" class="rg-ap-spalte" style="gap:9px">
                    <div x-show="ios" class="rg-ap-spalte" style="gap:7px">
                        <p>{{ $apSafari }}</p>
                        <ol style="{{ $apListe }}">
                            <li>{{ $duzen ? 'Das Teilen-Symbol ist ein Viereck mit einem Pfeil nach oben. Es steht unten in der Mitte oder oben rechts.' : 'Das Teilen-Symbol ist ein Viereck mit einem Pfeil nach oben. Es steht unten in der Mitte oder oben rechts.' }}</li>
                            <li>{{ $duzen ? 'Wische in der Liste nach unten bis „Zum Home-Bildschirm“.' : 'Wischen Sie in der Liste nach unten bis „Zum Home-Bildschirm“.' }}</li>
                            <li>{{ $duzen ? 'Tippe oben rechts auf „Hinzufügen“.' : 'Tippen Sie oben rechts auf „Hinzufügen“.' }}</li>
                        </ol>
                    </div>
                    <div x-show="!ios" class="rg-ap-spalte" style="gap:7px">
                        <p>{{ $apChrome }}</p>
                        <ol style="{{ $apListe }}">
                            <?php foreach ($apAndroid as $apZeile): ?>
                                <li>{{ $apZeile }}</li>
                            <?php endforeach; ?>
                        </ol>
                    </div>
                </div>
                <p x-show="grund === 'kein_handy'">{{ $apKeinHandy }}</p>
                <p x-show="grund === 'anderes'">{{ $apAnderes }}</p>

                <button type="button" class="btn primary" x-show="grund === 'finde_nicht' || grund === 'gibt_es_nicht'" @click="schritt = 'start'">{{ $duzen ? 'Ich versuche es noch einmal' : 'Ich versuche es noch einmal' }}</button>
                <button type="button" class="btn" @click="weiter()">Trotzdem weiter im Browser</button>
                <button type="button" class="btn" style="border:0;background:transparent;color:var(--ink-3)" @click="schritt = 'gruende'">Zurück</button>
            </div>
        </div>
    </div>

    {{-- Zweite Seite: laeuft als App, Benachrichtigungen weder erlaubt noch abgelehnt. --}}
    @if ($pushAktiv)
        <div x-show="zeigePush" role="dialog" aria-modal="true" aria-label="Benachrichtigungen einschalten" class="rg-ap-zeile" style="{{ $apSeite }}">
            <div class="card kachel" style="width:100%;max-width:440px;gap:13px">
                <h3 style="margin:0;font-size:19px">Benachrichtigungen einschalten</h3>
                <p>{{ $apPushText }}</p>
                <p class="klein" x-show="pushFehler">{{ $duzen ? 'Das hat nicht geklappt. Versuch es bitte noch einmal.' : 'Das hat nicht geklappt. Versuchen Sie es bitte noch einmal.' }}</p>
                <button type="button" class="btn primary" @click="pushEinschalten()">Einschalten</button>
                <button type="button" class="btn" style="border:0;background:transparent;color:var(--ink-3)" @click="pushSpaeter = true">Später</button>
            </div>
        </div>
    @endif
</div>
