{{--
    Ein-/Auschecken in der Einsatz-Karte (Sebastian 10.12.2026). Bekommt ALLES als Variable:
    zeile (aus PortalStempeln::zeilen), mitTag (bool: Tag + Schichtzeit davor, bei mehreren Tagen), meldung (?string).
    Nur im Portal eingebettet eingebunden — die Knoepfe rufen die Aktionen des Portals ($parent = PortalShell),
    das die Sitzung prueft. Die Seite hinter dem WhatsApp-Link bindet diese Datei nie ein.
    Doppeltipp: wire:loading wirkt hier nicht (die Anfrage laeuft auf dem Portal, nicht auf dieser Komponente) —
    deshalb sperrt sich der Knopf selbst fuer 4 Sekunden. Sonst checkte ein zweiter Tipp gleich wieder aus,
    weil nach dem Einchecken an derselben Stelle „Auschecken“ steht.
    Auschecken fragt vorher nach (laesst sich nicht selbst zuruecknehmen) — deshalb dort kein wire:click,
    sondern Nachfrage, Sperre und Aufruf in einem Alpine-Klick.
    Texte wie in der Stempel-Kachel der Startseite (_stempel-kachel), hier immer in der Du-Form wie die ganze Seite.
    Ende nachmelden (Markus 16.12.2026): ist das Zeitfenster zu und kann_nachmelden gesetzt, stehen statt
    „Zeitfenster vorbei“ zwei Felder (Tag, Uhrzeit) und „Ende melden“. Die Angabe ist nur ein Vorschlag —
    geprueft wird sie auf dem Server (PortalStempeln::nachmelden), freigegeben vom Projektleiter.
    Eingabefelder mit fester heller Farbe: im dunklen Handy-Modus waeren sie sonst unlesbar (Fix 06.08.2026).
--}}
@php
    $stempelId = (int) $zeile['assignment_id'];
    $stempelZusammen = '';
    if ($zeile['zustand'] === 'ausgecheckt') {
        $stempelZusammen = $zeile['kommen'] . ' – ' . $zeile['gehen']
            . ', Pause ' . (int) $zeile['pause'] . ' Min, Arbeitszeit ' . $zeile['arbeitszeit'] . ' Std';
    }
    $stempelTagZeile = $zeile['tag'] . ($zeile['soll'] !== '' ? ' · ' . $zeile['soll'] . ' Uhr' : '');
    $stempelNachmelden = (bool) ($zeile['kann_nachmelden'] ?? false);
    $stempelGemeldet = $stempelNachmelden ? ($zeile['nachgemeldet'] ?? null) : null;
    // Ende an einem anderen Tag als dem Einsatztag (Nachtschicht): der Tag steht dabei.
    $stempelGemeldetText = $stempelGemeldet === null ? null
        : ((($zeile['nachgemeldet_tag'] ?? null) !== null && $zeile['nachgemeldet_tag'] !== $zeile['tag']) ? $zeile['nachgemeldet_tag'] . ', ' : '') . $stempelGemeldet;
    $stempelFeld = 'box-sizing:border-box; padding:11px 12px; border:1px solid #d1d5db; border-radius:8px; font-size:16px; background:#fff; color:#111827; color-scheme:light';
@endphp
<div class="stempel" wire:key="einsatz-stempel-{{ $stempelId }}">
    @if ($mitTag)
        <div class="st-tag">{{ $stempelTagZeile }}</div>
    @endif
    @if ($zeile['zustand'] === 'eingecheckt')
        <div class="st-stand">Eingecheckt um {{ $zeile['kommen_echt'] ?? $zeile['kommen'] }}</div>
        @if (($zeile['kommen_ab'] ?? null) !== null)
            <div class="st-klein">Deine Zeit zählt ab {{ $zeile['kommen_ab'] }} Uhr (Schichtbeginn).</div>
        @endif
    @elseif ($stempelZusammen !== '')
        <div class="st-stand">{{ $stempelZusammen }}</div>
        <div class="st-klein">Stimmt etwas nicht? Sag deiner Teamleitung oder der Disposition Bescheid.</div>
    @endif
    @if ($zeile['ende_vorbei'] ?? false)
        <div class="st-warn">Du bist noch eingecheckt. Bitte check aus, wenn du fertig bist.</div>
    @endif
    @if ($zeile['nur_teamleiter'] ?? false)
        <div class="st-klein">Deine Zeiten erfasst bei diesem Einsatz die Teamleitung.</div>
    @endif
    @if ($zeile['kann_kommen'])
        <button type="button" class="btn-confirm" wire:click="$parent.stempelKommen({{ $stempelId }})" x-data="{ gesperrt: false }" :disabled="gesperrt" @click="setTimeout(() => { gesperrt = true }, 0); setTimeout(() => { gesperrt = false }, 4000)">Einchecken</button>
    @endif
    @if ($zeile['kann_gehen'])
        <button type="button" class="btn-confirm" x-data="{ gesperrt: false }" :disabled="gesperrt" @click="if (confirm('Jetzt auschecken? Danach kannst du dich für diesen Einsatz nicht wieder einchecken.')) { gesperrt = true; setTimeout(() => { gesperrt = false }, 4000); $wire.$parent.stempelGehen({{ $stempelId }}) }">Auschecken</button>
    @elseif ($stempelNachmelden)
        <div wire:key="einsatz-nachmelden-{{ $stempelId }}-{{ $stempelGemeldet ?? 'neu' }}"
             x-data="{ aendern: false, tag: '{{ e($zeile['nachmelden_tag'] ?? '') }}', zeit: '', gesperrt: false }">
            @if ($stempelGemeldet !== null)
                <div class="st-klein" x-show="!aendern">Ende gemeldet: {{ $stempelGemeldetText }} – wird geprüft.
                    <button type="button" @click="aendern = true" style="background:none; border:none; padding:0; margin-left:6px; color:var(--brand); font:inherit; font-weight:600; text-decoration:underline; cursor:pointer">Ändern</button>
                </div>
            @endif
            <div @if ($stempelGemeldet !== null) x-show="aendern" style="display:none" @endif>
                <div class="st-klein">Auschecken geht hier nicht mehr.</div>
                <div class="st-stand">Wann hast du aufgehört?</div>
                <div style="display:flex; gap:8px; margin-bottom:8px">
                    <input type="date" x-model="tag" aria-label="Tag" style="flex:1 1 0; min-width:0; {{ $stempelFeld }}">
                    <input type="time" x-model="zeit" aria-label="Uhrzeit" style="flex:1 1 0; min-width:0; {{ $stempelFeld }}">
                </div>
                <button type="button" class="btn-confirm" :disabled="gesperrt || !zeit || !tag" @click="gesperrt = true; setTimeout(() => { gesperrt = false }, 4000); aendern = false; $wire.$parent.stempelNachmelden({{ $stempelId }}, tag, zeit)">Ende melden</button>
                <div class="st-klein" style="margin-top:8px; margin-bottom:0">Deine Angabe prüft die Projektleitung, bevor die Zeit zählt.</div>
            </div>
        </div>
    @elseif ($zeile['fenster_vorbei'])
        <div class="st-klein">Zeitfenster vorbei – bitte melde dich bei der Disposition.</div>
    @endif
    @if (!empty($meldung))
        <div class="st-meldung">{{ $meldung }}</div>
    @endif
</div>
