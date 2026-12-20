{{-- Stempel-Anzeige einer Einbuchung (Tabelle Desktop + Karte mobil nutzen denselben Aufbau).
     Erwartet $assignment, $zelle (DispoZeiten::zelle) und $eventOnly. Vertragsfrei: keine $this-Aufrufe.
     Optional $ueberhang (RecZeitUeberhang): ueber dem Bedarf eingecheckt — gelb, solange nicht entschieden ist,
     ob der Kunde zahlt.
     Optional $nachgemeldet (Uhrzeit H:i): der Mitarbeiter hat sein Ende nachgemeldet, die Freigabe steht aus
     (Markus 16.12.2026) — gelb wie „über Bedarf: offen“; ein Klick oeffnet das Fenster „Zeit“. --}}
@php
    $zelleFarbe = match ($zelle['zustand']) {
        'eingecheckt' => 'text-green-700',
        'ausgecheckt', 'erledigt' => 'text-gray-800',
        default => 'text-gray-400',
    };
@endphp
@if ($assignment->rec_employee_id)
    <button type="button" wire:click="openZeit({{ $assignment->id }})" class="text-left text-xs {{ $zelleFarbe }} hover:underline" title="Zeit ansehen und korrigieren">
        @if ($zelle['gesperrt'])<span title="Erledigt und gesperrt">🔒</span> @endif{{ $zelle['text'] }}@if ($zelle['verspaetung'] > 0) <span class="ml-0.5 rounded bg-amber-100 px-1 text-[11px] font-medium text-amber-800" title="Verspätung gegenüber dem Schichtbeginn">+{{ $zelle['verspaetung'] }}</span>@endif
        @if (($ueberhang ?? null) !== null)
            @if ($ueberhang->entscheidung === null)
                <span class="ml-0.5 rounded bg-amber-100 px-1 text-[11px] font-medium text-amber-800" title="Über dem Bedarf eingecheckt – bitte festhalten, ob der Kunde zahlt">über Bedarf: offen</span>
            @elseif ($ueberhang->entscheidung === \Platform\Recruiting\Models\RecZeitUeberhang::KUNDE_ZAHLT_NICHT)
                <span class="ml-0.5 rounded bg-gray-100 px-1 text-[11px] font-medium text-gray-700" title="Über dem Bedarf eingecheckt – Kunde zahlt nicht, 4 Stunden">über Bedarf: 4 Std.</span>
            @else
                <span class="ml-0.5 rounded bg-gray-100 px-1 text-[11px] font-medium text-gray-700" title="Über dem Bedarf eingecheckt – Kunde zahlt">über Bedarf: Kunde zahlt</span>
            @endif
        @endif
        {{-- Optional $vergessen: eingecheckt, aber 4 Stunden nach Schichtende nicht ausgecheckt (Sebastian 20.12.2026). --}}
        @if (($vergessen ?? false) && $zelle['zustand'] === 'eingecheckt')
            <span class="ml-0.5 rounded bg-red-100 px-1 text-[11px] font-medium text-red-700" title="Die Schicht ist seit über 4 Stunden vorbei – bitte das Ende eintragen">nicht ausgecheckt</span>
        @endif
        @if (($nachgemeldet ?? null) !== null)
            <span class="ml-0.5 rounded bg-amber-100 px-1 text-[11px] font-medium text-amber-800" title="Der Mitarbeiter hat sein Ende nachgemeldet – bitte übernehmen oder selbst ein Gehen eintragen">Ende gemeldet {{ $nachgemeldet }}</span>
        @endif
    </button>
@endif
