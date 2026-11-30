{{--
    Vorschüsse (Clara/Markus 20.11.2026): Anforderungen aus dem Portal freigeben, kürzen oder ablehnen,
    selbst einen Vorschuss anlegen, SEPA-Dateien herunterladen und als bezahlt abhaken.
--}}
@php
    $zeilen = in_array($tab, ['offen', 'freigegeben', 'verlauf'], true) ? $this->zeilen : [];
    $statusText = ['angefordert' => 'angefordert', 'freigegeben' => 'freigegeben', 'abgelehnt' => 'abgelehnt', 'bezahlt' => 'bezahlt'];
@endphp
<div class="space-y-6 p-6">
    <x-ui-panel title="Vorschüsse" subtitle="Anforderungen aus dem Portal und vom Büro angelegte Vorschüsse">
        @if (!$this->aktiv)
            <p class="mb-3 rounded bg-amber-50 px-3 py-2 text-sm text-amber-800">Der Vorschuss ist ausgeschaltet (<a href="{{ route('recruiting.einstellungen.index', ['tab' => 'mitarbeiter']) }}" class="underline">Einstellungen → Mitarbeiter</a>). Mitarbeiter können nichts anfordern, es entstehen keine SEPA-Dateien.</p>
        @endif

        <div class="mb-4 flex flex-wrap gap-2">
            @foreach (\Platform\Recruiting\Livewire\Vorschuss\Index::TABS as $tKey => $tName)
                <button type="button" wire:click="tabWechseln('{{ $tKey }}')"
                        class="rounded px-3 py-1.5 text-sm {{ $tab === $tKey ? 'bg-blue-600 text-white' : 'border border-gray-300 text-gray-700 hover:bg-gray-50' }}">
                    {{ $tName }}
                    @if ($tKey === 'offen' && $this->offenAnzahl > 0)
                        <span class="ml-1 rounded-full bg-red-100 px-1.5 text-xs text-red-700">{{ $this->offenAnzahl }}</span>
                    @endif
                </button>
            @endforeach
        </div>

        @if ($meldung !== null)
            <p class="mb-3 rounded bg-gray-50 px-3 py-2 text-sm text-gray-700">{{ $meldung }}</p>
        @endif

        @if ($tab === 'dateien')
            @if ($this->laeufe === [])
                <p class="text-sm text-gray-500">Noch keine SEPA-Dateien. Sie entstehen täglich um 17 Uhr aus den freigegebenen Vorschüssen.</p>
            @else
                <table class="w-full text-sm">
                    <thead><tr class="text-left text-gray-500"><th class="py-1">Erstellt</th><th>Firma</th><th>Anzahl</th><th>Summe</th><th>Bezahlt</th><th></th></tr></thead>
                    <tbody class="divide-y divide-gray-100">
                        @foreach ($this->laeufe as $l)
                            <tr wire:key="lauf-{{ $l['id'] }}">
                                <td class="py-2">{{ $l['wann'] }}</td>
                                <td>{{ $l['firma'] }}</td>
                                <td>{{ $l['anzahl'] }}</td>
                                <td>{{ $l['summe'] }} €</td>
                                <td>
                                    @if ($l['verworfen'] !== null)
                                        <span class="text-gray-400">verworfen {{ $l['verworfen'] }}</span>
                                    @else
                                        {{ $l['bezahlt'] ?? '–' }}
                                    @endif
                                </td>
                                <td class="space-x-2 text-right whitespace-nowrap">
                                    @if ($l['verworfen'] === null)
                                        <button type="button" wire:click="herunterladen({{ $l['id'] }})" class="rounded border border-gray-300 px-2 py-1 text-xs hover:bg-gray-50">Herunterladen</button>
                                    @endif
                                    @if ($l['bezahlt'] === null && $l['verworfen'] === null)
                                        <button type="button" wire:click="bezahlt({{ $l['id'] }})" wire:confirm="Datei bei der Bank hochgeladen? Alle Vorschüsse darin gelten dann als bezahlt."
                                                class="rounded border border-gray-300 px-2 py-1 text-xs hover:bg-gray-50">Als bezahlt abhaken</button>
                                        <button type="button" wire:click="verwerfen({{ $l['id'] }})" wire:confirm="Datei verwerfen? Die Vorschüsse darin kommen in die nächste Datei. Nur, wenn diese Datei NICHT bei der Bank hochgeladen wurde."
                                                class="rounded border border-gray-300 px-2 py-1 text-xs text-red-700 hover:bg-gray-50">Verwerfen</button>
                                    @endif
                                </td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            @endif
        @else
            @if ($zeilen === [])
                <p class="text-sm text-gray-500">Keine Einträge.</p>
            @else
                <table class="w-full text-sm">
                    <thead><tr class="text-left text-gray-500"><th class="py-1">Mitarbeiter</th><th>Monat</th><th>Von</th><th>Angefordert</th><th>Betrag</th><th>{{ $tab === 'verlauf' ? 'Status' : '' }}</th></tr></thead>
                    <tbody class="divide-y divide-gray-100">
                        @foreach ($zeilen as $z)
                            <tr wire:key="vs-{{ $z['id'] }}">
                                <td class="py-2">
                                    {{ $z['name'] }} <span class="text-xs text-gray-400">{{ $z['pnr'] }}</span>
                                    @if (($z['iban'] ?? null) !== null)
                                        <div class="text-xs font-medium text-red-700" title="Neue Bankverbindung: vor der Freigabe beim Mitarbeiter nachfragen">⚠ {{ $z['iban'] }}</div>
                                    @endif
                                    @if ($z['notiz'] !== '' && $tab !== 'verlauf')
                                        <div class="text-xs text-gray-500">{{ $z['notiz'] }}</div>
                                    @endif
                                </td>
                                <td>{{ $z['monat'] }}</td>
                                <td>{{ $z['quelle'] }} <span class="text-xs text-gray-400">{{ $z['wann'] }}</span></td>
                                <td>{{ $z['angefordert'] }} €</td>
                                <td>
                                    @if ($tab === 'offen')
                                        <input type="text" inputmode="decimal" wire:model="betrag.{{ $z['id'] }}" placeholder="{{ $z['angefordert'] }}"
                                               class="w-24 rounded border border-gray-300 px-2 py-1 text-sm" title="Leer = angeforderter Betrag; kleiner = gekürzt">
                                    @else
                                        {{ $z['betrag'] !== null ? $z['betrag'] . ' €' : '–' }}
                                    @endif
                                </td>
                                <td class="text-right whitespace-nowrap">
                                    @if ($tab === 'offen')
                                        <button type="button" wire:click="freigeben({{ $z['id'] }})" class="rounded bg-blue-600 px-2 py-1 text-xs text-white hover:bg-blue-700">Freigeben</button>
                                        <input type="text" wire:model="notiz.{{ $z['id'] }}" placeholder="Grund (optional)" maxlength="255" class="ml-2 w-36 rounded border border-gray-300 px-2 py-1 text-xs">
                                        <button type="button" wire:click="ablehnen({{ $z['id'] }})" class="rounded border border-gray-300 px-2 py-1 text-xs hover:bg-gray-50">Ablehnen</button>
                                    @elseif ($tab === 'verlauf')
                                        <span class="text-xs">{{ $statusText[$z['status']] ?? $z['status'] }}</span>
                                        @if ($z['wer'] !== '') <span class="text-xs text-gray-400">· {{ $z['wer'] }}</span> @endif
                                        @if ($z['notiz'] !== '') <div class="text-xs text-gray-500">{{ $z['notiz'] }}</div> @endif
                                    @else
                                        <span class="text-xs text-gray-500">kommt in die nächste SEPA-Datei</span>
                                        <input type="text" wire:model="notiz.{{ $z['id'] }}" placeholder="Grund (Pflicht)" maxlength="255" class="ml-2 w-32 rounded border border-gray-300 px-2 py-1 text-xs">
                                        <button type="button" wire:click="zurueckziehen({{ $z['id'] }})" class="rounded border border-gray-300 px-2 py-1 text-xs hover:bg-gray-50">Zurückziehen</button>
                                    @endif
                                </td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            @endif
        @endif
    </x-ui-panel>

    <x-ui-panel title="Vorschuss vom Büro anlegen" subtitle="Z. B. für Nachbuchungen aus dem Vormonat. Ohne Stunden-Grenze, gleich freigegeben.">
        <div class="flex flex-wrap items-end gap-3 text-sm">
            <label class="block">
                <span class="mb-1 block text-gray-700">Personalnummer</span>
                <input type="text" wire:model="neuPnr" placeholder="RG12345" class="w-32 rounded border border-gray-300 px-2 py-1">
            </label>
            <label class="block">
                <span class="mb-1 block text-gray-700">Betrag €</span>
                <input type="text" inputmode="decimal" wire:model="neuEuro" placeholder="150,00" class="w-28 rounded border border-gray-300 px-2 py-1">
            </label>
            <label class="block flex-1 min-w-[12rem]">
                <span class="mb-1 block text-gray-700">Notiz (Pflicht)</span>
                <input type="text" wire:model="neuNotiz" maxlength="255" placeholder="Nachbuchung Oktober" class="w-full rounded border border-gray-300 px-2 py-1">
            </label>
            <button type="button" wire:click="anlegen" class="rounded bg-blue-600 px-3 py-1.5 text-white hover:bg-blue-700">Anlegen</button>
        </div>
    </x-ui-panel>
</div>
