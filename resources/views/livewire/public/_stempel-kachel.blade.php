{{--
    Stempel-Kachel im Portal (Spec 2026-11-16 §3). Bekommt ALLES als Variable
    (stempelZeilen, stempelMeldung, duzen) — kein $this-> hier, damit der Vertrag
    mit PortalShell nur die Aktionen stempelKommen/stempelGehen betrifft.
    Uhrzeiten kommen fertig als Ortszeit aus PortalStempeln.
    Die Meldung steht auch ohne Zeilen da (Fenster zwischen Seite und Klick abgelaufen).
    Zeilen mit nur_teamleiter haben keine Knoepfe; ende_vorbei zeigt die Erinnerung ans Auschecken.
--}}
@if (!empty($stempelZeilen) || !empty($stempelMeldung))
    @php
        $alleHeute = !empty($stempelZeilen) && count(array_filter($stempelZeilen, static fn ($z) => !$z['heute'])) === 0;
        $stempelTitel = ($duzen ? 'Dein Einsatz' : 'Ihr Einsatz') . ($alleHeute ? ' heute' : '');
        $stempelHinweis = $duzen
            ? 'Stimmt etwas nicht? Sag deiner Teamleitung oder der Disposition Bescheid.'
            : 'Stimmt etwas nicht? Sagen Sie Ihrer Teamleitung oder der Disposition Bescheid.';
        $stempelVorbei = $duzen
            ? 'Zeitfenster vorbei – bitte melde dich bei der Disposition.'
            : 'Zeitfenster vorbei – bitte melden Sie sich bei der Disposition.';
        // Erinnerung (Markus 17.11.2026): eingecheckt, die geplante Schicht ist vorbei.
        $stempelErinnerung = $duzen
            ? 'Du bist noch eingecheckt. Bitte check aus, wenn du fertig bist.'
            : 'Sie sind noch eingecheckt. Bitte checken Sie aus, wenn Sie fertig sind.';
        // Haken an der Veranstaltung: nur die Teamleitung erfasst die Zeiten.
        $stempelNurTeamleiter = $duzen
            ? 'Deine Zeiten erfasst bei diesem Einsatz die Teamleitung.'
            : 'Ihre Zeiten erfasst bei diesem Einsatz die Teamleitung.';
    @endphp
    {{-- data-tour: die Kurze Tour zeigt auf die Kachel, wenn sie gerade da ist (Sebastian 14.12.2026). --}}
    <div data-tour="stempel">
    <div class="sec-label">{{ $stempelTitel }}</div>
    @foreach ($stempelZeilen as $zeile)
        @php
            $zeileId = (int) $zeile['assignment_id'];
            // Antippen der Kachel: Reiter „Einsätze“ und zur Karte dieses Einsatzes (id="einsatz-<VA>" in
            // employee-assignments). Die Karte lädt nach (lazy) — deshalb bis zu 4 s nach ihr suchen.
            $zeileEvent = (int) ($zeile['event_id'] ?? 0);
            $zeileSprung = "tab = 'jobs'; window.Livewire && window.Livewire.dispatch('stempel-stand-neu'); \$nextTick(() => { let n = 0; const t = setInterval(() => { const el = document.getElementById('einsatz-" . $zeileEvent . "'); if (el || ++n > 40) { clearInterval(t); if (el) { el.scrollIntoView({ behavior: 'smooth', block: 'start' }); } } }, 100); })";
            // Auschecken laesst sich nicht selbst zuruecknehmen: vorher nachfragen (Sebastian 10.12.2026).
            $zeileFrage = $duzen
                ? 'Jetzt auschecken? Danach kannst du dich für diesen Einsatz nicht wieder einchecken.'
                : 'Jetzt auschecken? Danach können Sie sich für diesen Einsatz nicht wieder einchecken.';
            $zeileMehr = $duzen ? 'Alle Infos zu deinem Einsatz' : 'Alle Infos zu Ihrem Einsatz';
            $zeileSoll = $zeile['soll'] !== '' ? ' · ' . $zeile['soll'] : '';
            $zeileZusammen = '';
            if ($zeile['zustand'] === 'ausgecheckt') {
                $zeileZusammen = $zeile['kommen'] . ' – ' . $zeile['gehen']
                    . ', Pause ' . (int) $zeile['pause'] . ' Min, Arbeitszeit ' . $zeile['arbeitszeit'] . ' Std';
            }
        @endphp
        <div class="card kachel" style="margin-top:11px; cursor:pointer" role="link" tabindex="0"
             @click="{{ $zeileSprung }}" @keydown.enter.self="{{ $zeileSprung }}">
            <div class="t">{{ $zeile['name'] }}</div>
            <p class="klein">{{ $zeile['tag'] }}{{ $zeileSoll }}</p>
            @if ($zeile['zustand'] === 'eingecheckt')
                <p>Eingecheckt um {{ $zeile['kommen_echt'] ?? $zeile['kommen'] }}</p>
            @elseif ($zeileZusammen !== '')
                <p>{{ $zeileZusammen }}</p>
                <p class="klein">{{ $stempelHinweis }}</p>
            @endif
            @if ($zeile['ende_vorbei'] ?? false)
                <p style="color:var(--crit);font-weight:600">{{ $stempelErinnerung }}</p>
            @endif
            @if ($zeile['nur_teamleiter'] ?? false)
                <p class="klein">{{ $stempelNurTeamleiter }}</p>
            @endif
            @if ($zeile['kann_kommen'])
                <button type="button" class="btn primary" wire:click="stempelKommen({{ $zeileId }})" @click.stop wire:loading.attr="disabled">Einchecken</button>
            @endif
            @if ($zeile['kann_gehen'])
                <button type="button" class="btn primary" wire:click="stempelGehen({{ $zeileId }})" wire:confirm="{{ $zeileFrage }}" @click.stop wire:loading.attr="disabled">Auschecken</button>
            @elseif ($zeile['fenster_vorbei'])
                <p class="klein">{{ $stempelVorbei }}</p>
            @endif
            <p class="klein" style="margin-top:10px; font-weight:600">{{ $zeileMehr }} ›</p>
        </div>
    @endforeach
    @if (!empty($stempelMeldung))
        @if (empty($stempelZeilen))
            <div class="card kachel" style="margin-top:11px"><p>{{ $stempelMeldung }}</p></div>
        @else
            <div class="s" style="margin-top:8px">{{ $stempelMeldung }}</div>
        @endif
    @endif
    </div>
@endif
