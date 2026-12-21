<!DOCTYPE html>
<html lang="de">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
    <meta name="csrf-token" content="{{ csrf_token() }}">
    <meta name="robots" content="noindex, nofollow">
    <title>{{ $title ?? 'Mein Portal' }}</title>

    {{--
        Portal als App (Spec Jobs anbieten 6.6, Markus 13.11.2026). Nur wo die
        Huelle ein Manifest mitgibt (PortalShell::render) — die Konto-Seiten
        teilen dieses Layout und haben keinen Token.
    --}}
    @if (!empty($manifestUrl))
        <link rel="manifest" href="{{ $manifestUrl }}">
        <meta name="theme-color" content="#0e535e">
        <link rel="apple-touch-icon" href="/recruiting/portal-app/icon-192.png">
        <meta name="apple-mobile-web-app-capable" content="yes">
        <meta name="mobile-web-app-capable" content="yes">
        <meta name="apple-mobile-web-app-title" content="Rheingedeck">
        <script>
            // Android/Chrome meldet die Installierbarkeit meist beim ersten Laden — oft
            // VOR der Anmeldung, die App-Karte kommt erst danach per Morph (Skripte
            // laufen dabei nicht). Deshalb hier im Layout auffangen, die Karte holt
            // sie sich ab (Gesamtpruefung Minor 2). Weggeklickt ⇒ der Browser behaelt
            // seinen eigenen Hinweis.
            (function () {
                try {
                    if (window.rgPortalAppFang) { return; }
                    window.rgPortalAppFang = true;
                    window.addEventListener('beforeinstallprompt', function (e) {
                        try { if (!window.rgAppPflichtAn && localStorage.getItem('rg-portal-app-karte') === 'weg') { return; } } catch (x) {}
                        e.preventDefault();
                        window.rgInstallNachfrage = e;
                        window.dispatchEvent(new Event('rg-install-bereit'));
                    });
                } catch (e) {}
            })();
        </script>
    @endif

    {{--
        Eigenes Layout, bewusst OHNE platform::layouts.guest.

        Drei Gruende, alle aus Canvas 67 bzw. schmerzhafter Erfahrung:
          · Die Markenfarben sollen NUR hier gelten, nicht in der uebrigen App.
          · Kein Tailwind, kein x-ui-styles — damit erbt kein Eingabefeld ein
            dark:text-white in eine weisse Karte (Vorfall 08/2026).
          · Der Entwurf bringt seine eigene CSS mit. Sie zu uebernehmen ist
            treuer als sie mit fremden Bausteinen nachzubauen.

        Folge: Im neuen Portal werden KEINE x-ui-Komponenten benutzt. Reines
        HTML mit der Stilvorlage des Entwurfs.
    --}}
    <link rel="preconnect" href="https://fonts.bunny.net">
    <link rel="stylesheet" href="https://fonts.bunny.net/css?family=chau-philomene-one:400|inter:400,500,600,700&display=swap">

    @include('recruiting::layouts.portal-styles')

    {{--
        Aus dem Telefonrahmen ausbrechen.

        Im Entwurf steckt der Bildschirm in einem gezeichneten Handy: feste
        690px Hoehe, runde Ecken, Rahmen. Im echten Portal IST der Bildschirm
        das Fenster. Nur diese wenigen Regeln aendern sich — alles andere
        bleibt wie abgenommen.
    --}}
    @verbatim
    <style>
        html, body { height: 100% }

        /* Native Bedienelemente (Kalender im Datumsfeld) sollen der Seite
           folgen. Ohne das steht im Dunkelmodus ein dunkler Kalender-Glyph in
           einem hellen Feld und ist nicht zu sehen — der Fix vom 06.08.2026
           im alten Portal, hier als Regel statt als erzwungenes Hell. */
        :root { color-scheme: light }
        @media (prefers-color-scheme: dark) {
            :root:not([data-theme="light"]) { color-scheme: dark }
        }
        body.portal-body {
            margin: 0;
            background: var(--ground);
            color: var(--ink);
            font-family: var(--body);
            -webkit-font-smoothing: antialiased;
        }
        /* Der Bildschirm fuellt das Fenster; auf breiten Schirmen mittig und
           schmal, damit die Zeilen lesbar bleiben. */
        .portal-body .screen {
            height: 100dvh;
            max-width: 520px;
            margin: 0 auto;
            border-radius: 0;
            background: var(--surface);
        }
        @supports not (height: 100dvh) { .portal-body .screen { height: 100vh } }
        @media (min-width: 560px) {
            .portal-body .screen { box-shadow: var(--shadow) }
        }
        /* Fusszeile ueber der Heimtaste des iPhones freihalten. */
        .portal-body .tabbar { padding-bottom: calc(13px + env(safe-area-inset-bottom)) }
        /* Reiter-Beschriftung einzeilig (29.10.2026). */
        .portal-body .tab { white-space: nowrap; font-size: 11px }

        /* Solange Alpine noch nicht wach ist, ist kein Bereich markiert —
           dann zeigt der erste. Ohne das blitzt beim Laden eine leere Seite. */
        .portal-body .scroll:not(:has(.pane.on)) > .pane:first-of-type { display: flex }

        /* --- Anmeldung: im Entwurf nicht enthalten, im Geist des Entwurfs --- */
        .portal-body .card.login { padding: 17px; display: flex; flex-direction: column; gap: 15px }
        /* 21.12.2026 (Einladung an alle): .scroll ist eine Flex-Spalte und .card hat
           overflow:hidden — damit darf die Karte unter ihre Inhaltshoehe schrumpfen.
           War die Seite hoeher als das Handy (Hinweis oben, Fehlermeldung, drei Wege
           unten), wurde die Karte abgeschnitten und der Knopf „Anmelden“ bzw. „Konto
           anlegen“ war weg. Nichts schrumpft, die Seite rollt. */
        .portal-body .screen.anmeldung .scroll > * { flex-shrink: 0 }
        .portal-body .feld { display: flex; flex-direction: column; gap: 6px }
        .portal-body .feld .n { font-size: 13px; font-weight: 600; color: var(--ink-2) }
        .portal-body .feld input, .portal-body .feld select {
            font-family: var(--body); font-size: 16px; color: var(--ink);
            background: var(--surface-2); border: 1px solid var(--line-2);
            border-radius: var(--r); padding: 11px 12px; width: 100%;
            box-sizing: border-box; appearance: none;
        }
        .portal-body .feld input:focus, .portal-body .feld select:focus {
            outline: none; border-color: var(--brand);
            box-shadow: 0 0 0 3px color-mix(in srgb, var(--brand) 22%, transparent);
        }
        /* 16px ist Absicht: darunter zoomt iOS beim Antippen ins Feld hinein. */

        /* --- Konto-Seiten: Rangfolge statt lauter gleich lauter Kaesten ---
           Der Hauptweg ist die Anmeldung. Die Wege zurueck sind Ausnahmen und
           treten optisch zurueck; der Einladungscode ist eine Fusszeile und
           kein zweiter Kasten. Die Abstaende sind bewusst UNGLEICH: was
           zusammengehoert rueckt zusammen, zwischen den Gruppen steht Luft —
           gleiche Abstaende ueberall waren der Grund fuer das Gedraengte.

           Alles haengt an .konto und nicht an .anmeldung: die Anmeldung der
           Portal-Huelle (portal-shell) traegt .anmeldung ebenfalls und soll
           sich nicht mit veraendern. */
        .portal-body .screen.konto .greet { margin-top: 7px; margin-bottom: 4px }
        .portal-body .screen.konto .card.login { padding: 19px; gap: 16px }

        /* Die Wege zurueck gehoeren zusammen und stehen deshalb eng
           untereinander; die Luft steht davor, nicht zwischen ihnen. Die
           17px Zwischenraum der .scroll kommen oben drauf. */
        .portal-body .screen.konto .wege {
            display: flex; flex-direction: column; align-items: flex-start;
            gap: 0; margin-top: 10px;
        }
        /* Leiser Textknopf statt Umriss-Kasten. min-height haelt die
           Trefferflaeche am Handy bei 44px, auch wenn die Schrift klein ist. */
        .portal-body .screen.konto .weg {
            border: none; background: none; padding: 10px 2px;
            font-family: var(--body); font-size: 13.5px; font-weight: 600;
            color: var(--brand-mid); cursor: pointer;
            text-align: left; width: auto; min-height: 44px;
        }
        .portal-body .screen.konto .weg:hover { color: var(--brand); text-decoration: underline }

        /* Der Einladungscode: eine abgesetzte Zeile am Fuss. Ein Haarstrich
           statt eines Rahmens um einen Rahmen. */
        .portal-body .screen.konto .fuss-konto {
            margin-top: 12px; padding-top: 19px;
            border-top: 1px solid var(--line);
            font-size: 13px; color: var(--ink-3); line-height: 1.6;
        }
        /* Der Verweis steht auf einer eigenen Zeile statt mitten im Satz:
           so ist die Trefferflaeche die ganze Zeilenbreite und hoch genug
           zum Antippen, ohne dass ein Inline-Polster in die Nachbarzeile
           ragt. */
        .portal-body .screen.konto .fuss-konto a {
            color: var(--brand-mid); font-weight: 600;
            display: block; padding: 11px 0 0;
        }

        /* Haken mit Text daneben (z. B. „Ich habe das Dokument gelesen“). Eigene Klasse statt .feld:
           .feld input macht aus JEDEM Eingabefeld einen breiten Kasten ohne Haken — das Kaestchen sah
           aus wie ein leeres Textfeld und liess sich kaum treffen (Sebastian 10.12.2026). */
        .portal-body .haken-zeile {
            display: flex; align-items: flex-start; gap: 11px; cursor: pointer; padding: 6px 0;
        }
        .portal-body .haken-zeile input {
            width: 24px; height: 24px; margin: 0; flex: none;
            accent-color: var(--brand); cursor: pointer;
        }
        .portal-body .haken-zeile .n { font-size: 15px; font-weight: 600; color: var(--ink-2); line-height: 24px }

        /* "Auf diesem Geraet angemeldet bleiben": Kaestchen links, Text und
           Hinweis rechts daneben. Eigene Klasse statt .feld, weil .feld input
           volle Breite und appearance:none setzt. 22px Kaestchen und die
           ganze Zeile als Trefferflaeche — am Handy gut zu treffen. */
        .portal-body .screen.konto .bleiben {
            display: flex; align-items: flex-start; gap: 11px; cursor: pointer;
        }
        .portal-body .screen.konto .bleiben input {
            width: 22px; height: 22px; margin: 0; flex: none;
            accent-color: var(--brand); cursor: pointer;
        }
        .portal-body .screen.konto .bleiben-text { display: flex; flex-direction: column; gap: 3px }
        .portal-body .screen.konto .bleiben .n { font-size: 14px; font-weight: 600; color: var(--ink-2); line-height: 22px }
        .portal-body .screen.konto .bleiben-hinweis { font-size: 12px; color: var(--ink-3); line-height: 1.4 }

        /* Der Passworthinweis unter dem Feld. .hint des Entwurfs ist WEISSE
           Schrift auf dem dunklen Praesentationsband und wird nur unterhalb
           940px Fensterbreite eingefaerbt — in einer hellen Karte am Rechner
           stand der Hinweis damit unsichtbar da. Benutzt wird .hint nur auf
           diesen beiden Seiten. */
        .portal-body .feld .hint {
            margin-top: 0; text-align: left; font-size: 12px;
            color: var(--ink-3); line-height: 1.4;
        }

        /* ---------- Handy: die Seitenleiste des Entwurfs schlaeft ---------- */
        .portal-body .brail { display: none }

        /* Die zwei Listen stehen auf dem Handy untereinander. Der Entwurf
           setzt .bcols von Haus aus zweispaltig — das gilt erst am Rechner.
           align-items: stretch ist Pflicht: der Entwurf bringt fuers Raster
           align-items:start mit, und im Stapel hiesse das "nur so breit wie
           der Inhalt" — die Karte "Liegt vor" endete rechts zu frueh. */
        .portal-body .bcols { display: flex; flex-direction: column; align-items: stretch; gap: 17px }

        /* ---------- Rechner: Seitenleiste statt Reiterleiste ----------
           So sieht es im Entwurf aus (.bbody/.brail/.bmain). Dieselben
           Bereiche, dasselbe Markup — nur ein anderes Gestell. */
        @media (min-width: 900px) {
            .portal-body .screen {
                display: grid;
                grid-template-columns: 240px minmax(0, 1fr);
                max-width: 1120px;
                height: calc(100dvh - 48px);
                margin: 24px auto;
                border: 1px solid var(--line);
                border-radius: 14px;
                overflow: hidden;
            }
            /* Kopf- und Fussleiste sind die Handy-Fassung. */
            .portal-body .screen > .appbar,
            .portal-body .screen > .tabbar { display: none }
            .portal-body .brail { display: flex }

            /* min-height:0 ist Pflicht: ohne das waechst ein Grid-Kind an
               seinem Inhalt und scrollt nicht, sondern schiebt. */
            .portal-body .scroll { padding: 26px 30px 34px; gap: 19px; min-height: 0 }
            .portal-body .brail { min-height: 0; overflow-y: auto }
            .portal-body .greet h2 { font-size: 27px }
            .portal-body .next { padding: 21px }
            .portal-body .next h3 { font-size: 25px }

            /* Anmeldung: eine schmale Karte in der Mitte, nicht der
               Zweispalter des angemeldeten Portals. */
            .portal-body .screen.anmeldung {
                display: flex;
                grid-template-columns: none;
                max-width: 430px;
                height: auto;
                margin: 7vh auto;
            }
            .portal-body .screen.anmeldung .scroll {
                padding: 26px 28px 32px;
                overflow: visible;
            }

            .portal-body .bcols {
                display: grid;
                grid-template-columns: minmax(0, 1.2fr) minmax(0, 1fr);
                align-items: start;
                gap: 19px;
            }
            /* Steht nur eine der beiden Listen da, nimmt sie die ganze
               Breite statt der linken Spalte. */
            .portal-body .bcols > :only-child { grid-column: 1 / -1 }
        }

        /* Die Navigationspunkte sind bei uns Knoepfe, im Entwurf waren es
           unbedienbare Divs — die Knopf-Eigenheiten wegraeumen. */
        .portal-body .rnav {
            border: none; background: none; width: 100%;
            font-family: var(--body); text-align: left; cursor: pointer;
        }
        .portal-body .rnav:hover { background: var(--surface-3) }
        .portal-body .rnav.on:hover { background: var(--brand-tint) }

        /* --- Kleinigkeiten, die der Entwurf nicht kannte --- */
        /* Fehlermeldung der Anmeldung: rot, nicht gelb — .alert bringt von
           Haus aus den warnenden Ton mit. */
        .portal-body .alert.crit { background: var(--crit-bg) }
        .portal-body .alert.crit .txt { color: var(--crit) }

        .portal-body .leer { padding: 17px; font-size: 14px; color: var(--ink-3); line-height: 1.5 }
        .portal-body .fuss { margin: 9px 2px 0; font-size: 12.5px; color: var(--ink-3); line-height: 1.5 }

        /* Aufgabenzeilen sind jetzt Knoepfe (Upload antippen) — der Entwurf
           kannte sie nur als Deko-Divs. */
        .portal-body .task.tap { cursor: pointer; background: none; border: none;
            color: inherit; font-family: var(--body); text-align: left; width: 100%; padding-right: 13px }
        .portal-body .task.tap:hover { background: var(--surface-2) }

        /* --- Upload-Formular: Ueberlagerung ueber dem ganzen Bildschirm --- */
        .portal-body .upload-overlay {
            /* fixed statt absolute: .screen hat keinen positionierten
               Vorfahren, ein absolute-Overlay wuerde sich am Wurzelelement
               ausrichten — das gilt zufaellig genauso, ist aber nicht
               garantiert, sobald sich .screen einmal aendert. */
            position: fixed; inset: 0; z-index: 20;
            background: color-mix(in srgb, black 45%, transparent);
            display: flex; align-items: flex-end; justify-content: center;
        }
        /* Das Nachweis-Blatt kann UEBER dem offenen Gruppen-Blatt aufgehen
           (Kachel im Fenster Gesundheit). Beide haben z-index 20, das
           Gruppen-Blatt steht spaeter im DOM und gewaenne -- deshalb eins
           hoeher. */
        .portal-body .upload-overlay.nachweis-overlay { z-index: 21 }
        /* Kacheln der Startseite (29.10.2026): Innenabstand, lesbarer Text; Links als Knopf ohne Unterstrich. */
        .portal-body .card.kachel { padding: 17px; display: flex; flex-direction: column; gap: 11px }
        .portal-body .card.kachel p { margin: 0; color: var(--ink-2); font-size: 14px; line-height: 1.5 }
        .portal-body .card.kachel p.klein { color: var(--ink-3); font-size: 13px }
        .portal-body a.btn { text-decoration: none }
        /* Profil-Ring auf Start als Knopf (29.10.2026): Browser-Knopfstil zuruecksetzen. */
        .portal-body button.ring-row { width: 100%; border: none; text-align: left; font: inherit; color: inherit; cursor: pointer }
        .portal-body button.ring-row .chev { margin-left: auto; color: var(--ink-3) }
        /* Sichttest 29.10.2026 (hell/dunkel, Handy):
           - .kicker (spaeter in der Vorlage) faerbte die Kasten-Ueberschrift
             dunkeltuerkis auf dunkeltuerkis — im hellen Modus unlesbar.
           - <button class="mini"> erbt keine Schriftfarbe (Browser-Vorgabe
             schwarz) — im dunklen Modus schwarz auf dunkel. */
        .portal-body .next .kicker { color: var(--brand-light); opacity: 1 }
        .portal-body .mini:not(.primary) { color: var(--ink) }
        /* Alpine: nichts aufblitzen lassen, bevor x-show entschieden hat (Startbildschirm-Hinweis). */
        [x-cloak] { display: none !important }
        /* Einklappbare Bereiche in "Dokumente & Infos" (Portal-Feinschliff 29.10.2026). */
        .portal-body details.klapp > summary {
            cursor: pointer; list-style: none; display: flex; align-items: center; gap: 8px;
            min-height: 36px;
        }
        .portal-body details.klapp > summary::-webkit-details-marker { display: none }
        .portal-body details.klapp > summary::after {
            content: '›'; margin-left: auto; font-size: 18px; line-height: 1;
            transform: rotate(90deg); transition: transform .15s;
        }
        .portal-body details.klapp[open] > summary::after { transform: rotate(-90deg) }
        .portal-body details.klapp .klapp-kurz { text-transform: none; letter-spacing: 0; font-weight: 500; color: var(--ink-3) }
        @media (min-width: 900px) {
            .portal-body .upload-overlay { align-items: center }
        }
        .portal-body .upload-sheet {
            width: 100%; max-width: 440px; background: var(--surface);
            border-radius: 16px 16px 0 0; padding: 20px 19px calc(19px + env(safe-area-inset-bottom));
            display: flex; flex-direction: column; gap: 13px;
            box-shadow: var(--shadow);
            /* Pilot-Review 28.10.: hoeher als der Bildschirm (Adresse,
               Unterschrift, offene Tastatur) ragte das Blatt oben hinaus —
               Kopf und × unerreichbar. Jetzt scrollt es in sich. */
            max-height: 90vh; max-height: 90dvh; overflow-y: auto; overscroll-behavior: contain;
        }
        @media (min-width: 900px) {
            .portal-body .upload-sheet { border-radius: 14px; padding: 24px }
        }
        .portal-body .upload-head { display: flex; align-items: center; justify-content: space-between; gap: 12px }
        .portal-body .upload-head h3 { margin: 0; font-family: var(--display); font-size: 20px }
        .portal-body .upload-close {
            border: none; background: var(--surface-3); color: var(--ink-2);
            width: 30px; height: 30px; border-radius: 50%; font-size: 18px;
            line-height: 1; cursor: pointer; flex: none;
        }
        .portal-body .upload-sub { margin: -6px 0 0; font-size: 13px; color: var(--ink-2); line-height: 1.5 }
        .portal-body .upload-status { font-size: 12.5px; color: var(--ink-2) }
        .portal-body .upload-sheet input[type="file"] {
            font-family: var(--body); font-size: 13.5px; color: var(--ink);
            background: var(--surface-2); border: 1px solid var(--line-2);
            border-radius: var(--r); padding: 11px 12px; width: 100%; box-sizing: border-box;
        }

        /* --- Profil (Task 7): Gruppenzeilen, Kacheln, Pflicht-Rand --- */
        .portal-body .grouprow.tap { cursor: pointer; background: none; border: none;
            border-bottom: 1px solid var(--line); width: 100%; text-align: left; font: inherit; color: inherit }
        .portal-body .grouprow.tap:hover { background: var(--surface-2) }
        .portal-body .up.tap { cursor: pointer; font: inherit; color: inherit; width: 100% }
        .portal-body .feld.fehlt input, .portal-body .feld.fehlt select { border-color: var(--crit) }

        /* F4: Ablaufdatum eines Nachweises -- im Profil nur lesbar. Bewusst
           kein deaktiviertes Eingabefeld: ein graues Feld sieht kaputt aus
           und laedt zum Antippen ein. */
        .portal-body .feld .fest {
            font-size: 15px; color: var(--ink); background: var(--surface-2);
            border: 1px solid var(--line); border-radius: var(--r);
            padding: 11px 12px;
        }
        .portal-body .feld .fest-hinweis { font-size: 12px; color: var(--ink-3); line-height: 1.4 }

        /* Erfolgsmeldung nach dem Speichern (F5) -- .alert bringt von Haus
           aus den warnenden Ton mit, hier ist es eine gute Nachricht. */
        .portal-body .alert.ok { background: var(--ok-bg) }
        .portal-body .alert.ok .txt { color: var(--ok) }

        /* Kurze Tour (_portal-tour, 11.12.2026). Über allem, auch über den
           Blättern (z-index 20/21). Die Sperre fängt jeden Tipp ab; das
           „Loch“ dunkelt mit seinem Schatten alles außer dem gezeigten
           Element ab und lässt selbst keine Klicks durch (pointer-events). */
        /* Die Huelle selbst nimmt keinen Platz ein (am Rechner ist .screen ein Raster). */
        .portal-body .rg-tour { position: fixed; top: 0; left: 0; width: 0; height: 0; z-index: 40 }
        .portal-body .rg-tour-sperre { position: fixed; inset: 0; z-index: 40; background: transparent }
        .portal-body .rg-tour-sperre.dunkel { background: rgba(6, 26, 30, .62) }
        .portal-body .rg-tour-loch {
            position: fixed; z-index: 41; pointer-events: none; border-radius: 12px;
            box-shadow: 0 0 0 9999px rgba(6, 26, 30, .62), 0 0 0 3px var(--brand-light);
            transition: top .25s ease, left .25s ease, width .25s ease, height .25s ease;
        }
        .portal-body .rg-tour-loch.aus { display: none }
        .portal-body .rg-tour-blase {
            position: fixed; z-index: 42; background: var(--surface); color: var(--ink);
            border-radius: var(--r-card); box-shadow: 0 6px 20px -6px rgba(0, 0, 0, .35); padding: 16px 16px 14px;
            border-top: 3px solid var(--brand);
            /* Nie höher als der Bildschirm: sonst lägen „Weiter“ und „Überspringen“ außerhalb (21.12.2026). */
            max-height: calc(100vh - 24px); max-height: calc(100dvh - 24px); overflow-y: auto; box-sizing: border-box;
        }
        .portal-body .rg-tour-blase h3 { font-family: var(--display); font-weight: 400; font-size: 19px; margin: 0 0 6px }
        .portal-body .rg-tour-blase p { font-size: 14.5px; line-height: 1.5; color: var(--ink-2); margin: 0 }
        .portal-body .rg-tour-knoepfe { display: flex; align-items: center; gap: 8px; margin-top: 14px }
        .portal-body .rg-tour-knoepfe .btn { width: auto; padding: 9px 14px }
        .portal-body .rg-tour-luecke { flex: 1 }
        .portal-body .rg-tour-weg {
            border: none; background: none; padding: 9px 2px; cursor: pointer;
            font-family: var(--body); font-size: 13px; font-weight: 600; color: var(--ink-3);
        }
        /* Neuheit (Vorschuss): Plakette in der Blase, Rahmen pulsiert sanft. */
        .portal-body .rg-tour-blase.neu { border-top-color: var(--brand-light) }
        .portal-body .rg-tour-plakette {
            display: inline-block; margin: 0 0 6px; padding: 2px 9px; border-radius: 999px;
            background: var(--brand); color: #fff; font-family: var(--body);
            font-size: 11px; font-weight: 700; letter-spacing: .06em; text-transform: uppercase;
        }
        .portal-body .rg-tour-loch.glanz { animation: rg-tour-glanz 1.6s ease-in-out infinite }
        @keyframes rg-tour-glanz {
            0%, 100% { box-shadow: 0 0 0 9999px rgba(6, 26, 30, .62), 0 0 0 3px var(--brand-light) }
            50% { box-shadow: 0 0 0 9999px rgba(6, 26, 30, .62), 0 0 0 7px var(--brand-light) }
        }
        @media (prefers-reduced-motion: reduce) {
            .portal-body .rg-tour-loch { transition: none }
            .portal-body .rg-tour-loch.glanz { animation: none }
        }
    </style>
    @endverbatim
    @livewireStyles
</head>
<body class="portal-body">
    {{ $slot }}
    @livewireScripts
    {{-- Datei-Ansicht: in der iPhone-App oeffnet „PDF öffnen“ die Datei im Portal, mit eigenem „Zurück“. --}}
    <script src="/recruiting/portal-app/datei-ansicht.js" defer></script>
</body>
</html>
