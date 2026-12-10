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
--}}
@php
    $stempelId = (int) $zeile['assignment_id'];
    $stempelZusammen = '';
    if ($zeile['zustand'] === 'ausgecheckt') {
        $stempelZusammen = $zeile['kommen'] . ' – ' . $zeile['gehen']
            . ', Pause ' . (int) $zeile['pause'] . ' Min, Arbeitszeit ' . $zeile['arbeitszeit'] . ' Std';
    }
    $stempelTagZeile = $zeile['tag'] . ($zeile['soll'] !== '' ? ' · ' . $zeile['soll'] . ' Uhr' : '');
@endphp
<div class="stempel" wire:key="einsatz-stempel-{{ $stempelId }}">
    @if ($mitTag)
        <div class="st-tag">{{ $stempelTagZeile }}</div>
    @endif
    @if ($zeile['zustand'] === 'eingecheckt')
        <div class="st-stand">Eingecheckt um {{ $zeile['kommen_echt'] ?? $zeile['kommen'] }}</div>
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
    @elseif ($zeile['fenster_vorbei'])
        <div class="st-klein">Zeitfenster vorbei – bitte melde dich bei der Disposition.</div>
    @endif
    @if (!empty($meldung))
        <div class="st-meldung">{{ $meldung }}</div>
    @endif
</div>
