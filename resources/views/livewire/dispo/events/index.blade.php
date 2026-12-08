{{-- Auto-Aktualisierung (Kunde 22.09.): alle 30 s leise nachladen — neue
     Bestaetigungen und Nachrichten erscheinen ohne Neuladen. `visible` haelt
     das Pollen an, sobald der Tab im Hintergrund liegt. --}}
<div class="min-w-0 p-4 lg:p-6 space-y-6" wire:poll.visible.30s>
    <div class="flex items-center justify-between">
        <h1 class="text-xl font-semibold">Veranstaltungen</h1>
        <label class="flex items-center gap-2 text-sm text-gray-600">
            <input type="checkbox" wire:model.live="showPast" class="rounded border-gray-300">
            Vergangene anzeigen
        </label>
    </div>

    {{-- ZAS-Stand (Spec 2026-11-04): von wann die Einbuchungen sind. Gelb ab 4 Std.,
         rot ab 24 Std. — damit niemand mehr unbemerkt auf altem Stand arbeitet (03.11.). --}}
    @php
        $zasStand = $this->zasStand;
        $zasStandKlasse = match ($zasStand['stufe']) {
            'rot'  => 'border-red-300 bg-red-50 text-red-800',
            'gelb' => 'border-amber-300 bg-amber-50 text-amber-800',
            'leer' => 'border-gray-200 bg-gray-50 text-gray-500',
            default => 'border-green-200 bg-green-50 text-green-800',
        };
    @endphp
    <div class="rounded border px-3 py-1.5 text-sm {{ $zasStandKlasse }}" data-zas-stand="{{ $zasStand['stufe'] }}">
        {{ $zasStand['text'] }}
    </div>

    <div class="flex flex-wrap items-end gap-4 rounded-lg border border-gray-200 bg-white p-4">
        {{-- Tagesweise blaettern (Kunde 26.09.): die Pfeile verschieben BEIDE
             Felder um einen Tag, ein Zeitraum behaelt seine Laenge. --}}
        <button type="button" wire:click="shiftDates(-1)" title="Einen Tag zurück"
                class="rounded border border-gray-300 px-2 py-1 text-sm leading-5 text-gray-600 hover:bg-gray-50">&lsaquo;</button>
        <div class="flex flex-col gap-1">
            <label class="text-xs font-medium text-gray-500">Datum von</label>
            <input type="date" wire:model.live="dateFrom" class="rounded border border-gray-300 px-2 py-1 text-sm">
        </div>
        <div class="flex flex-col gap-1">
            <label class="text-xs font-medium text-gray-500">Datum bis</label>
            <input type="date" wire:model.live="dateTo" class="rounded border border-gray-300 px-2 py-1 text-sm">
        </div>
        <button type="button" wire:click="shiftDates(1)" title="Einen Tag vor"
                class="rounded border border-gray-300 px-2 py-1 text-sm leading-5 text-gray-600 hover:bg-gray-50">&rsaquo;</button>
        <button type="button" wire:click="jumpToToday" title="Zurück auf heute"
                class="px-1 py-1 text-sm text-blue-600 hover:underline">Heute</button>
        {{-- Mehrere Filialen zugleich (Sheran 07.12.2026): sieht aus wie das bisherige Auswahlfeld,
             klappt aber eine Hakenliste auf wie der Spaltenfilter auf der VA-Seite. Leer = alle. --}}
        @php
            $filialAuswahl = \Platform\Recruiting\Livewire\Dispo\Events\Index::filialNummern($filialen);
            $filialText = $filialAuswahl === []
                ? 'Alle'
                : implode(', ', array_map(fn ($nr) => $this->filialeOptions[$nr] ?? ('#' . $nr), $filialAuswahl));
        @endphp
        <div class="flex flex-col gap-1">
            <span class="text-xs font-medium text-gray-500">Filiale</span>
            <div class="relative" x-data="{ open: false }" x-on:keydown.escape.window="open = false" x-on:click.outside="open = false">
                <button type="button" x-on:click="open = !open" aria-haspopup="true" x-bind:aria-expanded="open"
                        class="flex min-w-[6rem] max-w-[16rem] items-center justify-between gap-2 rounded border border-gray-300 bg-white px-2 py-1 text-left text-sm">
                    <span class="truncate">{{ $filialText }}</span>
                    <svg width="10" height="10" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="3" class="shrink-0 text-gray-500"><path d="M6 9l6 6 6-6"/></svg>
                </button>
                <div x-show="open" x-cloak class="absolute left-0 z-30 mt-1 w-56 rounded-lg border border-gray-200 bg-white py-1 shadow-lg">
                    <div class="max-h-64 overflow-y-auto px-1">
                        @foreach ($this->filialeOptions as $filialeNr => $filialeLabel)
                            <label wire:key="filiale-{{ (int) $filialeNr }}" class="flex cursor-pointer items-center gap-2 rounded px-2 py-1.5 text-sm text-gray-700 hover:bg-gray-50">
                                <input type="checkbox" wire:click="filialeUmschalten({{ (int) $filialeNr }})"
                                       @checked(in_array((int) $filialeNr, $filialAuswahl, true)) class="rounded border-gray-300">
                                <span>{{ $filialeLabel }}</span>
                            </label>
                        @endforeach
                    </div>
                    @if ($filialAuswahl !== [])
                        <div class="mt-1 border-t border-gray-100 px-2 pt-1">
                            <button type="button" wire:click="alleFilialen"
                                    class="w-full rounded px-1 py-1 text-left text-xs font-medium text-blue-600 hover:bg-blue-50">Alle anzeigen</button>
                        </div>
                    @endif
                </div>
            </div>
        </div>
    </div>

    {{-- Mobil: eine Karte pro VA, ganze Flaeche tippbar — Weg zum Chat in zwei Tippern.
         Desktop (lg:) rendert unveraendert die Tabelle darunter. --}}
    <div class="space-y-3 lg:hidden">
        @forelse ($events as $event)
            @php
                $open = $event->assignments_count - $event->confirmed_count;
                $unread = $unreadByEvent[$event->id] ?? 0;
                $range = $event->starts_on?->format('d.m.Y') ?? '—';
                if ($event->ends_on && $event->starts_on && !$event->ends_on->isSameDay($event->starts_on)) {
                    $range .= ' – ' . $event->ends_on->format('d.m.Y');
                }
                $subParts = array_filter([$event->filiale_label, $event->einsatzfirma]);
                $versandAm = $event->reminder_last_sent_at ? \Illuminate\Support\Carbon::parse($event->reminder_last_sent_at)->format('d.m.Y H:i') : null;
            @endphp
            <a href="{{ route('recruiting.dispo.events.show', ['eventId' => $event->id]) }}"
               class="block rounded-xl border border-gray-200 bg-white p-4 shadow-sm active:bg-gray-50">
                <div class="flex items-start justify-between gap-3">
                    <div class="min-w-0">
                        <div class="text-xs font-semibold uppercase tracking-wide text-gray-400 tabular-nums">{{ $range }}</div>
                        <div class="mt-0.5 flex items-center gap-1.5 text-[15px] font-semibold text-gray-900">
                            <span class="truncate">{{ $event->name ?? $event->einsatz_ref }}</span>
                            @if ($event->has_failed_send || $event->alarm_failed)
                                <span class="shrink-0 text-red-600" title="Mindestens eine Zustellung fehlgeschlagen">⚠</span>
                            @endif
                        </div>
                        @if ($subParts !== [])
                            <div class="mt-0.5 truncate text-xs text-gray-500">{{ implode(' · ', $subParts) }}</div>
                        @endif
                    </div>
                    @if ($unread > 0)
                        <span class="inline-flex shrink-0 items-center gap-1 rounded-full bg-blue-600 px-2 py-0.5 text-xs font-semibold text-white">💬 {{ $unread }}</span>
                    @endif
                    @if (($declineByEvent[$event->id] ?? 0) > 0)
                        <span class="inline-flex shrink-0 items-center gap-1 rounded-full bg-amber-500 px-2 py-0.5 text-xs font-semibold text-white" title="Mögliche Absagen, die noch geprüft werden müssen">⚠ {{ $declineByEvent[$event->id] }}</span>
                    @endif
                </div>
                <div class="mt-2 flex flex-wrap items-center gap-1.5 text-xs text-gray-600">
                    <span class="tabular-nums">{{ $event->assignments_count }} gesamt · {{ $event->confirmed_count }} bestätigt</span>
                    @if ($open > 0)
                        <span class="rounded bg-orange-50 px-1.5 py-0.5 font-semibold text-orange-600">{{ $open }} offen</span>
                    @endif
                    @include('recruiting::livewire.dispo.events._handlungsbedarf', ['event' => $event])
                </div>
                @if ($versandAm !== null)
                    <div class="mt-1 text-xs text-gray-500 tabular-nums">Bestätigung versendet: {{ $versandAm }} · {{ $event->reminder_sent_count }} von {{ $event->assignments_count }}</div>
                @endif
            </a>
        @empty
            @php
                $filterActive = $dateFrom !== '' || $dateTo !== '' || $filialen !== [];
            @endphp
            <div class="rounded-xl border border-gray-200 bg-white p-6 text-center text-sm text-gray-500">
                @if ($filterActive)
                    Keine Veranstaltungen im gewählten Zeitraum bzw. für diese Filiale — Filter leeren zeigt alle kommenden.
                @else
                    Noch keine Veranstaltungen verarbeitet. Sie entstehen automatisch aus den ZAS-Lieferungen.
                @endif
            </div>
        @endforelse
    </div>

    {{-- Seitlich scrollbar (17.11.2026): die Umschaltung Karte/Tabelle haengt an der
         FENSTER-Breite; mit ausgeklappter Seitenleiste ist der Inhalt schmaler als
         die Tabelle. Dann scrollt nur die Tabelle — Ueberschrift, ZAS-Stand und
         Filter bleiben im Bild. --}}
    <div class="hidden overflow-x-auto rounded-lg border border-gray-200 bg-white lg:block">
        <table class="w-full text-sm">
            <thead class="text-left text-gray-500">
                <tr>
                    <th class="px-4 py-2 font-medium">Zeitraum</th>
                    <th class="px-4 py-2 font-medium">Veranstaltung</th>
                    <th class="px-4 py-2 font-medium">Filiale</th>
                    <th class="px-4 py-2 font-medium">Kunde</th>
                    <th class="px-4 py-2 font-medium">Adresse</th>
                    <th class="px-4 py-2 font-medium">Disposition</th>
                    <th class="px-4 py-2 font-medium" title="Zeitpunkt des letzten Versands. Wird neu verschickt, zählt der neue Zeitpunkt.">Bestätigung versendet</th>
                    <th class="px-4 py-2 font-medium text-center">Kleidung</th>
                    <th class="px-4 py-2"></th>
                </tr>
            </thead>
            <tbody class="divide-y divide-gray-100">
                @forelse ($events as $event)
                    @php
                        $open = $event->assignments_count - $event->confirmed_count;
                        $versandAm = $event->reminder_last_sent_at ? \Illuminate\Support\Carbon::parse($event->reminder_last_sent_at)->format('d.m.Y H:i') : null;
                    @endphp
                    <tr>
                        <td class="px-4 py-2 whitespace-nowrap">
                            {{ $event->starts_on?->format('d.m.Y') ?? '—' }}
                            @if ($event->ends_on && $event->starts_on && !$event->ends_on->isSameDay($event->starts_on))
                                – {{ $event->ends_on->format('d.m.Y') }}
                            @endif
                        </td>
                        <td class="px-4 py-2">
                            {{ $event->name ?? $event->einsatz_ref }}
                            @if ($event->has_failed_send || $event->alarm_failed)
                                <span class="ml-1 text-red-600" title="Mindestens eine Zustellung fehlgeschlagen">⚠</span>
                            @endif
                            @if (($unreadByEvent[$event->id] ?? 0) > 0)
                                <a href="{{ route('recruiting.dispo.events.show', ['eventId' => $event->id]) }}" class="ml-1 inline-flex items-center gap-1 rounded-full bg-blue-600 px-2 py-0.5 text-xs font-semibold text-white" title="Ungelesene Nachrichten von disponierten Mitarbeitern">💬 {{ $unreadByEvent[$event->id] }}</a>
                            @endif
                            @if (($declineByEvent[$event->id] ?? 0) > 0)
                                <a href="{{ route('recruiting.dispo.events.show', ['eventId' => $event->id, 'filter' => 'suspected']) }}" class="ml-1 inline-flex items-center gap-1 rounded-full bg-amber-500 px-2 py-0.5 text-xs font-semibold text-white" title="Mögliche Absagen, die noch geprüft werden müssen">⚠ {{ $declineByEvent[$event->id] }}</a>
                            @endif
                        </td>
                        <td class="px-4 py-2">{{ $event->filiale_label ?? '—' }}</td>
                        <td class="px-4 py-2">{{ $event->einsatzfirma ?? '—' }}</td>
                        <td class="px-4 py-2 max-w-[16rem]">
                            @if ($event->venue_text)
                                <span class="block truncate" title="{{ $event->venue_text }}">{{ \Illuminate\Support\Str::limit(str_replace(["\r", "\n"], ' ', $event->venue_text), 40) }}</span>
                            @else
                                <span class="text-gray-400">—</span>
                            @endif
                        </td>
                        <td class="px-4 py-2 whitespace-nowrap">
                            {{ $event->assignments_count }} gesamt · {{ $event->confirmed_count }} bestätigt
                            @if ($open > 0)
                                <span class="ml-1 rounded bg-orange-50 px-1.5 py-0.5 text-xs text-orange-600">{{ $open }} offen</span>
                            @endif
                            @include('recruiting::livewire.dispo.events._handlungsbedarf', ['event' => $event])
                        </td>
                        <td class="px-4 py-2 whitespace-nowrap tabular-nums">
                            @if ($versandAm !== null)
                                {{ $versandAm }}
                                <span class="block text-xs text-gray-500">{{ $event->reminder_sent_count }} von {{ $event->assignments_count }}</span>
                            @else
                                <span class="text-gray-400">—</span>
                            @endif
                        </td>
                        <td class="px-4 py-2 text-center">
                            @if ($event->dresscode)
                                <span class="text-green-600">✓</span>
                            @else
                                <span class="text-gray-400">—</span>
                            @endif
                        </td>
                        <td class="px-4 py-2 text-right">
                            <a href="{{ route('recruiting.dispo.events.show', ['eventId' => $event->id]) }}" class="text-blue-600 hover:underline">Ansehen</a>
                        </td>
                    </tr>
                @empty
                    <tr>
                        <td colspan="9" class="px-4 py-8 text-center text-gray-500">
                            @php
                                $filterActive = $dateFrom !== '' || $dateTo !== '' || $filialen !== [];
                                $emptyText = $filterActive
                                    ? 'Keine Veranstaltungen im gewählten Zeitraum bzw. für diese Filiale — Filter leeren zeigt alle kommenden.'
                                    : 'Noch keine Veranstaltungen verarbeitet. Sie entstehen automatisch aus den ZAS-Lieferungen.';
                            @endphp
                            {{ $emptyText }}
                        </td>
                    </tr>
                @endforelse
            </tbody>
        </table>
    </div>
</div>
