{{-- Zusatzfragen je Ausschreibung (17.12.2026). Nur bei Stellen mit Schalter. --}}
@if($this->zusatzfragenErlaubt())
    @php
        $fragenDienst = new \Platform\Recruiting\Services\PostingQuestions();
        $zusatzfragen = $fragenDienst->fuer($this->posting);
        $antwortZahlen = $fragenDienst->antworten($this->posting);
        $vorhandeneLabels = $zusatzfragen->pluck('label')->all();
        $offeneVorlagen = array_filter(
            \Platform\Recruiting\Services\PostingQuestions::vorlagen(),
            fn ($v) => array_diff(array_column($v['fragen'], 'label'), $vorhandeneLabels) !== []
        );
        $frageQuellen = $this->frageQuellen();
        $feldKlasse = 'w-full rounded-lg border border-[var(--ui-border)] bg-white px-3 py-2 text-sm text-[var(--ui-secondary)]';
    @endphp
    <x-ui-panel title="Zusatzfragen" subtitle="Nur wer sich auf diese Ausschreibung bewirbt, bekommt diese Fragen – im Bewerbungsformular, vor der Terminauswahl. Änderungen gelten sofort.">
        @if($zusatzfragen->isEmpty())
            <div class="mb-4 text-sm text-[var(--ui-muted)]">Noch keine Zusatzfragen. Es wird nur das normale Formular abgefragt.</div>
        @endif
        <div class="space-y-2 mb-4">
            @foreach($zusatzfragen as $frage)
                @php
                    $istPflicht = \Platform\Recruiting\Services\PostingQuestions::istPflicht($frage);
                    $typName = \Platform\Recruiting\Services\PostingQuestions::typName($frage);
                    $auswahlText = $typName === 'Auswahl' ? implode(', ', $frage->options['choices'] ?? []) : '';
                    $anzahl = $antwortZahlen[$frage->id] ?? 0;
                    $anzahlText = $anzahl === 1 ? '1 Antwort' : $anzahl . ' Antworten';
                    $loeschText = $anzahl > 0
                        ? 'Frage wirklich löschen? ' . $anzahlText . ' gehen dabei verloren.'
                        : 'Frage wirklich löschen?';
                @endphp
                <div wire:key="zusatzfrage-{{ $frage->id }}" class="flex flex-wrap items-center gap-3 rounded-lg border border-[var(--ui-border)]/40 bg-[var(--ui-muted-5)] p-3">
                    <div class="min-w-[220px] flex-1">
                        @if($this->frageBearbeitenId === $frage->id)
                            <div class="flex gap-2">
                                <input type="text" wire:model="frageBearbeitenLabel" wire:keydown.enter="frageSpeichern" maxlength="250" class="{{ $feldKlasse }}">
                                <button type="button" wire:click="frageSpeichern" class="text-sm font-medium text-blue-700 hover:underline">Speichern</button>
                            </div>
                        @else
                            <div class="text-sm font-medium text-[var(--ui-secondary)]">{{ $frage->label }}</div>
                        @endif
                        <div class="text-xs text-[var(--ui-muted)]">
                            {{ $typName }}{{ $auswahlText !== '' ? ': ' . $auswahlText : '' }}{{ $frage->visibility_config ? ' · nur wenn vorher „Ja“' : '' }}{{ $anzahl > 0 ? ' · ' . $anzahlText : '' }}
                        </div>
                    </div>
                    <label class="flex cursor-pointer items-center gap-2 text-sm text-[var(--ui-secondary)]">
                        <input type="checkbox" wire:click="fragePflichtUmschalten({{ $frage->id }})" @checked($istPflicht) class="rounded border-gray-300">
                        Pflicht
                    </label>
                    <button type="button" wire:click="frageBearbeiten({{ $frage->id }})" class="text-sm text-blue-700 hover:underline">Text ändern</button>
                    <button type="button" wire:click="frageLoeschen({{ $frage->id }})" wire:confirm="{{ $loeschText }}" class="text-sm text-red-600 hover:underline">Löschen</button>
                </div>
            @endforeach
        </div>

        @if($offeneVorlagen !== [] || $frageQuellen !== [])
            <div class="flex flex-wrap items-center gap-2 border-t border-[var(--ui-border)]/40 pt-4">
                @foreach($offeneVorlagen as $key => $vorlage)
                    <button type="button" wire:click="frageVorlage('{{ $key }}')" class="rounded-full border border-[var(--ui-border)] bg-white px-3 py-1.5 text-xs font-medium text-[var(--ui-secondary)] hover:bg-[var(--ui-muted-5)]">+ {{ $vorlage['titel'] }}</button>
                @endforeach
                @if($frageQuellen !== [])
                    <select wire:model.live="frageQuelleId" class="rounded-lg border border-[var(--ui-border)] bg-white px-3 py-1.5 text-sm text-[var(--ui-secondary)]">
                        <option value="">Von früherer Ausschreibung übernehmen …</option>
                        @foreach($frageQuellen as $quelleId => $quelleTitel)
                            <option value="{{ $quelleId }}">{{ $quelleTitel }}</option>
                        @endforeach
                    </select>
                    @if($this->frageQuelleId !== '')
                        <button type="button" wire:click="fragenUebernehmen" class="text-sm font-medium text-blue-700 hover:underline">Übernehmen</button>
                    @endif
                @endif
            </div>
        @endif

        <div class="mt-4 border-t border-[var(--ui-border)]/40 pt-4">
            <div class="mb-2 text-sm font-medium text-[var(--ui-secondary)]">Eigene Frage</div>
            <div class="flex flex-wrap items-start gap-2">
                <div class="min-w-[240px] flex-1">
                    <input type="text" wire:model="frageLabel" maxlength="250" placeholder="Frage, so wie sie der Bewerber liest" class="{{ $feldKlasse }}">
                    @error('frageLabel')
                        <div class="mt-1 text-sm text-red-600">{{ $message }}</div>
                    @enderror
                </div>
                <select wire:model.live="frageTyp" class="rounded-lg border border-[var(--ui-border)] bg-white px-3 py-2 text-sm text-[var(--ui-secondary)]">
                    @foreach(\Platform\Recruiting\Services\PostingQuestions::TYPEN as $typ => $typLabel)
                        <option value="{{ $typ }}">{{ $typLabel }}</option>
                    @endforeach
                </select>
                <label class="flex cursor-pointer items-center gap-2 py-2 text-sm text-[var(--ui-secondary)]">
                    <input type="checkbox" wire:model="fragePflicht" class="rounded border-gray-300">
                    Pflicht
                </label>
                <x-ui-button size="sm" variant="primary" wire:click="frageHinzufuegen">Hinzufügen</x-ui-button>
            </div>
            @if($this->frageTyp === 'select')
                <textarea wire:model="frageAuswahl" rows="4" placeholder="Eine Antwort pro Zeile" class="mt-2 {{ $feldKlasse }}"></textarea>
                @error('frageAuswahl')
                    <div class="mt-1 text-sm text-red-600">{{ $message }}</div>
                @enderror
            @endif
        </div>
    </x-ui-panel>
@endif
