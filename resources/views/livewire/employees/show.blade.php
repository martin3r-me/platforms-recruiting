@php
    $employee = $this->employee;
    $name = $employee
        ? (trim(($employee->first_name ?? '') . ' ' . ($employee->last_name ?? '')) ?: 'Mitarbeiter #' . $employee->id)
        : 'Mitarbeiter';
@endphp
<x-ui-page>
    <x-slot name="navbar">
        <x-ui-page-navbar :title="$name" icon="heroicon-o-identification" />
    </x-slot>

    <x-slot name="actionbar">
        <x-ui-page-actionbar :breadcrumbs="[
            ['label' => 'Recruiting', 'href' => route('recruiting.dashboard'), 'icon' => 'briefcase'],
            ['label' => 'Mitarbeiter', 'href' => route('recruiting.employees.index')],
            ['label' => $name],
        ]">
            {{-- Sprung-Suche: anderen MA finden, ohne eine Ebene zurueck --}}
            <livewire:recruiting.employees.search-jump :current-id="$employee?->id" />
        </x-ui-page-actionbar>
    </x-slot>

    <x-ui-page-container width="full">
        @if(!$employee)
            <div class="p-8 bg-red-50 border border-red-200 rounded-lg text-sm text-red-800">
                Mitarbeiter nicht gefunden.
            </div>
        @else
            @if ($employee->isMaintainedInZas())
                <div class="mb-3 rounded-lg border border-blue-200 bg-blue-50 p-3 text-sm text-blue-800">
                    <b>Stammdaten werden in ZAS gepflegt.</b> Änderungen hier werden mit der nächsten ZAS-Lieferung überschrieben — bitte direkt in ZAS ändern.
                    <span class="text-blue-700/80">Ausgenommen: Telefon, Ausweisnummer, Personalnummer, Firma.</span>
                </div>
            @endif
            @if (!$this->crmLinkMissing && $this->linkedContacts !== [])
                <div class="mb-3 rounded-lg border border-gray-200 bg-white p-3 text-xs text-gray-500">
                    CRM-Kontakt:
                    @foreach ($this->linkedContacts as $lc)
                        <a href="{{ route('crm.contacts.show', ['contact' => $lc['id']]) }}" target="_blank" rel="noopener" class="font-semibold text-blue-700 hover:underline">{{ $lc['name'] }} <span class="font-normal text-gray-400">#{{ $lc['id'] }}</span></a>@if (!$loop->last) · @endif
                    @endforeach
                </div>
            @endif
            {{-- Reiter (Kunde 26.09.): die Einsaetze als eigene Ansicht, sonst wird
                 die Akte endlos lang. Der Reiter steht in der URL. --}}
            <div class="mb-4 flex items-center gap-1 border-b border-gray-200">
                <button type="button" wire:click="setTab('stammdaten')"
                        class="-mb-px border-b-2 px-3 py-2 text-sm font-medium {{ $this->tab === 'stammdaten' ? 'border-blue-600 text-blue-700' : 'border-transparent text-gray-500 hover:text-gray-700' }}">Stammdaten</button>
                <button type="button" wire:click="setTab('dispo')"
                        class="-mb-px border-b-2 px-3 py-2 text-sm font-medium {{ $this->tab === 'dispo' ? 'border-blue-600 text-blue-700' : 'border-transparent text-gray-500 hover:text-gray-700' }}">
                    Dispo-Einsätze
                    @if ($this->dispoAssignmentCount > 0)
                        <span class="ml-1 rounded bg-gray-100 px-1.5 py-0.5 text-[10.5px] font-semibold text-gray-600 tabular-nums">{{ $this->dispoAssignmentCount }}</span>
                    @endif
                </button>
            </div>

            @if ($this->tab === 'stammdaten')
            @php
                $taet = $this->dispoTaetigkeiten;
                $taetAnzahl = count($taet['values']);
            @endphp
            <div class="mb-3 rounded-lg border border-gray-200 bg-white p-3">
                <div class="flex flex-wrap items-center gap-2">
                    <span class="text-xs font-semibold uppercase tracking-wide text-gray-400">Dispo-Tätigkeiten (aus ZAS)</span>
                    <span class="rounded bg-gray-100 px-1.5 py-0.5 text-[10.5px] font-semibold text-gray-600 tabular-nums">{{ $taetAnzahl }}</span>
                    <button type="button" wire:click="openTaetigkeiten" class="text-xs font-semibold text-blue-700 hover:underline">alle anzeigen</button>
                    @if ($taet['synced_at'])
                        <span class="text-[11px] text-gray-400">Stand {{ $taet['synced_at'] }}</span>
                    @endif
                </div>
                @if ($taetAnzahl === 0)
                    <p class="mt-2 text-sm text-gray-500">Noch keine Zuordnung aus ZAS. Bei neu angelegten Mitarbeitern ist das normal — sie kommt mit der ersten Disposition.</p>
                @else
                    <div class="mt-2 flex flex-wrap gap-1">
                        @foreach (array_slice($taet['values'], 0, 12) as $t)
                            <span class="rounded bg-blue-50 px-1.5 py-0.5 text-xs text-blue-800">{{ $t }}</span>
                        @endforeach
                        @if ($taetAnzahl > 12)
                            <button type="button" wire:click="openTaetigkeiten" class="rounded bg-gray-100 px-1.5 py-0.5 text-xs text-gray-600 hover:bg-gray-200">+{{ $taetAnzahl - 12 }} weitere</button>
                        @endif
                    </div>
                @endif
            </div>

            @if ($showTaetigkeitenModal)
                @php $katalog = $this->dispoTaetigkeitenKatalog; @endphp
                <div class="fixed inset-0 z-50 flex items-center justify-center bg-black/40 p-4" wire:click.self="closeTaetigkeiten">
                    <div class="flex max-h-[85dvh] w-full max-w-lg flex-col rounded-lg bg-white">
                        <div class="border-b border-gray-100 p-5 pb-3">
                            <h2 class="text-lg font-semibold">Dispo-Tätigkeiten <span class="text-sm font-normal text-gray-400">({{ $taetAnzahl }} von {{ $this->dispoTaetigkeitenGesamt }})</span></h2>
                            <p class="mt-1 text-sm text-gray-500">Kommt aus ZAS und wird bei jeder Lieferung aktualisiert — hier nicht bearbeitbar.@if ($taet['synced_at']) Stand: {{ $taet['synced_at'] }}.@endif</p>
                            <p class="mt-1 text-sm text-gray-500">Eigene Qualifikationen vergibst du weiter unten unter „Qualifikation & Altbestand".</p>
                            <input type="text" wire:model.live.debounce.250ms="taetigkeitenSuche" placeholder="Tätigkeit suchen …" class="mt-3 w-full rounded-lg border border-gray-200 px-3 py-2 text-sm">
                        </div>
                        <div class="min-h-0 flex-1 overflow-y-auto px-5 py-3">
                            @forelse ($katalog as $eintrag)
                                <div class="flex items-center gap-2 border-b border-gray-50 py-1.5 last:border-0">
                                    @if ($eintrag['hat'])
                                        <span class="flex h-4 w-4 items-center justify-center rounded border border-blue-600 bg-blue-600 text-[10px] font-bold text-white">✓</span>
                                        <span class="text-sm text-gray-900">{{ $eintrag['label'] }}</span>
                                    @else
                                        <span class="h-4 w-4 rounded border border-gray-300"></span>
                                        <span class="text-sm text-gray-400">{{ $eintrag['label'] }}</span>
                                    @endif
                                </div>
                            @empty
                                <p class="py-6 text-center text-sm text-gray-400">Keine Tätigkeit gefunden.</p>
                            @endforelse
                        </div>
                        <div class="flex justify-end border-t border-gray-100 p-4">
                            <button type="button" wire:click="closeTaetigkeiten" class="rounded-lg px-4 py-2 text-sm text-gray-600 hover:bg-gray-100">Schließen</button>
                        </div>
                    </div>
                </div>
            @endif

            @if ($this->crmLinkMissing)
                <div class="mb-3 flex flex-wrap items-center justify-between gap-3 rounded-lg border border-amber-200 bg-amber-50 p-3 text-sm text-amber-800">
                    <div><b>CRM-Zuordnung offen</b> — ohne verknüpften Kontakt erscheint dieser Mitarbeiter in der Kommunikation nur mit Telefonnummer und wird bei zwei Personalnummern nicht als eine Person erkannt.</div>
                    <button type="button" wire:click="$set('showContactAssignModal', true)" class="rounded-lg bg-amber-600 px-3 py-1.5 text-xs font-semibold text-white hover:bg-amber-700">Kontakt zuordnen</button>
                </div>
            @endif

            @if ($showContactAssignModal)
                <div class="fixed inset-0 z-50 flex items-center justify-center bg-black/40 p-4" wire:click.self="$set('showContactAssignModal', false)">
                    <div class="max-h-[85vh] w-full max-w-2xl overflow-y-auto rounded-lg bg-white p-6 space-y-4">
                        <h2 class="text-lg font-semibold">CRM-Kontakt zuordnen</h2>
                        <p class="text-sm text-gray-500">Kandidaten mit gleicher E-Mail oder Telefonnummer. Empfehlung: der Kontakt mit der Chat-Historie — Dubletten aus früheren Läufen tragen meist nur eine Verknüpfung, aber keine Chats.</p>

                        @forelse ($this->contactCandidates as $cand)
                            <div class="flex flex-wrap items-center justify-between gap-3 rounded-lg border {{ $cand['recommended'] ? 'border-green-300 bg-green-50/40' : 'border-gray-200' }} p-3">
                                <div class="min-w-0 text-sm">
                                    <div class="font-semibold text-gray-900">{{ $cand['name'] !== '' ? $cand['name'] : ('Kontakt #' . $cand['id']) }}
                                        <span class="ml-1 text-xs font-normal text-gray-400">#{{ $cand['id'] }} · angelegt {{ $cand['created'] ?? '—' }}</span>
                                        @if ($cand['recommended'])
                                            <span class="ml-1 rounded bg-green-100 px-1.5 py-0.5 text-[10.5px] font-semibold text-green-800">Empfehlung</span>
                                        @endif
                                    </div>
                                    <div class="mt-0.5 text-xs text-gray-500">{{ implode(' · ', array_merge($cand['emails'], $cand['phones'])) ?: 'keine Kontaktdaten' }}</div>
                                    <div class="mt-0.5 text-xs text-gray-500"><b>{{ $cand['threads'] }}</b> Chat(s) · {{ $cand['links'] }} Verknüpfung(en)</div>
                                </div>
                                <button type="button" wire:click="assignContact({{ $cand['id'] }})"
                                        wire:confirm="Diesen Kontakt mit dem Mitarbeiter verknüpfen?"
                                        class="rounded-lg bg-blue-600 px-3 py-1.5 text-xs font-semibold text-white hover:bg-blue-700">verknüpfen</button>
                            </div>
                        @empty
                            <div class="rounded-lg bg-gray-50 p-4 text-sm text-gray-500">Keine Kandidaten gefunden — es gibt keinen Kontakt mit dieser E-Mail oder Nummer. Lege einen neuen an.</div>
                        @endforelse

                        <div class="flex items-center justify-between gap-2 border-t border-gray-100 pt-3">
                            <button type="button" wire:click="createContactForEmployee"
                                    wire:confirm="Neuen Kontakt anlegen? Nur wenn keiner der Kandidaten diese Person ist — sonst entsteht eine weitere Dublette."
                                    class="rounded-lg border border-gray-300 px-3 py-1.5 text-xs font-semibold text-gray-700 hover:bg-gray-50">Neuen Kontakt anlegen</button>
                            <button type="button" wire:click="$set('showContactAssignModal', false)" class="rounded-lg px-3 py-1.5 text-sm text-gray-600 hover:bg-gray-100">Schließen</button>
                        </div>
                    </div>
                </div>
            @endif

            {{-- Quick-Info-Bar --}}
            <div class="bg-emerald-50/40 border border-emerald-200 rounded-lg p-3 flex flex-wrap items-center gap-4 text-xs text-[var(--ui-secondary)]">
                <span class="inline-flex items-center gap-1 px-2 py-0.5 rounded-full text-[10px] font-medium bg-emerald-50 text-emerald-700 border border-emerald-200">
                    @svg('heroicon-o-identification', 'w-3 h-3')
                    Mitarbeiter
                </span>
                @if($employee->position)
                    <div class="inline-flex items-center gap-1.5">
                        @svg('heroicon-o-briefcase', 'w-4 h-4 text-[var(--ui-muted)]')
                        <span>{{ $employee->position->title }}</span>
                    </div>
                @endif
                @if($employee->employed_since)
                    <div class="inline-flex items-center gap-1.5">
                        @svg('heroicon-o-calendar', 'w-4 h-4 text-[var(--ui-muted)]')
                        <span>seit {{ $employee->employed_since->format('d.m.Y') }}</span>
                    </div>
                @endif
                @if($employee->applicant)
                    <div class="inline-flex items-center gap-1.5">
                        @svg('heroicon-o-arrow-uturn-left', 'w-4 h-4 text-[var(--ui-muted)]')
                        <a href="{{ route('recruiting.applicants.show', $employee->applicant->id) }}" wire:navigate
                           class="text-[var(--ui-primary)] hover:underline">Original-Bewerber</a>
                    </div>
                @endif
                @if($employee->portal_token)
                    <div class="inline-flex items-center gap-1.5">
                        @svg('heroicon-o-link', 'w-4 h-4 text-[var(--ui-muted)]')
                        <a href="{{ route('recruiting.public.employee-portal', ['token' => $employee->portal_token]) }}"
                           target="_blank" class="text-[var(--ui-primary)] hover:underline">MA-Portal-Link</a>
                    </div>
                @endif
            </div>

            @if($flash)
                <div class="mt-3 p-2 bg-green-50 border border-green-200 rounded text-xs text-green-800 inline-flex items-center gap-2">
                    @svg('heroicon-o-check-circle', 'w-4 h-4')
                    {{ $flash }}
                </div>
            @endif

            @if($flashError)
                <div class="mt-3 p-2 bg-red-50 border border-red-200 rounded text-xs text-red-800 inline-flex items-center gap-2">
                    @svg('heroicon-o-exclamation-circle', 'w-4 h-4')
                    {{ $flashError }}
                </div>
            @endif

            {{-- Portalsperre (Eskalations-Stufe 3) — nur sichtbar wenn gesetzt --}}
            @if($employee->portal_locked_at)
                <div class="mt-4 p-4 bg-red-50 border border-red-200 rounded-lg flex flex-wrap items-center justify-between gap-3">
                    <div class="flex items-start gap-2 text-sm text-red-900">
                        @svg('heroicon-o-lock-closed', 'w-5 h-5 mt-0.5 flex-shrink-0 text-red-600')
                        <div>
                            <div class="font-medium">MA-Portal-Zugang gesperrt seit {{ $employee->portal_locked_at->format('d.m.Y H:i') }}</div>
                            @if($employee->portal_locked_reason)
                                <div class="text-red-800 mt-0.5">{{ $employee->portal_locked_reason }}</div>
                            @endif
                        </div>
                    </div>
                    <button type="button" wire:click="$dispatch('konto-kasten-portal-entsperren')"
                            class="inline-flex items-center gap-2 px-4 py-2 bg-red-600 text-white text-sm font-medium rounded-md hover:bg-red-700 transition-colors">
                        @svg('heroicon-o-lock-open', 'w-4 h-4')
                        Portalzugang entsperren
                    </button>
                </div>
            @endif

            {{-- Konto-Kasten (Spec HR-Bereich §4) — Anker #konto für den Pilot-Überblick --}}
            <div id="konto" class="mt-4">
                <livewire:recruiting.employees.konto-kasten :employee-id="$employee->id" :key="'konto-kasten-' . $employee->id" />
            </div>

            {{-- Lohn an ZAS (nur MA-Akten) --}}
            @include('recruiting::livewire.employees._lohn-ma', ['lohn' => $this->lohnMa])

            {{-- Vorschuss (Clara 20.11.2026): nur bei eingeschaltetem Vorschuss --}}
            @include('recruiting::livewire.employees._vorschuss-kasten', ['vk' => $this->vorschussKasten])

            {{-- Felder — responsive grid (1 col mobile, 2 col md, 3 col xl) --}}
            <div class="mt-4 space-y-5">
                @foreach($this->fieldGroups() as $section => $fields)
                    @php $isHrOnly = str_contains($section, 'HR-only'); @endphp
                    <div>
                        <h3 class="text-xs font-semibold uppercase tracking-wide {{ $isHrOnly ? 'text-amber-700' : 'text-[var(--ui-muted)]' }} mb-2">{{ $section }}</h3>
                        <div class="{{ $isHrOnly ? 'bg-amber-50/30 border-amber-200' : 'bg-white border-[var(--ui-border)]' }} border rounded-lg p-4 grid grid-cols-1 md:grid-cols-2 xl:grid-cols-3 gap-x-4 gap-y-3">
                            @foreach($fields as $key => $meta)
                                @php
                                    $type = $meta['type'];
                                    $label = $meta['label'];
                                    $currentValue = $employee->getAttribute($key);
                                    $isMissing = ($currentValue === null || $currentValue === '' || $currentValue === []);
                                    $inputBorder = $isMissing ? 'border-red-300' : 'border-[var(--ui-border)]';
                                    // File-Felder + lange Selects bekommen 2 Spalten auf xl-Screens
                                    $spanClass = in_array($type, ['file', 'position', 'multi_lookup'], true) ? 'xl:col-span-2' : '';
                                @endphp
                                <div class="{{ $spanClass }}">
                                    <label class="block text-xs font-medium text-[var(--ui-muted)] mb-1">{{ $label }}</label>

                                    @if($type === 'lookup')
                                        <select wire:model.defer="fieldValues.{{ $key }}"
                                                class="w-full border {{ $inputBorder }} rounded-md px-3 py-1.5 text-sm bg-white">
                                            <option value="">— bitte wählen —</option>
                                            @foreach($this->lookupOptionsFor($meta['lookup']) as $optValue => $optLabel)
                                                <option value="{{ $optValue }}">{{ $optLabel }}</option>
                                            @endforeach
                                        </select>

                                    @elseif($type === 'multi_lookup')
                                        <div class="border {{ $inputBorder }} rounded-md px-3 py-2 text-sm bg-white flex flex-wrap gap-x-4 gap-y-1.5">
                                            @foreach($this->lookupOptionsFor($meta['lookup']) as $optValue => $optLabel)
                                                <label class="inline-flex items-center gap-1.5 cursor-pointer">
                                                    <input type="checkbox"
                                                           wire:model.defer="fieldValues.{{ $key }}"
                                                           value="{{ $optValue }}"
                                                           class="rounded border-[var(--ui-border)]" />
                                                    <span>{{ $optLabel }}</span>
                                                </label>
                                            @endforeach
                                        </div>

                                    @elseif($type === 'bool')
                                        <select wire:model.defer="fieldValues.{{ $key }}"
                                                class="w-full border {{ $inputBorder }} rounded-md px-3 py-1.5 text-sm bg-white">
                                            <option value="">— bitte wählen —</option>
                                            <option value="1">Ja</option>
                                            <option value="0">Nein</option>
                                        </select>

                                    @elseif($type === 'date')
                                        <input type="date" wire:model.defer="fieldValues.{{ $key }}"
                                               class="w-full border {{ $inputBorder }} rounded-md px-3 py-1.5 text-sm" />

                                    @elseif($type === 'datetime')
                                        <input type="datetime-local" wire:model.defer="fieldValues.{{ $key }}"
                                               class="w-full border {{ $inputBorder }} rounded-md px-3 py-1.5 text-sm" />

                                    @elseif($type === 'position')
                                        <select wire:model.defer="fieldValues.{{ $key }}"
                                                class="w-full border {{ $inputBorder }} rounded-md px-3 py-1.5 text-sm bg-white">
                                            <option value="">— keine Stelle —</option>
                                            @foreach($this->positions as $pos)
                                                <option value="{{ $pos->id }}">{{ $pos->title }}</option>
                                            @endforeach
                                        </select>

                                    @elseif($type === 'inline_select')
                                        <select wire:model.defer="fieldValues.{{ $key }}"
                                                class="w-full border {{ $inputBorder }} rounded-md px-3 py-1.5 text-sm bg-white">
                                            <option value="">— bitte wählen —</option>
                                            @foreach(($meta['options'] ?? []) as $opt)
                                                <option value="{{ $opt }}">{{ $opt }}</option>
                                            @endforeach
                                        </select>

                                    @elseif($type === 'file')
                                        @php $uploadProp = $this->uploadPropertyFor($key); @endphp
                                        <div class="flex items-center gap-3 p-2 rounded-md border {{ $isMissing ? 'border-red-300' : 'border-[var(--ui-border)]' }}">
                                            <div class="flex-1 min-w-0 text-sm">
                                                @if($isMissing)
                                                    <span class="text-[var(--ui-muted)] text-xs">Keine Datei hochgeladen</span>
                                                @else
                                                    <a href="{{ route('recruiting.employees.files', ['employee' => $employeeId, 'slot' => $key]) }}"
                                                       target="_blank" rel="noopener"
                                                       title="Dokument in neuem Tab öffnen"
                                                       class="inline-flex items-center gap-1.5 text-[var(--ui-secondary)] truncate hover:underline">
                                                        @svg('heroicon-o-document-check', 'w-4 h-4 text-emerald-600 flex-shrink-0')
                                                        <span class="truncate">{{ $this->fileNameFor($currentValue) ?? 'Datei #' . $currentValue }}</span>
                                                        @svg('heroicon-o-arrow-top-right-on-square', 'w-3.5 h-3.5 text-[var(--ui-muted)] flex-shrink-0')
                                                    </a>
                                                @endif
                                            </div>
                                            @if($uploadProp)
                                                <label class="inline-flex items-center gap-1.5 px-3 py-1.5 bg-[var(--ui-secondary)] text-white text-xs font-medium rounded-md hover:opacity-90 transition cursor-pointer flex-shrink-0">
                                                    @svg('heroicon-o-arrow-up-tray', 'w-3.5 h-3.5')
                                                    @if($isMissing) Hochladen @else Ersetzen @endif
                                                    <input type="file" wire:model="{{ $uploadProp }}"
                                                           accept="image/*,.pdf" class="hidden" />
                                                </label>
                                                <div wire:loading wire:target="{{ $uploadProp }}" class="text-xs text-[var(--ui-muted)] flex-shrink-0">
                                                    Lade hoch...
                                                </div>
                                            @endif
                                        </div>

                                    @else
                                        <input type="text" wire:model.defer="fieldValues.{{ $key }}"
                                               placeholder="{{ $label }}"
                                               class="w-full border {{ $inputBorder }} rounded-md px-3 py-1.5 text-sm" />
                                    @endif
                                </div>
                            @endforeach
                        </div>
                        @php
                            $ifsgHinweisText = $section === 'Gesundheit' ? $this->ifsgHinweis : null;
                        @endphp
                        @if ($ifsgHinweisText !== null)
                            <p class="mt-2 text-xs text-[var(--ui-muted)]">{{ $ifsgHinweisText }}</p>
                        @endif
                    </div>
                @endforeach
            </div>

            {{-- HR-Vertraulich (separate Entity rec_employee_hr_data) --}}
            <div class="mt-5">
                @foreach($this->hrFieldGroups() as $section => $fields)
                    <h3 class="text-xs font-semibold uppercase tracking-wide text-amber-700 mb-2">{{ $section }}</h3>
                    <div class="bg-amber-50/30 border border-amber-200 rounded-lg p-4 grid grid-cols-1 md:grid-cols-2 xl:grid-cols-3 gap-x-4 gap-y-3">
                        @foreach($fields as $key => $meta)
                            @php
                                $type = $meta['type'];
                                $label = $meta['label'];
                                $isReadonly = ($meta['readonly'] ?? false) === true;
                                $hrValue = $employee->ensureHrData()->getAttribute($key);
                                $isMissing = !$isReadonly && ($hrValue === null || $hrValue === '' || $hrValue === []);
                                $inputBorder = $isMissing ? 'border-red-300' : 'border-[var(--ui-border)]';
                                // Date-Casts wuerden als "2026-08-19 00:00:00" gerendert.
                                $displayValue = $hrValue instanceof \DateTimeInterface ? $hrValue->format('d.m.Y') : $hrValue;
                                // Betragsfelder (ZAS-Lohn) mit Komma wie ueberall im Modul; 0 bleibt eine Aussage.
                                if (($meta['format'] ?? null) === 'euro' && is_numeric($displayValue)) {
                                    $displayValue = number_format((float) $displayValue, 2, ',', '.') . ' €/Std';
                                }
                            @endphp
                            <div>
                                <label class="block text-xs font-medium text-[var(--ui-muted)] mb-1">{{ $label }}</label>

                                @if($isReadonly)
                                    {{-- Leerwert-Anzeige: 'empty' aus den Feld-Metadaten; ohne 'empty'
                                         greift aus Rueckwaertskompatibilitaet der erste Options-Wert
                                         (nur fuer export_status sinnvoll, weil dort genau eine Option
                                         existiert). Neue readonly-Felder mit mehreren Optionen MUESSEN
                                         'empty' setzen, sonst wird ein Wert angezeigt, den niemand
                                         gesetzt hat. --}}
                                    {{-- Ausdruecklich auf null/'' pruefen statt ?: — eine echte 0
                                         ist eine Aussage. "Arbeitstage Rest = 0" heisst "darf keinen
                                         Tag mehr arbeiten"; als "noch nichts geliefert" gelesen wuerde
                                         derselbe Mitarbeiter eingeplant. --}}
                                    <div class="w-full border border-[var(--ui-border)] rounded-md px-3 py-1.5 text-sm bg-white text-[var(--ui-secondary)]">
                                        {{ ($displayValue === null || $displayValue === '' || $displayValue === [])
                                            ? ($meta['empty'] ?? $meta['options'][0] ?? 'GO')
                                            : $displayValue }}
                                    </div>

                                @elseif($type === 'lookup')
                                    <select wire:model.defer="hrFieldValues.{{ $key }}"
                                            class="w-full border {{ $inputBorder }} rounded-md px-3 py-1.5 text-sm bg-white">
                                        <option value="">— bitte wählen —</option>
                                        @foreach($this->lookupOptionsFor($meta['lookup']) as $optValue => $optLabel)
                                            <option value="{{ $optValue }}">{{ $optLabel }}</option>
                                        @endforeach
                                    </select>

                                @elseif($type === 'date')
                                    <input type="date" wire:model.defer="hrFieldValues.{{ $key }}"
                                           class="w-full border {{ $inputBorder }} rounded-md px-3 py-1.5 text-sm" />

                                @elseif($type === 'inline_select')
                                    <select wire:model.defer="hrFieldValues.{{ $key }}"
                                            class="w-full border {{ $inputBorder }} rounded-md px-3 py-1.5 text-sm bg-white">
                                        <option value="">— bitte wählen —</option>
                                        @foreach(($meta['options'] ?? []) as $opt)
                                            <option value="{{ $opt }}">{{ $opt }}</option>
                                        @endforeach
                                    </select>

                                @elseif($type === 'multi_lookup')
                                    <div class="border {{ $inputBorder }} rounded-md px-3 py-2 text-sm bg-white flex flex-wrap gap-x-4 gap-y-1.5">
                                        @foreach($this->lookupOptionsFor($meta['lookup']) as $optValue => $optLabel)
                                            <label class="inline-flex items-center gap-1.5 cursor-pointer">
                                                <input type="checkbox"
                                                       wire:model.defer="hrFieldValues.{{ $key }}"
                                                       value="{{ $optValue }}"
                                                       class="rounded border-[var(--ui-border)]" />
                                                <span>{{ $optLabel }}</span>
                                            </label>
                                        @endforeach
                                    </div>

                                @else
                                    <input type="text" wire:model.defer="hrFieldValues.{{ $key }}"
                                           placeholder="{{ $label }}"
                                           class="w-full border {{ $inputBorder }} rounded-md px-3 py-1.5 text-sm" />
                                @endif
                            </div>
                        @endforeach
                    </div>
                @endforeach

                {{-- Zuschlag (read-only) — gepflegt in der Schulungsnachbereitung, gelesen über den verknüpften Bewerber --}}
                @php $maZuschlag = $employee->applicant?->zuschlag; @endphp
                <h3 class="text-xs font-semibold uppercase tracking-wide text-amber-700 mb-2 mt-4">Lohn</h3>
                <div class="bg-amber-50/30 border border-amber-200 rounded-lg p-4">
                    <div class="flex justify-between text-sm">
                        <span class="text-[var(--ui-muted)]">Zuschlag</span>
                        <span class="font-medium text-[var(--ui-secondary)]">
                            {{ $maZuschlag !== null ? number_format((float) $maZuschlag, 2, ',', '.') . ' €/Std' : '—' }}
                        </span>
                    </div>
                </div>
            </div>

            {{-- Vertrag aus der Akte (Spec 2026-10-09 §2.1) --}}
            <div class="mt-6 flex items-center justify-between gap-3">
                <h3 class="text-sm font-semibold text-[var(--ui-secondary)]">Verträge</h3>
                @if($employee?->is_active)
                    <button type="button" wire:click="openVertragModal"
                            class="inline-flex items-center gap-1.5 px-3 py-1.5 border border-[var(--ui-border)] text-[var(--ui-secondary)] bg-white text-xs font-medium rounded-md hover:bg-[var(--ui-muted-5)] transition-colors">
                        @svg('heroicon-o-document-plus', 'w-3.5 h-3.5')
                        Vertrag erstellen
                    </button>
                @else
                    <span class="text-xs text-[var(--ui-muted)]">Akte deaktiviert — kein neuer Vertrag</span>
                @endif
            </div>

            {{-- Signierte Vertraege (Download) --}}
            @php $contracts = $this->signedContracts; @endphp
            @if(!empty($contracts))
                <div class="mt-6 p-4 bg-[var(--ui-muted-5)] border border-[var(--ui-border)] rounded-lg">
                    <h3 class="text-sm font-semibold text-[var(--ui-secondary)] mb-3">Unterschriebene Vertraege</h3>
                    <div class="space-y-2">
                        @foreach($contracts as $c)
                            <div class="flex items-center justify-between gap-3 p-2 bg-white border border-[var(--ui-border)]/60 rounded-md">
                                <div class="flex items-center gap-2 text-sm flex-wrap">
                                    @svg('heroicon-o-document-check', 'w-4 h-4 text-emerald-600')
                                    <span class="font-medium">{{ $c['display_name'] }}</span>
                                    @if($c['merkmale'] !== '')
                                        <span class="text-xs text-[var(--ui-muted)]">{{ $c['merkmale'] }}</span>
                                    @endif
                                    @if($c['code'])
                                        <span class="text-xs text-[var(--ui-muted)]">({{ $c['code'] }})</span>
                                    @endif
                                    <span class="text-xs text-[var(--ui-muted)]">am {{ \Carbon\Carbon::parse($c['signed_at'])->format('d.m.Y') }}</span>
                                    @if($c['superseded_by'])
                                        <span class="text-xs px-2 py-0.5 rounded-full bg-gray-100 text-gray-600 border border-gray-200">
                                            ersetzt durch #{{ $c['superseded_by'] }}
                                        </span>
                                    @endif
                                    @php
                                        $cLaufzeit = implode(' · ', array_filter([
                                            $c['beginn'] ? 'Beginn ' . $c['beginn'] : null,
                                            $c['ende'] ? 'Ende ' . $c['ende'] : null,
                                            $c['zuschlag'] ? 'Zuschlag ' . $c['zuschlag'] . ' €' : null,
                                        ]));
                                    @endphp
                                    @if($cLaufzeit !== '')
                                        <span class="text-xs text-[var(--ui-muted)]">{{ $cLaufzeit }}</span>
                                    @endif
                                </div>
                                <div class="flex items-center gap-2">
                                    @if($c['can_reissue'])
                                        <button type="button" wire:click="openReissueModal({{ $c['id'] }})"
                                                class="inline-flex items-center gap-1.5 px-3 py-1.5 border border-[var(--ui-border)] text-[var(--ui-secondary)] bg-white text-xs font-medium rounded-md hover:bg-[var(--ui-muted-5)] transition-colors">
                                            @svg('heroicon-o-arrow-path', 'w-3.5 h-3.5')
                                            Neu ausstellen
                                        </button>
                                    @endif
                                    <a href="{{ $c['pdf_url'] }}" target="_blank"
                                       class="inline-flex items-center gap-1.5 px-3 py-1.5 border border-emerald-300 text-emerald-800 bg-emerald-50 text-xs font-medium rounded-md hover:bg-emerald-100 transition-colors">
                                        @svg('heroicon-o-document-arrow-down', 'w-3.5 h-3.5')
                                        PDF
                                    </a>
                                </div>
                            </div>
                        @endforeach
                    </div>
                </div>
            @endif

            {{-- Nachweise (Selbstbedienung Portal + HR-Upload). Reine Anzeige — ein
                 Upload gilt sofort als erledigt, es gibt KEINE Bestaetigung mit
                 Wirkung (mehr), weder hier noch in der HR-Inbox (Korrektur K3,
                 24.09.2026). confirmed_at/confirmed_by zeigen nur, falls fuer
                 diesen Nachweis je etwas bestaetigt wurde (Altbestand).
                 Nur bei Umgestellten (15.10.2026): ohne portal_v2_since liefert
                 nachweisUebersicht() eine leere Liste, der Block entfaellt ganz —
                 sonst stuenden rund 1300 Bestandsakten sofort rot auf "fehlt". --}}
            @php $nachweise = $this->nachweisUebersicht; @endphp
            @if(!empty($nachweise))
                <div class="mt-6 p-4 bg-[var(--ui-muted-5)] border border-[var(--ui-border)] rounded-lg">
                    <div class="flex items-center justify-between mb-3">
                        <h3 class="text-sm font-semibold text-[var(--ui-secondary)]">Nachweise</h3>
                        <a href="{{ route('recruiting.employees.proof-inbox') }}" wire:navigate
                           class="text-xs text-[var(--ui-secondary)] hover:underline">
                            Nachweise-Inbox
                        </a>
                    </div>
                    <div class="space-y-1.5">
                        @foreach($nachweise as $n)
                            @php
                                $badgeClass = match($n['status']) {
                                    'abgelaufen' => 'bg-red-50 text-red-700 border-red-200',
                                    'fehlt'      => 'bg-red-50 text-red-700 border-red-200',
                                    'laeuft_ab'  => 'bg-amber-50 text-amber-700 border-amber-200',
                                    default      => 'bg-emerald-50 text-emerald-700 border-emerald-200',
                                };
                                $badgeLabel = match($n['status']) {
                                    'abgelaufen' => 'Abgelaufen',
                                    'fehlt'      => ($n['ohne_datum'] ?? false) ? 'Gültig bis fehlt' : 'Fehlt',
                                    'laeuft_ab'  => 'Läuft bald ab',
                                    default      => 'OK',
                                };
                            @endphp
                            <div class="flex items-center justify-between gap-3 p-2 bg-white border border-[var(--ui-border)]/60 rounded-md text-sm">
                                <div class="flex items-center gap-2 flex-wrap min-w-0">
                                    <span class="font-medium truncate">{{ $n['label'] }}</span>
                                    @if($n['valid_until'])
                                        <span class="text-xs text-[var(--ui-muted)]">bis {{ \Carbon\Carbon::parse($n['valid_until'])->format('d.m.Y') }}</span>
                                    @endif
                                    @if($n['needs_confirmation'])
                                        @if($n['confirmed_at'])
                                            <span class="inline-flex items-center gap-1 px-2 py-0.5 rounded-full text-[10px] font-medium bg-emerald-50 text-emerald-700 border border-emerald-200">
                                                bestätigt{{ $n['confirmed_by'] ? ' von ' . $n['confirmed_by'] : '' }} am {{ $n['confirmed_at'] }}
                                            </span>
                                        @else
                                            {{-- Kein "wartet auf ..." mehr (Korrektur nach K3): es wartet
                                                 nichts, niemand kann das bestaetigen. Die Art steht schon
                                                 im Label links daneben — neutrales Abzeichen ohne
                                                 Zustandsbehauptung. --}}
                                            <span class="inline-flex items-center gap-1 px-2 py-0.5 rounded-full text-[10px] font-medium bg-gray-100 text-gray-600">
                                                zur Kenntnis
                                            </span>
                                        @endif
                                    @endif
                                </div>
                                <span class="inline-flex items-center gap-1 px-2 py-0.5 rounded-full text-[10px] font-medium border flex-shrink-0 {{ $badgeClass }}">
                                    {{ $badgeLabel }}
                                </span>
                            </div>
                        @endforeach
                    </div>
                </div>
            @endif

            {{-- Offene Vertraege (ausgestellt, noch nicht unterschrieben) --}}
            @php $openContracts = $this->openContracts; @endphp
            @if(!empty($openContracts))
                <div class="mt-4 p-4 bg-blue-50/40 border border-blue-200 rounded-lg">
                    <h3 class="text-sm font-semibold text-[var(--ui-secondary)] mb-3">Offene Vertraege</h3>
                    <div class="space-y-2">
                        @foreach($openContracts as $oc)
                            <div class="flex items-center justify-between gap-3 p-2 bg-white border border-[var(--ui-border)]/60 rounded-md">
                                <div class="flex items-center gap-2 text-sm flex-wrap">
                                    @svg('heroicon-o-clock', 'w-4 h-4 text-blue-600')
                                    <span class="font-medium">{{ $oc['display_name'] }}</span>
                                    @if($oc['merkmale'] !== '')
                                        <span class="text-xs text-[var(--ui-muted)]">{{ $oc['merkmale'] }}</span>
                                    @endif
                                    @if($oc['code'])
                                        <span class="text-xs text-[var(--ui-muted)]">({{ $oc['code'] }})</span>
                                    @endif
                                    <span class="text-xs text-[var(--ui-muted)]">
                                        {{ $oc['sent_at'] ? 'versendet am ' . \Carbon\Carbon::parse($oc['sent_at'])->format('d.m.Y') : 'noch nicht versendet' }}
                                    </span>
                                    @php
                                        $ocLaufzeit = implode(' · ', array_filter([
                                            $oc['beginn'] ? 'Beginn ' . $oc['beginn'] : null,
                                            $oc['ende'] ? 'Ende ' . $oc['ende'] : null,
                                            $oc['zuschlag'] ? 'Zuschlag ' . $oc['zuschlag'] . ' €' : null,
                                        ]));
                                    @endphp
                                    @if($ocLaufzeit !== '')
                                        <span class="text-xs text-[var(--ui-muted)]">{{ $ocLaufzeit }}</span>
                                    @endif
                                </div>
                                <div class="flex items-center gap-2">
                                    @if($oc['can_cancel'])
                                        <button type="button" wire:click="vertragStornieren({{ $oc['id'] }})"
                                                wire:confirm="Vertrag stornieren? Der Signaturlink funktioniert danach nicht mehr."
                                                class="inline-flex items-center gap-1.5 px-3 py-1.5 border border-red-200 text-red-700 bg-white text-xs font-medium rounded-md hover:bg-red-50 transition-colors">
                                            Stornieren
                                        </button>
                                    @endif
                                    @if($oc['can_reissue'])
                                        <button type="button" wire:click="openReissueModal({{ $oc['id'] }})"
                                                class="inline-flex items-center gap-1.5 px-3 py-1.5 border border-[var(--ui-border)] text-[var(--ui-secondary)] bg-white text-xs font-medium rounded-md hover:bg-[var(--ui-muted-5)] transition-colors">
                                            @svg('heroicon-o-arrow-path', 'w-3.5 h-3.5')
                                            Neu ausstellen
                                        </button>
                                    @endif
                                    @if($oc['sign_url'])
                                        <div x-data="{ copied: false }" class="flex items-center gap-2">
                                            <input type="text" readonly value="{{ $oc['sign_url'] }}"
                                                   class="w-64 text-xs px-2 py-1 border border-[var(--ui-border)] rounded bg-white" />
                                            <button type="button"
                                                    @click="navigator.clipboard.writeText('{{ $oc['sign_url'] }}'); copied = true; setTimeout(() => copied = false, 2000)"
                                                    class="inline-flex items-center gap-1.5 px-3 py-1.5 border border-blue-300 text-blue-800 bg-blue-50 text-xs font-medium rounded-md hover:bg-blue-100 transition-colors">
                                                <span x-show="!copied">Link kopieren</span>
                                                <span x-show="copied" x-cloak>Kopiert</span>
                                            </button>
                                        </div>
                                    @endif
                                </div>
                            </div>
                        @endforeach
                    </div>
                    <p class="text-xs text-[var(--ui-muted)] mt-2">
                        Der Mitarbeiter kann auch ueber das Portal unterschreiben — der Link hier ist fuer den Einzelversand.
                        Soll sich vor der Unterschrift noch der Zuschlag aendern: "Neu ausstellen" storniert den Vertrag
                        und stellt ihn mit dem neuen Betrag neu aus.
                    </p>
                </div>
            @endif

            {{-- Dokumente bereitstellen und Stand (Spec Dokumente 2026-10-08, §3.2) --}}
            @php
                $dokZeilen = $this->personDokumente;
                $dokKategorien = \Platform\Recruiting\Support\DokumentKategorie::labelsFuerDatei();
                $dokAktionen = \Platform\Recruiting\Support\DokumentKategorie::aktionen();
            @endphp
            <div class="mt-6 p-4 bg-[var(--ui-muted-5)] border border-[var(--ui-border)] rounded-lg">
                <div class="flex items-center justify-between mb-3">
                    <h3 class="text-sm font-semibold text-[var(--ui-secondary)]">Dokumente</h3>
                    <a href="{{ route('recruiting.employees.documents') }}" wire:navigate class="text-xs text-[var(--ui-muted)] hover:underline">Alle Dokumente</a>
                </div>

                <form wire:submit="dokumentBereitstellen" class="grid grid-cols-1 md:grid-cols-12 gap-3 items-end p-3 bg-white border border-[var(--ui-border)]/60 rounded-md">
                    <div class="md:col-span-4">
                        <label class="block text-xs font-medium text-[var(--ui-muted)] mb-1">PDF bis 12 MB</label>
                        <input type="file" accept=".pdf" wire:model="dokumentDatei" class="block w-full text-sm text-gray-600 file:mr-3 file:cursor-pointer file:rounded-md file:border-0 file:bg-blue-50 file:px-3 file:py-1.5 file:text-sm file:font-semibold file:text-blue-700 hover:file:bg-blue-100">
                        <div wire:loading wire:target="dokumentDatei" class="text-xs text-[var(--ui-muted)] mt-1">Wird hochgeladen …</div>
                        @error('dokumentDatei')
                            <p class="text-xs text-red-600 mt-1">{{ $message }}</p>
                        @enderror
                    </div>
                    <div class="md:col-span-4">
                        <label class="block text-xs font-medium text-[var(--ui-muted)] mb-1">Titel</label>
                        <input type="text" wire:model="dokumentTitel" placeholder="z. B. Verschwiegenheitserklärung" class="w-full border border-[var(--ui-border)] rounded-md px-3 py-1.5 text-sm">
                    </div>
                    <div class="md:col-span-2">
                        <label class="block text-xs font-medium text-[var(--ui-muted)] mb-1">Kategorie</label>
                        <select wire:model.live="dokumentKategorie" class="w-full border border-[var(--ui-border)] rounded-md px-3 py-1.5 text-sm bg-white">
                            @foreach ($dokKategorien as $dokCode => $dokLabel)
                                <option value="{{ $dokCode }}">{{ $dokLabel }}</option>
                            @endforeach
                        </select>
                    </div>
                    <div class="md:col-span-2">
                        <label class="block text-xs font-medium text-[var(--ui-muted)] mb-1">Der Mitarbeiter soll</label>
                        <select wire:model="dokumentAktion" class="w-full border border-[var(--ui-border)] rounded-md px-3 py-1.5 text-sm bg-white">
                            @foreach ($dokAktionen as $dokCode => $dokLabel)
                                <option value="{{ $dokCode }}">{{ $dokLabel }}</option>
                            @endforeach
                        </select>
                    </div>
                    {{-- Haken "WhatsApp-Hinweis senden" direkt vor dem Knopf, vorausgewaehlt; aus = notify_mode none. --}}
                    <div class="md:col-span-12 flex items-center justify-end gap-3">
                        <label class="flex items-center gap-2 text-sm cursor-pointer">
                            <input type="checkbox" wire:model="dokumentWhatsApp">
                            WhatsApp-Hinweis senden
                        </label>
                        <button type="submit" wire:loading.attr="disabled" wire:target="dokumentBereitstellen,dokumentDatei"
                                class="inline-flex items-center justify-center px-3 py-1.5 bg-blue-600 text-white text-xs font-medium rounded-md hover:bg-blue-700 disabled:opacity-60">
                            Bereitstellen
                        </button>
                    </div>
                </form>

                @php
                    // Pollt nur, solange eine Zeile juenger als die Versandfrist (30 min) unversucht ist.
                    $dokVersandLaeuft = count(array_filter($dokZeilen, fn ($z) => $z['versand_laeuft'])) > 0;
                @endphp
                <div class="mt-3 space-y-2" @if ($dokVersandLaeuft) wire:poll.10s @endif>
                    @forelse ($dokZeilen as $dz)
                        @php
                            if ($dz['status'] === 'unterschrieben' || $dz['status'] === 'bestaetigt') {
                                $dzBadge = 'border-emerald-200 bg-emerald-50 text-emerald-800';
                            } elseif ($dz['status'] === 'zurueckgezogen') {
                                $dzBadge = 'border-gray-200 bg-gray-100 text-gray-600';
                            } elseif ($dz['status'] === 'offen') {
                                $dzBadge = 'border-red-200 bg-red-50 text-red-800';
                            } else {
                                $dzBadge = 'border-amber-200 bg-amber-50 text-amber-800';
                            }
                            $dzVersand = $dz['versand_text'];
                            $dzZeigtErneut = $dz['kann_erneut_senden'];
                        @endphp
                        <div class="flex items-center justify-between gap-3 p-2 bg-white border border-[var(--ui-border)]/60 rounded-md">
                            <div class="flex items-center gap-2 text-sm flex-wrap">
                                @svg('heroicon-o-document-text', 'w-4 h-4 text-[var(--ui-secondary)]')
                                <span class="font-medium">{{ $dz['title'] }}</span>
                                <span class="text-xs text-[var(--ui-muted)]">{{ $dz['category_label'] }} · {{ $dz['action_label'] }}</span>
                                <span class="inline-flex items-center gap-1 px-2 py-0.5 rounded-full text-[10px] font-medium border {{ $dzBadge }}">{{ $dz['status_label'] }}</span>
                                <span class="text-xs text-[var(--ui-muted)]">{{ $dzVersand }}</span>
                            </div>
                            <div class="flex items-center gap-2">
                                {{-- Info = Text ohne Datei: kein PDF-Link (der Datei-Weg liefe ins Leere). --}}
                                @if (!$dz['is_info'])
                                    <a href="{{ route('recruiting.employees.dokument.datei', ['uuid' => $dz['document_uuid']]) }}" target="_blank"
                                       class="inline-flex items-center gap-1.5 px-3 py-1.5 border border-[var(--ui-border)] text-[var(--ui-secondary)] bg-white text-xs font-medium rounded-md hover:bg-[var(--ui-muted-5)]">PDF</a>
                                @endif
                                @if ($dz['hat_nachweis'])
                                    <a href="{{ route('recruiting.employees.dokument.nachweis', ['uuid' => $dz['recipient_uuid']]) }}" target="_blank"
                                       class="inline-flex items-center gap-1.5 px-3 py-1.5 border border-emerald-300 text-emerald-800 bg-emerald-50 text-xs font-medium rounded-md hover:bg-emerald-100">Nachweis</a>
                                @endif
                                @if ($dzZeigtErneut)
                                    <button type="button" wire:click="dokumentErneutSenden({{ $dz['recipient_id'] }})"
                                            class="inline-flex items-center gap-1.5 px-3 py-1.5 border border-blue-300 text-blue-800 bg-blue-50 text-xs font-medium rounded-md hover:bg-blue-100">Erneut senden</button>
                                @endif
                                @if ($dz['kann_zurueckziehen'])
                                    <button type="button" wire:click="dokumentZurueckziehen({{ $dz['recipient_id'] }})" wire:confirm="Dokument „{{ $dz['title'] }}“ für diese Person zurückziehen?"
                                            class="inline-flex items-center gap-1.5 px-3 py-1.5 border border-[var(--ui-border)] text-[var(--ui-muted)] bg-white text-xs font-medium rounded-md hover:bg-red-50 hover:text-red-700">Zurückziehen</button>
                                @endif
                            </div>
                        </div>
                    @empty
                        <p class="text-xs text-[var(--ui-muted)]">Noch kein Dokument bereitgestellt.</p>
                    @endforelse
                </div>
            </div>

            {{-- Vertrag neu ausstellen --}}
            <x-ui-modal size="sm" model="reissueModalShow">
                <x-slot name="header">Vertrag neu ausstellen</x-slot>
                <div class="p-4 space-y-4">
                    @include('recruiting::livewire.employees._modal-fehler', ['fehler' => $flashError])
                    @if($reissueOpenMode)
                        <p class="text-xs text-[var(--ui-muted)]">
                            Der noch nicht unterschriebene Vertrag wird storniert — sein Signaturlink funktioniert
                            danach nicht mehr. Der neue Vertrag entsteht aus derselben Vorlage mit dem neuen
                            Zuschlag; den neuen Link findest du danach hier unter "Offene Vertraege".
                            Kein Eintrag in den Lohnaenderungen: nach dem stornierten Vertrag wurde nie abgerechnet.
                        </p>
                    @else
                        <p class="text-xs text-[var(--ui-muted)]">
                            Der unterschriebene Vertrag bleibt als Beleg erhalten und wird als ersetzt markiert.
                            Der neue Vertrag entsteht aus derselben Vorlage mit dem neuen Zuschlag — ohne
                            Infektionsschutz-Erklaerung, die ist ja schon unterschrieben.
                        </p>
                    @endif

                    <div>
                        <label class="block text-xs font-medium text-[var(--ui-secondary)] mb-1">Neuer Zuschlag (€/Std)</label>
                        <input type="text" wire:model="reissueZuschlag" placeholder="1,60"
                               class="w-full border border-[var(--ui-border)] rounded-md px-3 py-1.5 text-sm" />
                    </div>

                    <div>
                        <label class="block text-xs font-medium text-[var(--ui-secondary)] mb-1">Vertragsbeginn</label>
                        <input type="date" wire:model="reissueBeginn"
                               class="w-full border border-[var(--ui-border)] rounded-md px-3 py-1.5 text-sm" />
                        <p class="text-xs text-[var(--ui-muted)] mt-1">Leer = Beginn des ersetzten Vertrags uebernehmen.</p>
                    </div>

                    <div>
                        <label class="block text-xs font-medium text-[var(--ui-secondary)] mb-1">Vertragsende</label>
                        <input type="date" wire:model="reissueEnde"
                               class="w-full border border-[var(--ui-border)] rounded-md px-3 py-1.5 text-sm" />
                        <p class="text-xs text-[var(--ui-muted)] mt-1">
                            Leer = aus dem Beginn berechnen (+1 Jahr, Monatsende). Eine abweichende Befristung
                            bitte stehen lassen, sonst laeuft der neue Vertrag laenger als vereinbart.
                        </p>
                    </div>

                    @if(!$reissueOpenMode)
                    <div>
                        <span class="block text-xs font-medium text-[var(--ui-secondary)] mb-1">Grund</span>
                        <label class="flex items-start gap-2 p-2 border border-[var(--ui-border)] rounded-md cursor-pointer">
                            <input type="radio" wire:model="reissueReason" value="correction" class="mt-0.5" />
                            <span class="text-sm">
                                <span class="font-medium">Korrektur</span>
                                <span class="block text-xs text-[var(--ui-muted)]">
                                    Vertrag war falsch, Mitarbeiter noch nicht im Einsatz — keine Meldung ans Lohnbuero.
                                </span>
                            </span>
                        </label>
                        <label class="flex items-start gap-2 p-2 border border-[var(--ui-border)] rounded-md cursor-pointer mt-2">
                            <input type="radio" wire:model="reissueReason" value="raise" class="mt-0.5" />
                            <span class="text-sm">
                                <span class="font-medium">Erhoehung</span>
                                <span class="block text-xs text-[var(--ui-muted)]">
                                    Aenderung im laufenden Verhaeltnis — erscheint in den Lohnaenderungen.
                                </span>
                            </span>
                        </label>
                    </div>
                    @endif

                    <div>
                        <label class="block text-xs font-medium text-[var(--ui-secondary)] mb-1">Notiz (optional)</label>
                        <textarea wire:model="reissueNote" rows="2"
                                  class="w-full border border-[var(--ui-border)] rounded-md px-3 py-1.5 text-sm"
                                  placeholder="z.B. Zuschlag bei Versand falsch angesetzt"></textarea>
                    </div>
                </div>
                <x-slot name="footer">
                    <div class="flex items-center justify-end gap-2">
                        <x-ui-button variant="secondary" wire:click="closeReissueModal">Abbrechen</x-ui-button>
                        <x-ui-button variant="primary" wire:click="reissueContract"
                                     wire:loading.attr="disabled" wire:target="reissueContract">
                            Neu ausstellen
                        </x-ui-button>
                    </div>
                </x-slot>
            </x-ui-modal>

            {{-- Vertrag erstellen (Spec 2026-10-09 §2.1) --}}
            <x-ui-modal size="sm" model="vertragModalShow">
                <x-slot name="header">Vertrag erstellen</x-slot>
                {{-- Vorlagen nur bei offenem Fenster laden, nicht bei jedem Seitenaufbau. --}}
                @php
                    $vertragVorlagen = $vertragModalShow ? $this->vertragsVorlagen : [];
                    $vertragFirma = trim((string) ($employee?->company ?? ''));
                @endphp
                @if($vertragModalShow)
                    @include('recruiting::livewire.employees._vertrag-erstellen', ['vertragVorlagen' => $vertragVorlagen, 'vertragFirma' => $vertragFirma, 'fehler' => $flashError, 'zuschlagHinweis' => $vertragZuschlagHinweis])
                @endif
                <x-slot name="footer">
                    <div class="flex items-center justify-end gap-2">
                        <x-ui-button variant="secondary" wire:click="closeVertragModal">Abbrechen</x-ui-button>
                        @if(!empty($vertragVorlagen))
                            <x-ui-button variant="primary" wire:click="vertragErstellen"
                                         wire:loading.attr="disabled" wire:target="vertragErstellen">
                                Erstellen und senden
                            </x-ui-button>
                        @endif
                    </div>
                </x-slot>
            </x-ui-modal>

            {{-- Sticky Save --}}
            <div class="sticky bottom-0 bg-[var(--ui-surface)] pt-4 mt-6 flex items-center justify-between gap-3 border-t border-[var(--ui-border)]">
                <a href="{{ route('recruiting.employees.index') }}" wire:navigate
                   class="text-xs text-[var(--ui-muted)] hover:text-[var(--ui-secondary)] underline">
                    ← Zurück zur Liste
                </a>
                <button wire:click="saveAll" wire:loading.attr="disabled" wire:target="saveAll"
                        class="inline-flex items-center gap-2 px-5 py-2 bg-[var(--ui-primary)] text-white text-sm font-semibold rounded-md hover:bg-[var(--ui-primary)]/90 transition-colors disabled:opacity-50">
                    @svg('heroicon-o-check', 'w-4 h-4')
                    <span wire:loading.remove wire:target="saveAll">Alle Änderungen speichern</span>
                    <span wire:loading wire:target="saveAll">Speichere...</span>
                </button>
            </div>
            @endif

            @if ($this->tab === 'dispo')
                @php $dispo = $this->dispoAssignments; @endphp
                <div class="space-y-4">
                    <div class="text-sm text-gray-500">
                        Einbuchungen aus ZAS — nur Anzeige. Bestätigen, absagen und anschreiben passiert in der Veranstaltung.
                    </div>

                    @php $absagen = $this->dispoAbsagen; @endphp
                    <div class="rounded-lg border {{ $absagen['anzahl'] > 0 ? 'border-amber-200 bg-amber-50/40' : 'border-gray-200 bg-white' }} p-3">
                        <div class="flex flex-wrap items-center gap-2">
                            <span class="text-xs font-semibold uppercase tracking-wide text-gray-400">Absagen auf Jobanfragen (60 Tage)</span>
                            <span class="rounded bg-gray-100 px-1.5 py-0.5 text-[10.5px] font-semibold text-gray-600 tabular-nums">{{ $absagen['anzahl'] }}</span>
                        </div>
                        @if ($absagen['liste'] === [])
                            <p class="mt-1 text-sm text-gray-500">Keine Absage („Kann nicht“ oder von der Dispo ausgetragen) in den letzten 60 Tagen.</p>
                        @else
                            <ul class="mt-2 space-y-1 text-sm text-gray-700">
                                @foreach ($absagen['liste'] as $ab)
                                    <li wire:key="akte-absage-{{ $loop->index }}">
                                        <span class="tabular-nums text-gray-500">{{ $ab['datum'] !== '' ? \Carbon\Carbon::parse($ab['datum'])->format('d.m.Y') : '' }}</span>
                                        · {{ $ab['veranstaltung'] !== '' ? $ab['veranstaltung'] : 'Einsatz' }}@if ($ab['schicht'] !== '') · {{ $ab['schicht'] }}@endif
                                        · <span class="font-medium">{{ $ab['grund'] }}</span>@if ($ab['notiz'] !== '') · „{{ $ab['notiz'] }}“@endif
                                        <span class="text-xs text-gray-400">(abgesagt {{ $ab['am'] }})</span>
                                    </li>
                                @endforeach
                            </ul>
                        @endif
                    </div>

                    <div>
                        <h3 class="mb-2 text-xs font-semibold uppercase tracking-wide text-[var(--ui-muted)]">
                            Kommende Einsätze @if ($dispo['upcoming'] !== []) <span class="text-gray-400">({{ count($dispo['upcoming']) }})</span> @endif
                        </h3>
                        @if ($dispo['upcoming'] === [])
                            <div class="rounded-lg border border-gray-200 bg-white p-4 text-sm text-gray-500">Aktuell keine Einbuchung.</div>
                        @else
                            <div class="divide-y divide-gray-100 rounded-lg border border-gray-200 bg-white">
                                @foreach ($dispo['upcoming'] as $row)
                                    @include('recruiting::livewire.employees._dispo-row', ['row' => $row])
                                @endforeach
                            </div>
                        @endif
                    </div>

                    @if ($dispo['past'] !== [])
                        <div x-data="{ open: false }">
                            <button type="button" x-on:click="open = !open"
                                    class="mb-2 text-xs font-semibold uppercase tracking-wide text-blue-700 hover:underline">
                                <span x-text="open ? '▾ Vergangene Einsätze verbergen' : '▸ Vergangene Einsätze zeigen'">▸ Vergangene Einsätze zeigen</span>
                                <span class="font-normal normal-case text-gray-400">({{ $dispo['past_total'] }}{{ $dispo['past_total'] > count($dispo['past']) ? ', jüngste ' . count($dispo['past']) : '' }})</span>
                            </button>
                            <div x-show="open" x-cloak class="divide-y divide-gray-100 rounded-lg border border-gray-200 bg-white">
                                @foreach ($dispo['past'] as $row)
                                    @include('recruiting::livewire.employees._dispo-row', ['row' => $row])
                                @endforeach
                            </div>
                        </div>
                    @endif
                </div>
            @endif
        @endif
    </x-ui-page-container>

    {{-- Die Vorgeschichte liegt an der BEWERBUNG, HR landet aber hier. Ohne
         verknuepfte Bewerbung (ZAS-Import) bleibt die Leiste leer und sagt
         auch, warum. --}}
    <x-slot name="activity">
        <x-ui-page-sidebar title="Aktivitäten" width="w-80" :defaultOpen="false" storeKey="activityOpen" side="right">
            @include('recruiting::livewire.shared.activity-log', [
                'logs' => $this->autoPilotLogs,
                'leerText' => $this->employee()?->applicant
                    ? 'Keine Aktivitäten verfügbar'
                    : 'Zu diesem Mitarbeiter ist keine Bewerbung verknüpft — es gibt hier keine Vorgeschichte.',
            ])
            @include('recruiting::livewire.employees._verlauf', ['verlauf' => $this->aktenVerlauf])
        </x-ui-page-sidebar>
    </x-slot>
</x-ui-page>
