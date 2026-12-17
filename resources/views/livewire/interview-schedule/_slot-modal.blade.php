{{-- Mehrere Einzeltermine auf einmal anlegen (WithSlotAnlage). --}}
@php
    // Zu = nichts rechnen: die Seite rendert bei jeder Suche mit.
    $slotPlan = $this->showSlotModal ? $this->slotPlan() : [];
    $slotAnzahl = count(array_filter($slotPlan, fn ($s) => $s['gewaehlt']));
    $slotKnopf = $slotAnzahl === 1 ? '1 Termin anlegen' : $slotAnzahl . ' Termine anlegen';
    $slotNachTag = collect($slotPlan)->groupBy(fn ($s) => $s['start']->format('Y-m-d'));
    $slotBelegt = count(array_filter($slotPlan, fn ($s) => $s['belegt'])) > 0;
    $slotTyp = collect($this->interviewTypes)->firstWhere('id', (int) $this->interview_type_id);
    $slotFeld = 'w-full rounded-md border border-[var(--ui-border)] bg-[var(--ui-surface)] px-3 py-2 text-sm text-[var(--ui-secondary)]';
@endphp
<x-ui-modal wire:model="showSlotModal">
    <x-slot name="header">Mehrere Termine anlegen</x-slot>
    @if($this->showSlotModal)
        <div class="space-y-4">
            <x-ui-input-text name="title" label="Titel * (sieht der Bewerber)" wire:model="title" placeholder="z. B. Bewerbungsgespräch Messe" />
            <div class="grid grid-cols-2 gap-4">
                <x-ui-input-select name="interview_type_id" label="Gesprächsart" :options="$this->interviewTypes" optionValue="id" optionLabel="name" :nullable="true" nullLabel="— Keine —" wire:model.live="interview_type_id" />
                <x-ui-input-select name="rec_position_id" label="Stelle *" :options="$this->positions" optionValue="id" optionLabel="title" :nullable="true" nullLabel="— Bitte wählen —" wire:model.live="rec_position_id" />
            </div>
            @if(!$slotTyp?->als_zeitslots)
                <div class="rounded-md border border-amber-200 bg-amber-50 px-3 py-2 text-sm text-amber-800">
                    Mit dieser Gesprächsart sieht der Bewerber jeden Termin als eigene Karte. Für die Auswahl nach Tag und Uhrzeit bitte „Einzelgespräch“ nehmen.
                </div>
            @endif
            <x-ui-input-select name="rec_posting_id" label="Ausschreibung" :options="$this->postingOptions" :nullable="true" nullLabel="keine Zuordnung" wire:model="rec_posting_id" hint="Nur für die Statistik. Die Termine sehen alle Bewerber der Stelle." />

            <div>
                <label class="mb-1 block text-sm font-medium text-[var(--ui-secondary)]">Tage *</label>
                <div class="flex flex-wrap items-center gap-2">
                    @foreach($this->slotTage as $index => $tag)
                        <div wire:key="slot-tag-{{ $index }}" class="flex items-center gap-1">
                            <input type="date" wire:model.live="slotTage.{{ $index }}" class="rounded-md border border-[var(--ui-border)] bg-[var(--ui-surface)] px-3 py-2 text-sm text-[var(--ui-secondary)]">
                            @if(count($this->slotTage) > 1)
                                <button type="button" wire:click="slotTagEntfernen({{ $index }})" aria-label="Tag entfernen" class="px-1 text-sm text-red-600">✕</button>
                            @endif
                        </div>
                    @endforeach
                    <button type="button" wire:click="slotTagHinzufuegen" class="text-sm font-medium text-blue-700 hover:underline">+ weiterer Tag</button>
                </div>
            </div>
            <div class="grid grid-cols-2 gap-4 sm:grid-cols-3">
                <label class="text-sm font-medium text-[var(--ui-secondary)]">Von
                    <input type="time" wire:model.live="slotVon" class="{{ $slotFeld }}">
                </label>
                <label class="text-sm font-medium text-[var(--ui-secondary)]">Bis
                    <input type="time" wire:model.live="slotBis" class="{{ $slotFeld }}">
                </label>
                <label class="text-sm font-medium text-[var(--ui-secondary)]">Dauer (Min.)
                    <input type="number" min="5" wire:model.live.debounce.400ms="slotDauer" class="{{ $slotFeld }}">
                </label>
                <label class="text-sm font-medium text-[var(--ui-secondary)]">Pause (Min.)
                    <input type="number" min="0" wire:model.live.debounce.400ms="slotPause" class="{{ $slotFeld }}">
                </label>
                <label class="text-sm font-medium text-[var(--ui-secondary)]">Plätze je Zeit
                    <input type="number" min="1" wire:model="slotPlaetze" class="{{ $slotFeld }}">
                </label>
            </div>

            <div class="rounded-md border border-[var(--ui-border)]/60 bg-[var(--ui-muted-5)] p-3">
                @if($slotPlan === [])
                    <div class="text-sm text-[var(--ui-muted)]">Tag und Zeitfenster eintragen, dann erscheinen hier die Termine.</div>
                @else
                    <div class="mb-2 text-sm text-[var(--ui-muted)]">
                        Antippen zum Ab- oder Anwählen.{{ $slotBelegt ? ' Durchgestrichen: zu dieser Zeit gibt es an dieser Stelle schon einen Termin.' : '' }}
                    </div>
                    @foreach($slotNachTag as $slots)
                        <div class="mb-1 mt-2 text-sm font-medium text-[var(--ui-secondary)]">{{ $slots->first()['start']->locale('de')->translatedFormat('l, d.m.Y') }}</div>
                        <div class="flex flex-wrap gap-2">
                            @foreach($slots as $slot)
                                @php
                                    $slotKlasse = $slot['gewaehlt']
                                        ? 'border-blue-600 bg-blue-600 text-white'
                                        : 'border-[var(--ui-border)] bg-white text-gray-400';
                                    $slotKlasse .= $slot['belegt'] && !$slot['gewaehlt'] ? ' line-through' : '';
                                    $slotTitel = $slot['vorbei'] ? 'liegt in der Vergangenheit' : ($slot['belegt'] ? 'schon ein Termin' : '');
                                @endphp
                                <button type="button" wire:key="slot-{{ $slot['key'] }}" wire:click="slotUmschalten('{{ $slot['key'] }}')" title="{{ $slotTitel }}" @disabled($slot['vorbei']) class="rounded-md border px-2.5 py-1 text-sm {{ $slotKlasse }}">{{ $slot['start']->format('H:i') }}</button>
                            @endforeach
                        </div>
                    @endforeach
                    @if(count($slotPlan) >= \Platform\Recruiting\Support\SlotPlaner::MAX)
                        <div class="mt-2 text-sm text-amber-800">Mehr als {{ \Platform\Recruiting\Support\SlotPlaner::MAX }} Termine gehen nicht auf einmal. Was danach käme, fehlt hier.</div>
                    @endif
                @endif
            </div>

            <div class="space-y-2">
                <label class="text-sm font-medium text-[var(--ui-secondary)]">Ort</label>
                @if($this->availableEventLocations->isNotEmpty())
                    <select wire:model.live="selectedEventLocationId" class="{{ $slotFeld }}">
                        <option value="">— Vordefinierten Ort wählen oder eigene Adresse eingeben —</option>
                        @foreach($this->availableEventLocations as $loc)
                            <option value="{{ $loc->id }}">{{ $loc->label }} — {{ $loc->full_address }}</option>
                        @endforeach
                    </select>
                @endif
                <input type="text" wire:model="location" placeholder="Adresse (volle Anschrift, steht auch in der Erinnerung)" class="{{ $slotFeld }}">
            </div>
            <x-ui-input-textarea name="description" label="Hinweis für den Bewerber" wire:model="description" />
            <div>
                <label class="mb-1 block text-sm font-medium text-[var(--ui-secondary)]">Gesprächsführer</label>
                <div class="max-h-40 space-y-1 overflow-y-auto rounded-md border border-[var(--ui-border)] p-2">
                    @foreach($this->teamUsers as $user)
                        <label class="flex cursor-pointer items-center gap-2 rounded p-1 text-sm hover:bg-gray-50">
                            <input type="checkbox" wire:model="selectedInterviewers" value="{{ $user->id }}" class="rounded border-gray-300">
                            {{ $user->name }}
                        </label>
                    @endforeach
                </div>
            </div>
            @include('recruiting::livewire.interview-schedule._erinnerung')

            @if($errors->any())
                <div class="rounded-md border border-red-200 bg-red-50 px-3 py-2 text-sm text-red-700">
                    @foreach($errors->all() as $fehler)
                        <div>{{ $fehler }}</div>
                    @endforeach
                </div>
            @endif
        </div>
    @endif
    <x-slot name="footer">
        <x-ui-button variant="secondary" wire:click="closeSlotModal">Abbrechen</x-ui-button>
        <x-ui-button variant="primary" wire:click="saveSlots" wire:loading.attr="disabled" wire:target="saveSlots">{{ $slotKnopf }}</x-ui-button>
    </x-slot>
</x-ui-modal>
