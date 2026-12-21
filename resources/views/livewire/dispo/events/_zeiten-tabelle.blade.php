{{-- Zeiten-Ansicht der Veranstaltung (Markus 19.12.2026: „eine extra Spalte einbauen, Pause mit anzeigen, dass wir
     auf Startzeit, auf Pause, auf Endzeit filtern können … ist ungleich gefiltert auf einen Wert“).
     Start, Ende, Pause und Stunden je Einbuchung als eigene Spalten; ein Klick auf die Zeile oeffnet das
     vorhandene Fenster „Zeit“ — geaendert wird nur dort (Grund, Verlauf, Namens-Pflicht am Eventzugang).
     Vertragsfrei: keine $this-Aufrufe. Erwartet
       $rows (Einbuchungen, schon gefiltert und sortiert), $zeilen (ID => DispoZeitenListe::zeile),
       $optionen (start/ende/pause => Auswahlwerte), $filter (Show::zeitenFilter), $abweichend (Zahl am Schnellfilter),
       $ueberZehn (Zahl am Schnellfilter „Über 10 Stunden“), $summe (Stunden der angezeigten Zeilen, „24:45“),
       $ueberhang (ID => RecZeitUeberhang), $nachmeldung (ID => H:i), $rowSort, $rowSortDir, $leer (Text ohne Zeilen),
       $spalten (Filter der grossen Tabelle: days/taetigkeiten/stempel = Auswahlwerte, rowDays/rowTaetigkeiten/rowStempel = Auswahl).
     „nichtProp“ wird JEDEM Filter ausdruecklich mitgegeben (null = ohne Umschalter): Blade reicht eingebundenen Teilen
     alle Variablen des Aufrufers weiter. --}}
@php
    $ztPfeil = fn ($c) => $rowSort === $c ? ($rowSortDir === 'desc' ? ' ▼' : ' ▲') : '';
    $ztZustand = ['offen' => 'fehlt noch', 'eingecheckt' => 'ist da', 'vergessen' => 'nicht ausgecheckt', 'ausgecheckt' => 'ausgecheckt', 'erledigt' => 'erledigt'];
    $ztFarbe = ['offen' => 'text-gray-400', 'eingecheckt' => 'text-green-700', 'vergessen' => 'font-medium text-red-700', 'ausgecheckt' => 'text-gray-800', 'erledigt' => 'text-gray-800'];
    $ztAbweichTitel = ['start' => 'Start weicht vom geplanten Beginn ab', 'ende' => 'Ende weicht vom geplanten Ende ab', 'pause' => 'Pause von Hand geändert'];
@endphp
<div class="flex flex-wrap items-center gap-2 border-b border-gray-100 px-4 py-2 text-xs text-gray-500">
    <span>{{ count($rows) }} {{ count($rows) === 1 ? 'Zeile' : 'Zeilen' }}</span>
    <button type="button" wire:click="$set('ztAbweichung', {{ $filter['abweichung'] ? 'false' : 'true' }})"
            class="rounded-full border px-2.5 py-1 {{ $filter['abweichung'] ? 'border-amber-500 bg-amber-50 font-medium text-amber-800' : 'border-gray-200 text-gray-600 hover:bg-gray-50' }}"
            title="Zeigt nur, wo Start oder Ende nicht zur geplanten Schicht passen oder die Pause von Hand geändert wurde">Weicht vom Plan ab
        <span class="tabular-nums opacity-60">{{ $abweichend }}</span></button>
    {{-- Markus 21.12.2026: „was passiert, wenn der Mitarbeiter über 10h gearbeitet hat“ — sichtbar und filterbar. --}}
    <button type="button" wire:click="$set('ztUeberZehn', {{ $filter['ueber_zehn'] ? 'false' : 'true' }})"
            class="rounded-full border px-2.5 py-1 {{ $filter['ueber_zehn'] ? 'border-red-500 bg-red-50 font-medium text-red-700' : 'border-gray-200 text-gray-600 hover:bg-gray-50' }}"
            title="Zeigt nur, wer mehr als 10 Stunden gearbeitet hat (Arbeitszeit ohne Pause)">Über 10 Stunden
        <span class="tabular-nums opacity-60">{{ $ueberZehn }}</span></button>
    <span class="hidden sm:inline">Zum Ändern eine Zeile anklicken.</span>
</div>
{{-- Mindesthoehe wie bei der grossen Tabelle: die Filter-Menues im Kopf wuerden bei wenigen Zeilen sonst abgeschnitten. --}}
<div class="overflow-x-auto" style="min-height: 22rem">
    <table class="w-full text-sm">
        <thead class="text-left text-gray-500">
            <tr>
                <th class="px-4 py-2 font-medium"><button type="button" wire:click="sortRows('mitarbeiter')" class="hover:text-gray-800" title="Sortieren">Mitarbeiter{{ $ztPfeil('mitarbeiter') }}</button></th>
                <th class="px-4 py-2 font-medium"><button type="button" wire:click="sortRows('taetigkeit')" class="hover:text-gray-800" title="Sortieren">Tätigkeit{{ $ztPfeil('taetigkeit') }}</button>@include('recruiting::livewire.dispo.events._column-filter', ['label' => 'Tätigkeit', 'prop' => 'rowTaetigkeiten', 'options' => $spalten['taetigkeiten'], 'selected' => $spalten['rowTaetigkeiten'], 'nichtProp' => null, 'nicht' => false, 'align' => 'left'])</th>
                <th class="px-4 py-2 font-medium whitespace-nowrap"><button type="button" wire:click="sortRows('datum')" class="hover:text-gray-800" title="Sortieren">Datum{{ $ztPfeil('datum') }}</button>@include('recruiting::livewire.dispo.events._column-filter', ['label' => 'Datum', 'prop' => 'rowDays', 'options' => $spalten['days'], 'selected' => $spalten['rowDays'], 'nichtProp' => null, 'nicht' => false, 'align' => 'left'])</th>
                <th class="px-4 py-2 font-medium whitespace-nowrap"><button type="button" wire:click="sortRows('zeit')" class="hover:text-gray-800" title="Sortieren">Geplant{{ $ztPfeil('zeit') }}</button></th>
                <th class="px-4 py-2 font-medium whitespace-nowrap"><button type="button" wire:click="sortRows('start')" class="hover:text-gray-800" title="Sortieren">Start{{ $ztPfeil('start') }}</button>@include('recruiting::livewire.dispo.events._column-filter', ['label' => 'Start', 'prop' => 'ztStart', 'options' => $optionen['start'], 'selected' => $filter['start'], 'nichtProp' => 'ztStartNicht', 'nicht' => $filter['start_nicht'], 'align' => 'left'])</th>
                <th class="px-4 py-2 font-medium whitespace-nowrap"><button type="button" wire:click="sortRows('ende')" class="hover:text-gray-800" title="Sortieren">Ende{{ $ztPfeil('ende') }}</button>@include('recruiting::livewire.dispo.events._column-filter', ['label' => 'Ende', 'prop' => 'ztEnde', 'options' => $optionen['ende'], 'selected' => $filter['ende'], 'nichtProp' => 'ztEndeNicht', 'nicht' => $filter['ende_nicht'], 'align' => 'left'])</th>
                <th class="px-4 py-2 font-medium whitespace-nowrap"><span>Pause</span>@include('recruiting::livewire.dispo.events._column-filter', ['label' => 'Pause', 'prop' => 'ztPause', 'options' => $optionen['pause'], 'selected' => $filter['pause'], 'nichtProp' => 'ztPauseNicht', 'nicht' => $filter['pause_nicht'], 'align' => 'right'])</th>
                <th class="px-4 py-2 font-medium whitespace-nowrap" title="Anwesenheit abzüglich Pause">Stunden</th>
                <th class="px-4 py-2 font-medium whitespace-nowrap"><span>Zustand</span>@include('recruiting::livewire.dispo.events._column-filter', ['label' => 'Zustand', 'prop' => 'rowStempel', 'options' => $spalten['stempel'], 'selected' => $spalten['rowStempel'], 'nichtProp' => null, 'nicht' => false, 'align' => 'right'])</th>
            </tr>
        </thead>
        <tbody class="divide-y divide-gray-100">
            @forelse ($rows as $assignment)
                @php
                    $z = $zeilen[(int) $assignment->id] ?? null;
                @endphp
                @continue($z === null)
                @php
                    $ab = $z['abweichung'];
                    $ztUe = $ueberhang[(int) $assignment->id] ?? null;
                    $ztNach = $nachmeldung[(int) $assignment->id] ?? null;
                @endphp
                <tr wire:key="zt-{{ $assignment->id }}" wire:click="openZeit({{ $assignment->id }})" class="cursor-pointer hover:bg-gray-50" title="Zeit ansehen und korrigieren">
                    <td class="px-4 py-2">{{ $assignment->employee ? \Platform\Recruiting\Support\NachnameZuerst::von($assignment->employee->first_name, $assignment->employee->last_name) : '—' }}</td>
                    <td class="px-4 py-2">{{ $assignment->taetigkeit ?? '—' }}</td>
                    <td class="px-4 py-2 whitespace-nowrap">{{ $assignment->datum->format('d.m.Y') }}</td>
                    <td class="px-4 py-2 whitespace-nowrap tabular-nums text-gray-500">{{ $z['soll'] !== '' ? $z['soll'] : '—' }}</td>
                    <td class="px-4 py-2 whitespace-nowrap tabular-nums">
                        @if ($z['start'] === '')
                            <span class="text-gray-300">—</span>
                        @elseif (in_array('start', $ab, true))
                            <span data-abweichung="start" class="rounded bg-amber-100 px-1 font-medium text-amber-800" title="{{ $ztAbweichTitel['start'] }}">{{ $z['start'] }}</span>
                        @else
                            {{ $z['start'] }}
                        @endif
                    </td>
                    <td class="px-4 py-2 whitespace-nowrap tabular-nums">
                        @if ($z['ende'] === '')
                            <span class="text-gray-300">—</span>
                        @elseif (in_array('ende', $ab, true))
                            <span data-abweichung="ende" class="rounded bg-amber-100 px-1 font-medium text-amber-800" title="{{ $ztAbweichTitel['ende'] }}">{{ $z['ende'] }}</span>
                        @else
                            {{ $z['ende'] }}
                        @endif
                    </td>
                    <td class="px-4 py-2 whitespace-nowrap tabular-nums">
                        @if ($z['pause'] === null)
                            <span class="text-gray-300">—</span>
                        @elseif (in_array('pause', $ab, true))
                            <span data-abweichung="pause" class="rounded bg-amber-100 px-1 font-medium text-amber-800" title="{{ $ztAbweichTitel['pause'] }}">{{ $z['pause'] }} Min</span>
                        @else
                            {{ $z['pause'] }} Min
                        @endif
                    </td>
                    <td class="px-4 py-2 whitespace-nowrap tabular-nums font-medium">@if ($z['ueber_zehn'])<span data-ueber-zehn class="rounded bg-red-100 px-1 text-red-700" title="Mehr als 10 Stunden Arbeitszeit">{{ $z['stunden'] }}</span>@else{{ $z['stunden'] ?? '—' }}@endif</td>
                    <td class="px-4 py-2 whitespace-nowrap text-xs {{ $ztFarbe[$z['zustand']] ?? 'text-gray-400' }}">
                        @if ($z['gesperrt'])<span title="Erledigt und gesperrt">🔒</span> @endif{{ $ztZustand[$z['zustand']] ?? $z['zustand'] }}
                        @if ($ztUe !== null && $ztUe->entscheidung === null)
                            <span class="ml-0.5 rounded bg-amber-100 px-1 text-[11px] font-medium text-amber-800" title="Über dem Bedarf eingecheckt – bitte festhalten, ob der Kunde zahlt">über Bedarf: offen</span>
                        @endif
                        @if ($ztNach !== null)
                            <span class="ml-0.5 rounded bg-amber-100 px-1 text-[11px] font-medium text-amber-800" title="Der Mitarbeiter hat sein Ende nachgemeldet – bitte übernehmen oder selbst ein Gehen eintragen">Ende gemeldet {{ $ztNach }}</span>
                        @endif
                    </td>
                </tr>
            @empty
                <tr><td colspan="9" class="px-4 py-8 text-center text-gray-500">{{ $leer }}</td></tr>
            @endforelse
        </tbody>
        @if (count($rows) > 0)
            <tfoot class="border-t border-gray-200 text-gray-700">
                <tr>
                    <td colspan="7" class="px-4 py-2 text-right text-xs text-gray-500">Summe der angezeigten Zeilen</td>
                    <td class="px-4 py-2 whitespace-nowrap tabular-nums font-semibold">{{ $summe }}</td>
                    <td></td>
                </tr>
            </tfoot>
        @endif
    </table>
</div>
