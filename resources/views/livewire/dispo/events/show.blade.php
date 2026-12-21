@php
    // Auto-Aktualisierung (Kunde 22.09.): alle 30 s nachladen, damit man sieht,
    // wer geschrieben oder bestaetigt hat. Waehrend ein Fenster offen ist wird
    // NICHT gepollt — ein Render mitten im Tippen kann den Entwurf kosten.
    $pollBlocked = $showSendModal || $showInfoModal || $showNoteModal || $showNotesModal || $showAttachmentModal
        || $showDeclineModal || $crewEmployeeId !== null || $showDressModal || $showDokumentModal || $showZeitModal;
@endphp
<div class="p-4 lg:p-6 space-y-6" @if (!$pollBlocked) wire:poll.visible.30s @endif>
    @php
        $event = $this->event;
        $eventOnly = $this->eventOnly;
        // Zeiterfassung: Spalte „Stempel“ nur bei Schalter an; Datensaetze einmal je Seite geladen.
        $zeitAktiv = $this->zeitAktiv;
        $zeitKarte = $this->zeitEintraege;
        $zeitUeberhang = $this->zeitUeberhaenge;
        $zeitNachmeldung = $this->zeitNachmeldungen;
        $zeitVergessen = $this->zeitVergessen;
        $zeitDienst = $zeitAktiv ? app(\Platform\Recruiting\Services\Zeit\DispoZeiten::class) : null;
        $zeitErledigbar = $this->zeitErledigbar;
        // Zeiten-Ansicht (Markus 19.12.2026): schlanke Tabelle mit Start, Ende, Pause statt der grossen Tabelle.
        $zeitenAn = $zeitAktiv && $zeitenAnsicht;
        $statusLabels = [0 => 'Angebot', 1 => 'Auftrag', 2 => 'Beendet', 3 => 'Storno'];
        $statusClasses = [
            0 => 'bg-gray-100 text-gray-700',
            1 => 'bg-green-100 text-green-800',
            2 => 'bg-blue-50 text-blue-700',
            3 => 'bg-red-100 text-red-800',
        ];
    @endphp

    <div class="flex flex-wrap items-center justify-between gap-2">
        <div>
            <div class="flex items-center gap-2">
            <h1 class="text-xl font-semibold">
                {{ $event->name ?? $event->einsatz_ref }}
                @if ($event->alarmMessage?->status === 'failed')
                    <span class="ml-1 rounded bg-red-100 px-1.5 py-0.5 align-middle text-xs text-red-800">Alarm nicht zugestellt</span>
                @endif
            </h1>
            @include('recruiting::anleitungen._hilfe', ['route' => 'recruiting.dispo.events.show'])
            </div>
            <p class="text-sm text-gray-500">
                {{ $event->einsatz_ref }}
                @if ($event->starts_on) · {{ $event->starts_on->format('d.m.Y') }}@endif
                @if ($event->ends_on && $event->starts_on && !$event->ends_on->isSameDay($event->starts_on)) – {{ $event->ends_on->format('d.m.Y') }}@endif
                @if ($event->einsatzfirma) · {{ $event->einsatzfirma }}@endif
            </p>
        </div>
        {{-- Zurueck ueber die Browser-History, damit die Filter der Liste erhalten bleiben (Kunde 03.09.); ohne History faellt der Link auf die Route zurueck. --}}
        <a href="{{ route('recruiting.dispo.events.index') }}"
           onclick="if (window.history.length > 1 && document.referrer.indexOf(window.location.host) !== -1) { window.history.back(); return false; }"
           class="text-sm text-blue-600 hover:underline">← Zurück zur Liste</a>
    </div>

    @if ($zeitHinweis !== null)
        <div class="flex items-start justify-between gap-3 rounded-lg border border-amber-200 bg-amber-50 px-4 py-2 text-sm text-amber-900">
            <span>{{ $zeitHinweis }}</span>
            <button type="button" wire:click="$set('zeitHinweis', null)" class="text-amber-700 hover:text-amber-900" title="Schließen">✕</button>
        </div>
    @endif

    <div class="grid grid-cols-1 gap-4 md:grid-cols-2">
        @if ($event->venue_text)
            <div class="rounded-lg border border-gray-200 bg-white p-4">
                <div class="text-sm font-medium text-gray-500">Adresse</div>
                <div class="mt-1 whitespace-pre-line text-sm">{{ $event->venue_text }}</div>
            </div>
        @endif
        @if ($event->ort)
            <div class="rounded-lg border border-gray-200 bg-white p-4">
                <div class="text-sm font-medium text-gray-500">Anfahrt / wo genau</div>
                <div class="mt-1 whitespace-pre-line text-sm">{{ $event->ort }}</div>
            </div>
        @endif
        @php
            // Kleidung-Umzug (10/2026): die Karte rendert jetzt IMMER — vorher
            // nur bei gefuelltem dresscode. dressSummary() ist die eine Quelle,
            // die auch das Sende-Fenster liest (Show::dressSummary()).
            $dressSummary = $this->dressSummary;
            $dressHinweis = trim((string) ($event->hinweis ?? ''));
            $dressZas = trim((string) ($event->dresscode ?? ''));
        @endphp
        <div class="rounded-lg border border-gray-200 bg-white p-4">
            <div class="flex items-center justify-between">
                <div class="text-sm font-medium text-gray-500">{{ $dressSummary !== [] ? 'Kleidung' : 'Kleidung / Infos' }}</div>
                @if (!$eventOnly)
                    <button type="button" wire:click="openDressModal" class="text-xs text-blue-600 hover:underline">Anpassen</button>
                @endif
            </div>
            @if ($dressSummary !== [])
                <div class="mt-1 space-y-0.5 text-sm">
                    @foreach ($dressSummary as $row)
                        <div>{{ $row['label'] }} → {{ $row['paket'] }}</div>
                    @endforeach
                </div>
                @if ($dressHinweis !== '')
                    <div class="mt-2">
                        <div class="text-xs font-medium text-gray-500">Infos für alle</div>
                        <div class="mt-0.5 whitespace-pre-line text-sm">{{ $dressHinweis }}</div>
                    </div>
                @endif
                @if ($dressZas !== '')
                    <div class="mt-2 text-xs text-gray-400">
                        <div class="font-medium">ZAS-Text — wird für alle mit Paket ersetzt</div>
                        <div class="mt-0.5 whitespace-pre-line">{{ $dressZas }}</div>
                    </div>
                @endif
            @else
                <div class="mt-1 whitespace-pre-line text-sm">{{ $dressZas !== '' ? $dressZas : '—' }}</div>
            @endif
        </div>
        @php
            $contactEff = $this->contactEffective;
        @endphp
        <div class="rounded-lg border border-gray-200 bg-white p-4">
            <div class="flex items-center justify-between">
                <div class="text-sm font-medium text-gray-500">Ansprechpartner vor Ort</div>
                @if (!$eventOnly)
                    <button type="button" wire:click="openContactModal" class="text-xs text-blue-600 hover:underline">Anpassen</button>
                @endif
            </div>
            <div class="mt-1 text-sm">
                {{ $contactEff['label'] ?? '—' }}
                @if ($contactEff['source'] === 'auto')
                    <span class="ml-1 rounded bg-gray-100 px-1.5 py-0.5 text-xs text-gray-600">Teamleitung (Standard)</span>
                @elseif ($contactEff['source'] === 'manual')
                    <span class="ml-1 rounded bg-amber-50 px-1.5 py-0.5 text-xs text-amber-700">manuell</span>
                @endif
            </div>
        </div>
        @php
            $esc = $this->escalationEffective;
            $escEnabled = $this->dispoSettings['escalation_enabled'];
            $escDayLabel = match ($esc['day']) {
                'einsatztag' => 'am Einsatztag',
                'datum'      => 'am ' . \Carbon\Carbon::parse($esc['date'])->format('d.m.Y'),
                default      => 'am Vortag',
            };
            $escTimesLabel = $esc['times'][1] . ' / ' . $esc['times'][2] . ' / ' . $esc['times'][3];
            // Dispo-Zahlen (Kunde 03.09.): gleiche Zaehlweise wie die Listen-Uebersicht —
            // verschwundene und zur Loeschung gemeldete zaehlen nicht.
            $dispoRows = $event->assignments->filter(fn ($a) => $a->missing_since === null && $a->deletion_marked_at === null);
            $dispoTotal = $dispoRows->count();
            $dispoConfirmed = $dispoRows->whereNotNull('confirmed_at')->count();
            $dispoDeclined = $dispoRows->whereNotNull('declined_at')->count();
            $dispoSent = $dispoRows->whereNull('confirmed_at')->whereNull('declined_at')->whereNotNull('reminder_sent_at')->count();
            $dispoOpen = max(0, $dispoTotal - $dispoConfirmed - $dispoDeclined);
            $dispoFailed = $dispoRows->filter(fn ($a) => $a->hasActiveDeliveryFailure())
                ->pluck('rec_employee_id')->filter()->unique()->count();
            // Sheran 13.11.2026: zur Loeschung gemeldet, in ZAS aber noch drin —
            // zaehlt oben nicht mit, muss aber rausgenommen werden (gleiche
            // Regel wie die Marke in der VA-Liste, Index::mitHandlungsbedarf).
            // Nur ab heute: vergangene Tage verschwinden aus keiner Lieferung mehr,
            // die Marke bliebe sonst fuer immer stehen (Review 13.11.).
            $dispoHeute = now()->toDateString();
            $dispoRausnehmen = $event->assignments
                ->filter(fn ($a) => $a->deletion_marked_at !== null && $a->zas_removed_at === null && $a->missing_since === null
                    && $a->datum->format('Y-m-d') >= $dispoHeute)
                ->count();
        @endphp
        <div class="rounded-lg border border-gray-200 bg-white p-4">
            <div class="text-sm font-medium text-gray-500">Disposition</div>
            @php $dispoDays = $this->dispoDays; @endphp
            @if (count($dispoDays) > 1)
                {{-- Kunde 22.09.: bei Mehrtaegern sagt die Summe nichts ueber den
                     einzelnen Tag. Klick filtert die Tabelle auf diesen Tag. --}}
                <div class="mt-1 space-y-0.5">
                    @foreach ($dispoDays as $d)
                        <button type="button" wire:click="setRowDay('{{ $d['datum'] }}')"
                                class="flex w-full items-center gap-1.5 rounded px-1 py-0.5 text-left text-sm hover:bg-gray-50 {{ $rowDays === [$d['datum']] ? 'bg-blue-50' : '' }}"
                                title="{{ $rowDays === [$d['datum']] ? 'Tagesfilter aufheben' : 'Nur diesen Tag anzeigen' }}">
                            <span class="w-12 shrink-0 font-medium tabular-nums text-gray-500">{{ $d['label'] }}</span>
                            <span class="font-semibold tabular-nums">{{ $d['total'] }}</span> <span class="text-gray-500">gesamt</span>
                            · <span class="font-semibold tabular-nums text-green-700">{{ $d['confirmed'] }}</span> <span class="text-gray-500">bestätigt</span>
                            · <span class="tabular-nums">{{ $d['sent'] }}</span> <span class="text-gray-500">angeschrieben</span>
                            @if ($d['declined'] > 0)
                                · <span class="font-semibold tabular-nums text-red-600">{{ $d['declined'] }}</span> <span class="text-gray-500">abgesagt</span>
                            @endif
                            @if ($d['open'] > 0)
                                <span class="rounded bg-orange-50 px-1.5 py-0.5 text-xs font-semibold text-orange-600">{{ $d['open'] }} offen</span>
                            @else
                                <span class="rounded bg-green-100 px-1.5 py-0.5 text-xs text-green-800">komplett</span>
                            @endif
                        </button>
                    @endforeach
                </div>
                <div class="mt-1 text-xs text-gray-400">
                    Über alle Tage: {{ $dispoTotal }} gesamt · {{ $dispoConfirmed }} bestätigt · {{ $dispoOpen }} offen
                </div>
            @else
            {{-- Kunde 30.09.: "angeschrieben" ist eine TEILMENGE der Offenen und
                 stand bisher gleichrangig daneben — 61 + 1 + 3 sah nach 65 aus,
                 obwohl es 64 sind. Jetzt als Zusatz zur Offen-Zahl. --}}
            <div class="mt-1 text-sm">
                <span class="font-semibold tabular-nums">{{ $dispoTotal }}</span> gesamt
                · <span class="font-semibold tabular-nums text-green-700">{{ $dispoConfirmed }}</span> bestätigt
                @if ($dispoDeclined > 0)
                    · <span class="font-semibold tabular-nums text-red-600">{{ $dispoDeclined }}</span> abgesagt
                @endif
                @if ($dispoOpen > 0)
                    <span class="ml-1 rounded bg-orange-50 px-1.5 py-0.5 text-xs font-semibold text-orange-600">{{ $dispoOpen }} offen</span>
                    @if ($dispoSent > 0)
                        <span class="text-xs text-gray-500">davon {{ $dispoSent }} angeschrieben</span>
                    @endif
                @else
                    <span class="ml-1 rounded bg-green-100 px-1.5 py-0.5 text-xs text-green-800">alle bestätigt</span>
                @endif
            </div>
            @endif
            @if ($dispoFailed > 0)
                <div class="mt-1 text-xs font-semibold text-red-600">⚠ {{ $dispoFailed }} × Zustellproblem — Nummern prüfen / neu senden</div>
            @endif
            @if ($dispoRausnehmen > 0)
                <div class="mt-1 text-xs font-semibold text-red-700">
                    <span class="rounded bg-red-100 px-1.5 py-0.5 text-red-800">{{ $dispoRausnehmen }} rausnehmen</span>
                    zur Löschung gemeldet und in ZAS noch eingebucht — bitte dort herausnehmen
                </div>
            @endif
            <div class="mt-1.5 text-xs text-gray-400">
                @php $dispoOwnPlan = $dispoRows->whereNotNull('escalation_due_1_at')->whereNull('confirmed_at')->whereNull('declined_at')->count(); @endphp
                Eskalation: {{ $escDayLabel }} · {{ $escTimesLabel }}{{ $esc['overridden'] ? ' · angepasst' : '' }}{{ $escEnabled ? '' : ' · deaktiviert' }}{{ $dispoOwnPlan > 0 ? ' · ' . $dispoOwnPlan . ' Empfänger mit eigenem Sendungs-Plan' : '' }} — einstellbar unter „Bestätigungen senden"
            </div>
        </div>
    </div>
    @if ($dokumentFlash !== '')
        <div class="rounded-lg border border-emerald-200 bg-emerald-50 p-3 text-sm text-emerald-800">{{ $dokumentFlash }}</div>
    @endif
    @php $evDoks = $this->eventDokumente; @endphp
    @if ($evDoks !== [])
        <div class="rounded-lg border border-gray-200 bg-white p-4">
            <div class="flex items-center justify-between">
                <div class="text-sm font-medium text-gray-500">Dokumente dieser Veranstaltung</div>
                <a href="{{ route('recruiting.employees.documents') }}" wire:navigate class="text-xs text-blue-600 hover:underline">Zur Dokumente-Seite</a>
            </div>
            <div class="mt-2 space-y-1">
                @foreach ($evDoks as $evd)
                    <div class="flex items-center justify-between text-sm">
                        <span>{{ $evd['title'] }} <span class="text-xs text-gray-400">· {{ $evd['action_label'] }}</span></span>
                        <span class="text-xs tabular-nums text-gray-600">{{ $evd['fortschritt']['text'] }}</span>
                    </div>
                @endforeach
            </div>
        </div>
    @endif

    <div class="rounded-lg border border-gray-200 bg-white">
        <div class="border-b border-gray-100 px-4 py-3 font-medium">
            Einbuchungen ({{ $event->assignments->count() }})
            @php
                $unreadPersons = collect($this->threadsByEmployee)->filter(fn ($t) => !empty($t['is_unread']))->count();
            @endphp
            @if ($unreadPersons > 0)
                <button type="button" wire:click="sortRows('chat')" class="ml-2 inline-flex items-center gap-1 rounded-full bg-blue-600 px-2 py-0.5 text-xs font-semibold text-white align-middle" title="Nach ungelesenen Nachrichten sortieren">💬 {{ $unreadPersons }} neue {{ $unreadPersons === 1 ? 'Nachricht' : 'Nachrichten' }}</button>
            @endif
            @php
                $templateConfigured = $this->dispoSettings['template_id'] !== null;
            @endphp
@if (!$eventOnly)
            @php $noteVariantCount = count($this->noteVariants); @endphp
            @if ($noteVariantCount > 0)
                <button wire:click="openNotesModal"
                        class="rounded bg-white px-3 py-1.5 text-sm font-medium text-gray-600 ring-1 ring-gray-200 hover:bg-gray-50"
                        title="Hinweise dieser Veranstaltung ansehen, korrigieren oder entfernen — ohne Versand">
                    Hinweise aufräumen <span class="tabular-nums opacity-60">{{ $noteVariantCount }}</span>
                </button>
            @endif
            @php
                $dokEingebuchte = count($this->eingebuchteIds);
                $dokKnopfKlasse = $dokEingebuchte > 0 ? 'text-gray-700 ring-gray-200 hover:bg-gray-50' : 'text-gray-400 ring-gray-100 cursor-not-allowed';
                $dokKnopfTitel = $dokEingebuchte > 0 ? 'PDF an alle Eingebuchten dieser Veranstaltung' : 'Niemand eingebucht (Status Auftrag)';
            @endphp
            <button wire:click="openDokumentModal"
                    @disabled($dokEingebuchte === 0)
                    class="rounded bg-white px-3 py-1.5 text-sm font-medium ring-1 {{ $dokKnopfKlasse }}"
                    title="{{ $dokKnopfTitel }}">
                Dokument an Eingebuchte <span class="tabular-nums opacity-60">{{ $dokEingebuchte }}</span>
            </button>
            <a href="{{ route('recruiting.dispo.jobs.create', ['event' => $this->eventId]) }}"
               class="rounded bg-white px-3 py-1.5 text-sm font-medium text-blue-700 ring-1 ring-blue-200 hover:bg-blue-50">Jobs anbieten</a>
            <button wire:click="openInfoModal"
                    class="rounded bg-white px-3 py-1.5 text-sm font-medium text-blue-700 ring-1 ring-blue-200 hover:bg-blue-50">
                Info an Crew
            </button>
            <button wire:click="openSendModal"
                    @if (!$templateConfigured) disabled title="Kein Bestätigungs-Template konfiguriert (Disposition → Einstellungen)" @endif
                    class="rounded px-3 py-1.5 text-sm font-medium {{ $templateConfigured ? 'bg-blue-600 text-white hover:bg-blue-700' : 'bg-gray-200 text-gray-400 cursor-not-allowed' }}">
                Bestätigungen senden
            </button>
            @endif
        </div>
        {{-- Zeilenfilter. Status als Pills (Tagesgeschaeft, ein Klick), die
             Spaltenfilter sitzen seit 05.10. in den Spaltenkoepfen — damit ist
             die Leiste wieder schmal. Vorher lief sie bei fuenf Einsatztagen
             ueber und das Suchfeld legte sich ueber die letzte Pille. --}}
        @php
            $rfCounts = $this->rowFilterCounts;
            $rfOptions = $this->rowFilterOptions;
            $rfAktiv = $this->activeRowFilters;
            $rfLabels = ['' => 'Alle', 'open' => 'Offen', 'confirmed' => '✓ Bestätigt', 'declined' => '✕ Abgesagt', 'read' => 'Gelesen', 'failed' => '⚠ Zustellprobleme'];
            // Absage-Erkennung: Filter nur zeigen, wenn es etwas zu pruefen gibt
            // (oder er gerade aktiv ist) — sonst wird die Leiste wieder zu breit.
            if ($rfCounts['suspected'] > 0 || $rowFilter === 'suspected') {
                $rfLabels['suspected'] = '⚠ Mögliche Absage';
            }
            $suspectedIds = $this->suspectedAssignmentIds;
        @endphp
        <div class="border-b border-gray-100 px-4 py-2.5">
            <div class="flex flex-col gap-2 lg:flex-row lg:flex-wrap lg:items-center lg:gap-1.5">
                {{-- Handy: ein Feld mit dem aktiven Status, Antippen oeffnet die Auswahl. --}}
                <select wire:model.live="rowFilter"
                        class="w-full rounded-full border border-gray-200 px-3 py-1.5 text-xs text-gray-700 focus:border-blue-500 focus:ring-blue-500 lg:hidden">
                    @foreach ($rfLabels as $rfKey => $rfLabel)
                        <option value="{{ $rfKey }}">{{ $rfLabel }} ({{ $rfCounts[$rfKey] }})</option>
                    @endforeach
                </select>
                {{-- Desktop: Pills wie gehabt. --}}
                <div class="hidden flex-wrap items-center gap-1.5 lg:flex">
                    @foreach ($rfLabels as $rfKey => $rfLabel)
                        {{-- "Alle" zaehlt AUCH Verschwundene/zur Loeschung Gemeldete, die
                             Status-Pills nicht — sonst wirkt die Summe falsch (Kunde 30.09.). --}}
                        <button type="button" wire:click="$set('rowFilter', '{{ $rfKey }}')"
                                @if ($rfKey === '' && $rfCounts[''] > $rfCounts['open'] + $rfCounts['confirmed'] + $rfCounts['declined'])
                                    title="Enthält auch {{ $rfCounts[''] - $rfCounts['open'] - $rfCounts['confirmed'] - $rfCounts['declined'] }} Einbuchungen, die aus ZAS verschwunden oder zur Löschung gemeldet sind — die Status-Filter zählen die nicht mit."
                                @endif
                                class="shrink-0 rounded-full border px-2.5 py-1 text-xs {{ $rowFilter === $rfKey ? 'border-blue-600 bg-blue-50 font-medium text-blue-700' : 'border-gray-200 text-gray-600 hover:bg-gray-50' }}">
                            {{ $rfLabel }} <span class="tabular-nums opacity-60">{{ $rfCounts[$rfKey] }}</span>
                        </button>
                    @endforeach
                </div>
                {{-- Handy hat keine Spaltenkoepfe — dort stehen dieselben Filter hier. --}}
                <div class="flex items-center gap-2 text-xs text-gray-500 lg:hidden">
                    <span>Filtern:</span>
                    @include('recruiting::livewire.dispo.events._column-filter', ['label' => 'Datum', 'prop' => 'rowDays', 'options' => $rfOptions['days'], 'selected' => $rowDays])
                    @include('recruiting::livewire.dispo.events._column-filter', ['label' => 'Zeit', 'prop' => 'rowTimes', 'options' => $rfOptions['times'], 'selected' => $rowTimes])
                    @include('recruiting::livewire.dispo.events._column-filter', ['label' => 'Tätigkeit', 'prop' => 'rowTaetigkeiten', 'options' => $rfOptions['taetigkeiten'], 'selected' => $rowTaetigkeiten])
                    @if ($zeitAktiv)
                        @include('recruiting::livewire.dispo.events._column-filter', ['label' => 'Stempel', 'prop' => 'rowStempel', 'options' => $this->rowStempelOptions, 'selected' => $rowStempel, 'align' => 'right'])
                    @endif
                </div>
                <input type="search" wire:model.live.debounce.300ms="rowSearch" placeholder="Mitarbeiter suchen (Name/PNr) …"
                       class="w-full rounded-full border border-gray-200 px-3 py-1 text-xs focus:border-blue-500 focus:ring-blue-500 lg:ml-auto lg:w-64">
            </div>
            @if ($rfAktiv !== [])
                {{-- Ohne diese Zeile sitzt man irgendwann vor einer leeren Tabelle
                     und sieht nicht, welcher Spaltenfilter sie leer macht. --}}
                <div class="mt-2 flex flex-wrap items-center gap-1.5">
                    @foreach ($rfAktiv as $chip)
                        <button type="button" wire:click="removeRowFilter('{{ $chip['prop'] }}', '{{ $chip['value'] }}')"
                                class="inline-flex items-center gap-1 rounded-full bg-blue-50 px-2 py-0.5 text-xs text-blue-700 hover:bg-blue-100"
                                title="Diesen Filter entfernen">
                            {{ $chip['label'] }} <span class="text-blue-400">✕</span>
                        </button>
                    @endforeach
                    <button type="button" wire:click="resetRowFilters" class="ml-1 text-xs text-gray-500 hover:underline">Alle Filter löschen</button>
                </div>
            @endif
        </div>
        @if ($zeitAktiv)
            {{-- Zeiterfassung: wer bucht (Eventzugang) bzw. Haken „nur der Teamleiter stempelt“ (eigene Anmeldung). --}}
            <div class="flex flex-wrap items-center justify-between gap-x-6 gap-y-2 border-b border-gray-100 px-4 py-2">
                @if ($eventOnly)
                    @include('recruiting::livewire.dispo.events._zeit-teamleiter-name', ['zeitTlVorschlaege' => $this->zeitTeamleiterVorschlaege])
                    @if ($event->zeit_nur_teamleiter)
                        <span class="text-xs text-gray-500">Bei dieser Veranstaltung stempeln die Mitarbeiter nicht selbst.</span>
                    @endif
                {{-- Der Haken steht erst in der Zeiten-Ansicht (Sebastian 20.12.2026) — in der Liste lenkt er nur ab. --}}
                @elseif ($zeitenAn)
                    <label class="flex items-center gap-2 text-sm text-gray-700" title="Der Mitarbeiter sieht im Portal dann nur die erfassten Zeiten und kann nicht selbst ein- oder auschecken.">
                        <input type="checkbox" wire:click="zeitNurTeamleiterSetzen({{ $event->zeit_nur_teamleiter ? 'false' : 'true' }})" @checked($event->zeit_nur_teamleiter) wire:key="zeit-nur-tl-{{ $event->zeit_nur_teamleiter ? 1 : 0 }}" class="rounded border-gray-300">
                        <span>Zeiten erfasst nur der Teamleiter</span>
                    </label>
                @endif
                {{-- Zeiten-Ansicht: Start, Ende, Pause und Stunden als eigene Spalten, filterbar (Markus 19.12.2026). --}}
                <button type="button" wire:click="zeitenAnsichtUmschalten"
                        class="ml-auto rounded border px-3.5 py-1.5 text-sm font-medium {{ $zeitenAn ? 'border-gray-300 text-gray-700 hover:bg-gray-50' : 'border-blue-600 bg-blue-600 text-white shadow-sm hover:bg-blue-700' }}"
                        title="{{ $zeitenAn ? 'Zurück zur Liste aller Einbuchungen' : 'Start, Ende, Pause und Stunden als Tabelle – zum Prüfen und Filtern' }}">{{ $zeitenAn ? '← Zurück zur Liste' : 'Zeiten 🕒' }}</button>
            </div>
        @endif
        {{-- Nachgemeldete Enden warten auf Freigabe (Markus 16.12.2026): solange ist die Veranstaltung nicht abgeschlossen. --}}
        @if ($zeitAktiv && $zeitNachmeldung !== [])
            <div class="border-b border-amber-200 bg-amber-50 px-4 py-2 text-sm text-amber-900">
                {{ \Platform\Recruiting\Services\Zeit\ZeitNachmelden::hinweis(count($zeitNachmeldung)) }}
                <span class="text-xs text-amber-800">In der Spalte „{{ $zeitenAn ? 'Zustand' : 'Stempel' }}“ steht „Ende gemeldet“ – dort anklicken.</span>
            </div>
        @endif
        {{-- Sammel-Knopf nur in der Zeiten-Ansicht (Sebastian 20.12.2026): dort sieht man, was man sperrt. --}}
        @if ($zeitenAn && $zeitErledigbar > 0)
            <div class="border-b border-gray-100 px-4 py-2">
                <button type="button" wire:click="zeitAlleErledigt"
                        wire:confirm="{{ $zeitErledigbar }} Einträge als erledigt markieren? Danach sind sie gesperrt."
                        class="rounded border border-gray-300 px-3 py-1.5 text-xs text-gray-700 hover:bg-gray-50"
                        title="Wirkt auf die aktuell gefilterten Zeilen">Alle ausgecheckten als erledigt markieren ({{ $zeitErledigbar }})</button>
            </div>
        @endif
        @if ($zeitenAn)
            @include('recruiting::livewire.dispo.events._zeiten-tabelle', [
                'rows' => $this->filteredAssignments,
                'zeilen' => $this->zeitenZeilen,
                'optionen' => $this->zeitenOptionen,
                'filter' => $this->zeitenFilterFuerAnsicht(),
                'abweichend' => $this->zeitenAbweichend,
                'ueberZehn' => $this->zeitenUeberZehn,
                'summe' => $this->zeitenSumme,
                'ueberhang' => $zeitUeberhang,
                'nachmeldung' => $zeitNachmeldung,
                'spalten' => [
                    'days' => $rfOptions['days'], 'taetigkeiten' => $rfOptions['taetigkeiten'], 'stempel' => $this->rowStempelOptions,
                    'rowDays' => $rowDays, 'rowTaetigkeiten' => $rowTaetigkeiten, 'rowStempel' => $rowStempel,
                ],
                'rowSort' => $rowSort,
                'rowSortDir' => $rowSortDir,
                'leer' => $rowFilter === '' && trim($rowSearch) === '' && $rfAktiv === [] ? 'Keine Einbuchungen.' : 'Keine Einbuchungen für diese Auswahl.',
            ])
        @else
        {{-- Mobil: Crew-Liste statt 9-Spalten-Tabelle — Name, Zeit, Chips, grosser Chat-Knopf.
             Desktop (lg:) rendert unveraendert die Tabelle darunter. --}}
        <div class="divide-y divide-gray-100 lg:hidden">
            @php
                $threadsM = $this->threadsByEmployee;
                $canonMapM = $this->identity['canon'];
                $chasedM = $this->chasedByEmployee;
            @endphp
            @forelse ($this->filteredAssignments as $assignment)
                @php
                    $cidM = $assignment->rec_employee_id ? ($canonMapM[(int) $assignment->rec_employee_id] ?? (int) $assignment->rec_employee_id) : null;
                    $thrM = $cidM !== null ? ($threadsM[$cidM] ?? null) : null;
                    // Kunde 09.10.: an diesem Tag „Wo bist du?" geschickt -> Blase violett (Ungelesen/blau geht vor).
                    $chaseM = $cidM !== null ? ($chasedM[$cidM][$assignment->datum->format('Y-m-d')] ?? null) : null;
                    $attListM = $assignment->rec_employee_id ? ($this->attachmentsByEmployee[$assignment->rec_employee_id] ?? []) : [];
                    $noteM = $assignment->rec_employee_id ? trim($notes[$assignment->rec_employee_id] ?? '') : '';
                    $zeitM = $assignment->datum->format('d.m.Y');
                    if ($assignment->von) {
                        $zeitM .= ' · ' . $assignment->von . ($assignment->bis ? '–' . $assignment->bis : '');
                    }
                    if ($assignment->taetigkeit) {
                        $zeitM .= ' · ' . $assignment->taetigkeit;
                    }
                @endphp
                <div class="flex items-start gap-3 px-4 py-3 {{ $assignment->missing_since ? 'opacity-50' : '' }}">
                    <div class="min-w-0 flex-1">
                        <div class="text-sm font-semibold text-gray-900">
                            @if ($assignment->employee)
                                <button type="button" wire:click="openCrew({{ $assignment->rec_employee_id }})" class="text-left">
                                    {{ \Platform\Recruiting\Support\NachnameZuerst::von($assignment->employee->first_name, $assignment->employee->last_name) }}
                                </button>
                            @else
                                <span class="rounded bg-orange-50 px-1.5 py-0.5 text-xs font-normal text-orange-600">PNr unbekannt: {{ $assignment->pnr_raw }}</span>
                            @endif
                        </div>
                        <div class="mt-0.5 text-xs text-gray-500 tabular-nums">{{ $zeitM }}</div>
                        <div class="mt-1.5 flex flex-wrap items-center gap-1">
                            <span class="rounded px-1.5 py-0.5 text-xs {{ $statusClasses[$assignment->status_id] ?? 'bg-gray-100 text-gray-700' }}">
                                {{ $statusLabels[$assignment->status_id] ?? $assignment->status_id }}
                            </span>
                            @if ($assignment->missing_since)
                                <span class="rounded bg-red-50 px-1.5 py-0.5 text-xs text-red-600">verschwunden</span>
                            @endif
                            @include('recruiting::livewire.dispo.events._confirmation-chips', ['assignment' => $assignment, 'suspected' => isset($suspectedIds[$assignment->id])])
                        </div>
                        @if ($zeitAktiv && $assignment->rec_employee_id)
                            <div class="mt-1.5">
                                @include('recruiting::livewire.dispo.events._stempel-zelle', ['assignment' => $assignment, 'zelle' => $zeitDienst->zelle($zeitKarte[(int) $assignment->id] ?? null), 'eventOnly' => $eventOnly, 'ueberhang' => $zeitUeberhang[(int) $assignment->id] ?? null, 'nachgemeldet' => $zeitNachmeldung[(int) $assignment->id] ?? null, 'vergessen' => isset($zeitVergessen[(int) $assignment->id])])
                            </div>
                        @endif
                        @if ($noteM !== '' || $attListM !== [])
                            <div class="mt-1.5 flex flex-wrap items-center gap-x-3 gap-y-1 text-xs text-gray-500">
                                @if ($noteM !== '')
                                    @if ($eventOnly)
                                        <span class="max-w-full truncate">✎ {{ $noteM }}</span>
                                    @else
                                        <button type="button" wire:click="openNote({{ $assignment->rec_employee_id }})" class="max-w-full truncate text-left">✎ {{ $noteM }}</button>
                                    @endif
                                @endif
                                @foreach ($attListM as $attM)
                                    <a href="{{ route('recruiting.dispo.attachments.download', ['uuid' => $attM->uuid]) }}" target="_blank" rel="noopener" class="max-w-full truncate text-blue-600">📎 {{ $attM->original_filename }}</a>
                                @endforeach
                            </div>
                        @endif
                    </div>
                    @if ($thrM)
                        <button type="button" wire:click="openChat({{ $cidM }})"
                                class="relative mt-0.5 inline-flex h-10 w-10 shrink-0 items-center justify-center rounded-full {{ $thrM['is_unread'] ? 'bg-blue-600 text-white' : ($chaseM ? 'bg-violet-100 text-violet-700' : 'bg-gray-100 text-gray-500') }}"
                                title="{{ $thrM['is_unread'] ? 'Neue Nachricht' : 'Nachrichten ansehen' }}{{ $chaseM ? ' · „Wo bist du?" gesendet um ' . $chaseM : '' }}">
                            <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M4 4h16v12H7l-3 3z"/></svg>
                            @if ($thrM['is_unread'])
                                <span class="absolute -right-0.5 -top-0.5 h-3 w-3 rounded-full bg-red-500 ring-2 ring-white"></span>
                            @endif
                        </button>
                    @endif
                </div>
            @empty
                <div class="px-4 py-8 text-center text-sm text-gray-500">{{ $rowFilter === '' && trim($rowSearch) === '' && $rfAktiv === [] ? 'Keine Einbuchungen.' : 'Keine Einbuchungen für diese Auswahl.' }}</div>
            @endforelse
        </div>

        {{-- Seitlich scrollbar wie die Uebersicht (17.11.2026): mit ausgeklappter Seitenleiste ist der Inhalt schmaler als die Tabelle.
             Mindesthoehe PFLICHT: overflow-x macht die Huelle auch senkrecht zum Scroll-Kasten, die Spaltenfilter-Menues
             im Tabellenkopf (_column-filter, bis ca. 19rem hoch) wuerden bei wenigen Zeilen sonst abgeschnitten (Review 17.11.). --}}
        <div class="hidden overflow-x-auto lg:block" style="min-height: 22rem">
        <table class="w-full text-sm">
            <thead class="text-left text-gray-500">
                @php $rowSortArrow = fn ($c) => $rowSort === $c ? ($rowSortDir === 'desc' ? ' ▼' : ' ▲') : ''; @endphp
                <tr>
                    <th class="px-4 py-2 font-medium whitespace-nowrap"><button type="button" wire:click="sortRows('datum')" class="hover:text-gray-800" title="Sortieren">Datum{{ $rowSortArrow('datum') }}</button>@include('recruiting::livewire.dispo.events._column-filter', ['label' => 'Datum', 'prop' => 'rowDays', 'options' => $rfOptions['days'], 'selected' => $rowDays])</th>
                    <th class="px-4 py-2 font-medium whitespace-nowrap"><button type="button" wire:click="sortRows('zeit')" class="hover:text-gray-800" title="Sortieren">Zeit{{ $rowSortArrow('zeit') }}</button>@include('recruiting::livewire.dispo.events._column-filter', ['label' => 'Anfangszeit', 'prop' => 'rowTimes', 'options' => $rfOptions['times'], 'selected' => $rowTimes])</th>
                    <th class="px-4 py-2 font-medium whitespace-nowrap"><button type="button" wire:click="sortRows('taetigkeit')" class="hover:text-gray-800" title="Sortieren">Tätigkeit{{ $rowSortArrow('taetigkeit') }}</button>@include('recruiting::livewire.dispo.events._column-filter', ['label' => 'Tätigkeit', 'prop' => 'rowTaetigkeiten', 'options' => $rfOptions['taetigkeiten'], 'selected' => $rowTaetigkeiten])</th>
                    <th class="px-4 py-2 font-medium"><button type="button" wire:click="sortRows('mitarbeiter')" class="hover:text-gray-800" title="Sortieren">Mitarbeiter{{ $rowSortArrow('mitarbeiter') }}</button></th>
                    <th class="px-4 py-2 font-medium text-center"><button type="button" wire:click="sortRows('chat')" class="hover:text-gray-800" title="Nach ungelesenen Nachrichten sortieren">💬{{ $rowSortArrow('chat') }}</button></th>
                    <th class="px-4 py-2 font-medium">Status</th>
                    <th class="px-4 py-2 font-medium">Bestätigung</th>
                    @if ($zeitAktiv)
                        <th class="px-4 py-2 font-medium whitespace-nowrap" title="Stempeluhr: eingecheckt / ausgecheckt (Zeiten in Ortszeit)"><span>Stempel</span>@include('recruiting::livewire.dispo.events._column-filter', ['label' => 'Stempel', 'prop' => 'rowStempel', 'options' => $this->rowStempelOptions, 'selected' => $rowStempel, 'align' => 'right'])</th>
                    @endif
                    <th class="px-4 py-2 font-medium">Hinweis</th>
                    <th class="px-4 py-2 font-medium">Anhang</th>
                    <th class="px-4 py-2 font-medium text-center" title="In ZAS rausgenommen (nur Dokumentation — wir schreiben nie nach ZAS)">ZAS raus</th>
                </tr>
            </thead>
            <tbody class="divide-y divide-gray-100">
                @php
                    $threads = $this->threadsByEmployee;
                    $canonMap = $this->identity['canon'];
                    $chased = $this->chasedByEmployee;
                @endphp
                @forelse ($this->filteredAssignments as $assignment)
                    @php
                        // „kommt später“ und noch nicht eingecheckt: Zeile farbig, damit der Teamleiter sie unter „fehlt noch“ sieht (Markus 20.11.2026).
                        $zeileKommtSpaeter = $assignment->late_marked_at !== null && (($this->zeitEintraege[$assignment->id] ?? null)?->kommen_at === null);
                    @endphp
                    <tr class="group {{ $assignment->missing_since ? 'opacity-50' : '' }} {{ $zeileKommtSpaeter ? 'bg-amber-50' : '' }}">
                        <td class="px-4 py-2 whitespace-nowrap">{{ $assignment->datum->format('d.m.Y') }}</td>
                        <td class="px-4 py-2 whitespace-nowrap">{{ $assignment->von ?? '—' }}@if ($assignment->bis)–{{ $assignment->bis }}@endif</td>
                        <td class="px-4 py-2">{{ $assignment->taetigkeit ?? '—' }}</td>
                        <td class="px-4 py-2">
                            @if ($assignment->employee)
                                {{-- Kunde 02.09.: kein Link in die volle MA-Akte — abgespecktes Kaertchen als Modal. --}}
                                <button type="button" wire:click="openCrew({{ $assignment->rec_employee_id }})" class="text-left text-blue-600 hover:underline">
                                    {{ \Platform\Recruiting\Support\NachnameZuerst::von($assignment->employee->first_name, $assignment->employee->last_name) }}
                                </button>
                            @else
                                <span class="rounded bg-orange-50 px-1.5 py-0.5 text-xs text-orange-600">PNr unbekannt: {{ $assignment->pnr_raw }}</span>
                            @endif
                        </td>
                        <td class="px-4 py-2 text-center">
                            @php
                                $cid = $assignment->rec_employee_id ? ($canonMap[(int) $assignment->rec_employee_id] ?? (int) $assignment->rec_employee_id) : null;
                                $thr = $cid !== null ? ($threads[$cid] ?? null) : null;
                                $chase = $cid !== null ? ($chased[$cid][$assignment->datum->format('Y-m-d')] ?? null) : null;
                            @endphp
                            @if ($thr)
                                <button type="button" wire:click="openChat({{ $cid }})"
                                        class="relative inline-flex h-7 w-7 items-center justify-center rounded-full {{ $thr['is_unread'] ? 'bg-blue-600 text-white' : ($chase ? 'bg-violet-100 text-violet-700 hover:bg-violet-200' : 'bg-gray-100 text-gray-500 hover:bg-gray-200') }}"
                                        title="{{ $thr['is_unread'] ? 'Neue Nachricht' : 'Nachrichten ansehen' }}{{ $chase ? ' · „Wo bist du?" gesendet um ' . $chase : '' }}">
                                    <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M4 4h16v12H7l-3 3z"/></svg>
                                    @if ($thr['is_unread'])
                                        <span class="absolute -right-0.5 -top-0.5 h-2.5 w-2.5 rounded-full bg-red-500 ring-2 ring-white"></span>
                                    @endif
                                </button>
                            @else
                                <span class="text-gray-300">—</span>
                            @endif
                        </td>
                        <td class="px-4 py-2">
                            <span class="rounded px-1.5 py-0.5 text-xs {{ $statusClasses[$assignment->status_id] ?? 'bg-gray-100 text-gray-700' }}">
                                {{ $statusLabels[$assignment->status_id] ?? $assignment->status_id }}
                            </span>
                            @if ($assignment->missing_since)
                                <span class="ml-1 rounded bg-red-50 px-1.5 py-0.5 text-xs text-red-600" title="Fehlt seit {{ $assignment->missing_since->format('d.m.Y H:i') }} im ZAS-Vollbestand">verschwunden</span>
                            @endif
                            @if ($assignment->late_marked_at)
                                <button type="button" wire:click="toggleLate({{ $assignment->id }})"
                                        class="ml-1 rounded bg-amber-100 px-1.5 py-0.5 text-xs font-medium text-amber-800" title="Kommt später – markiert {{ $assignment->late_marked_at->format('d.m. H:i') }}. Nur für die Planung vor Ort. Klicken zum Entfernen">⏱ kommt später</button>
                            @else
                                <button type="button" wire:click="toggleLate({{ $assignment->id }})"
                                        class="ml-1 rounded px-1 py-0.5 text-xs text-gray-300 opacity-0 hover:text-amber-600 group-hover:opacity-100 focus:opacity-100" title="Als „kommt später“ markieren (hat sich gemeldet)">⏱</button>
                            @endif
                        </td>
                        <td class="px-4 py-2">
                            @include('recruiting::livewire.dispo.events._confirmation-chips', ['assignment' => $assignment, 'suspected' => isset($suspectedIds[$assignment->id])])
                            @if (!$eventOnly && $assignment->declined_at)
                                <button type="button" wire:click="undoDecline({{ $assignment->id }})"
                                        wire:confirm="Absage zurücknehmen? Der Tag ist danach wieder offen und läuft normal in Versand und Eskalation."
                                        class="ml-1 rounded border border-gray-300 px-1.5 py-0.5 text-xs text-gray-600 opacity-60 hover:bg-gray-50 hover:opacity-100"
                                        title="Absage zurücknehmen — Tag wird wieder offen">↩ zurücknehmen</button>
                            @endif
                            @if (!$eventOnly && $assignment->rec_employee_id && !$assignment->confirmed_at && !$assignment->declined_at && !$assignment->missing_since)
                                <button type="button" wire:click="manualConfirm({{ $assignment->rec_employee_id }})"
                                        wire:confirm="Manuell bestätigen? Gilt für alle kommenden Tage dieser Veranstaltung, holt ggf. zur Löschung Gemeldete zurück und entsperrt das MA-Portal."
                                        class="ml-1 rounded border border-green-200 px-1.5 py-0.5 text-xs text-green-700 opacity-60 hover:bg-green-50 hover:opacity-100"
                                        title="Manuell bestätigen (z. B. telefonische Zusage) — stoppt die Eskalation">✓ manuell</button>
                            @endif
                        </td>
                        @if ($zeitAktiv)
                            <td class="px-4 py-2 whitespace-nowrap">
                                @include('recruiting::livewire.dispo.events._stempel-zelle', ['assignment' => $assignment, 'zelle' => $zeitDienst->zelle($zeitKarte[(int) $assignment->id] ?? null), 'eventOnly' => $eventOnly, 'ueberhang' => $zeitUeberhang[(int) $assignment->id] ?? null, 'nachgemeldet' => $zeitNachmeldung[(int) $assignment->id] ?? null, 'vergessen' => isset($zeitVergessen[(int) $assignment->id])])
                            </td>
                        @endif
                        <td class="px-4 py-2">
                            @if ($assignment->rec_employee_id)
                                @php $note = trim($notes[$assignment->rec_employee_id] ?? ''); @endphp
                                @if ($eventOnly)
                                    @if ($note !== '')
                                        <span class="block max-w-[14rem] truncate text-xs text-gray-700" title="{{ $note }}">{{ $note }}</span>
                                    @endif
                                @else
                                <button type="button" wire:click="openNote({{ $assignment->rec_employee_id }})"
                                        class="group flex max-w-[14rem] items-center gap-1 text-left text-xs {{ $note !== '' ? 'text-gray-700' : 'text-gray-400' }} hover:text-blue-600"
                                        title="{{ $note !== '' ? $note : 'Hinweis hinzufügen' }}">
                                    @if ($note !== '')
                                        <span class="truncate">{{ $note }}</span>
                                        <span class="shrink-0 text-blue-500 opacity-0 group-hover:opacity-100">✎</span>
                                    @else
                                        <span>✎ Hinweis hinzufügen</span>
                                    @endif
                                </button>
                                @endif
                            @endif
                        </td>
                        <td class="px-4 py-2">
                            @if ($assignment->rec_employee_id)
                                @php
                                    $attList = $this->attachmentsByEmployee[$assignment->rec_employee_id] ?? [];
                                    $attCount = count($attList);
                                @endphp
                                {{-- Kompakt (Kunde 03.09.): ein Eintrag pro Zelle, Verwaltung im Modal —
                                     sonst waechst die Tabelle bei mehreren Dokumenten je MA in die Hoehe. --}}
                                @if ($eventOnly)
                                    @if ($attCount === 1)
                                        <a href="{{ route('recruiting.dispo.attachments.download', ['uuid' => $attList[0]->uuid]) }}" target="_blank" rel="noopener"
                                           class="max-w-[12rem] truncate text-xs text-blue-600 hover:underline" title="{{ $attList[0]->original_filename }}">📎 {{ $attList[0]->original_filename }}</a>
                                    @elseif ($attCount > 1)
                                        <div class="space-y-0.5">
                                            @foreach ($attList as $att)
                                                <a href="{{ route('recruiting.dispo.attachments.download', ['uuid' => $att->uuid]) }}" target="_blank" rel="noopener"
                                                   class="block max-w-[12rem] truncate text-xs text-blue-600 hover:underline" title="{{ $att->original_filename }}">📎 {{ $att->original_filename }}</a>
                                            @endforeach
                                        </div>
                                    @endif
                                @else
                                    <button type="button" wire:click="openAttachment({{ $assignment->rec_employee_id }})"
                                            class="text-xs {{ $attCount > 0 ? 'font-medium text-blue-600 hover:underline' : 'text-gray-400 hover:text-blue-600' }}">
                                        @if ($attCount === 0)
                                            + Anhang
                                        @elseif ($attCount === 1)
                                            📎 1 Datei
                                        @else
                                            📎 {{ $attCount }} Dateien
                                        @endif
                                    </button>
                                @endif
                            @endif
                        </td>
                        <td class="px-4 py-2 text-center">
                            @if ($eventOnly)
                                @if ($assignment->zas_removed_at)<span class="text-green-600" title="{{ $assignment->zas_removed_at->format('d.m.Y H:i') }}">✓</span>@endif
                            @else
                                <input type="checkbox" {{ $assignment->zas_removed_at ? 'checked' : '' }}
                                       wire:click="toggleZasRemoved({{ $assignment->id }})"
                                       class="rounded border-gray-300 text-blue-600"
                                       title="{{ $assignment->zas_removed_at ? 'Rausgenommen am ' . $assignment->zas_removed_at->format('d.m.Y H:i') : 'Als in ZAS rausgenommen markieren' }}">
                            @endif
                        </td>
                    </tr>
                @empty
                    <tr><td colspan="{{ $zeitAktiv ? 11 : 10 }}" class="px-4 py-8 text-center text-gray-500">{{ $rowFilter === '' && trim($rowSearch) === '' && $rfAktiv === [] ? 'Keine Einbuchungen.' : 'Keine Einbuchungen für diese Auswahl.' }}</td></tr>
                @endforelse
            </tbody>
        </table>
        </div>
        @endif
    </div>

    @if ($showSendModal)
        <div class="fixed inset-0 z-50 flex items-start justify-center overflow-y-auto bg-black/40 p-4 sm:items-center" wire:click.self="$set('showSendModal', false)">
            <div class="w-full max-w-lg my-auto flex max-h-[calc(100dvh-2rem)] flex-col rounded-lg bg-white">
                <div class="shrink-0 px-6 pt-6 pb-3">
                    <h2 class="text-lg font-semibold">Bestätigungen senden</h2>
                </div>
                <div class="min-h-0 flex-1 overflow-y-auto px-6 pb-2 space-y-4">

                @if ($sendJobUuid !== null)
                    @php
                        $spGesamt = (int) ($sendProgress['total'] ?? 0);
                        $spFertig = (int) ($sendProgress['sent'] ?? 0) + (int) ($sendProgress['skipped'] ?? 0) + (int) ($sendProgress['failed'] ?? 0);
                        $spProzent = $spGesamt > 0 ? (int) min(100, round($spFertig * 100 / $spGesamt)) : 0;
                        $spFehler = (int) ($sendProgress['failed'] ?? 0);
                        $spGestartet = !empty($sendProgress['started']);
                    @endphp
                    <div wire:poll.2s="sendFortschritt" class="space-y-3">
                        @if ($sendLiefSchon)
                            <div class="rounded bg-amber-50 p-3 text-sm text-amber-900">Für diese Veranstaltung läuft bereits ein Versand. Deine Eingaben in diesem Fenster wurden nicht gespeichert und es wurde nichts zusätzlich verschickt.</div>
                        @endif
                        <div class="rounded bg-blue-50 p-3 text-sm text-blue-900">
                            @if ($spGestartet)
                                <div class="font-medium">Der Versand läuft: {{ $spFertig }} von {{ $spGesamt }}</div>
                            @else
                                <div class="font-medium">Der Versand startet gleich …</div>
                                @if (!empty($sendProgress['wartet_lange']))
                                    <div class="mt-1">Das dauert länger als üblich. Es wird nichts doppelt verschickt, der Versand beginnt, sobald er an der Reihe ist. Tut sich nach einigen Minuten nichts, gib bitte Bescheid.</div>
                                @endif
                            @endif
                            <div class="mt-2 h-2 w-full overflow-hidden rounded bg-blue-100">
                                <div class="h-2 rounded bg-blue-600" style="width: {{ $spProzent }}%"></div>
                            </div>
                            @if ($spFehler > 0)
                                <div class="mt-2 text-red-700">{{ $spFehler }} bisher fehlgeschlagen</div>
                            @endif
                        </div>
                        <div class="text-sm text-gray-500">Die Nachrichten gehen im Hintergrund raus. Du kannst das Fenster schließen, der Versand läuft weiter. Solange er läuft, kann für diese Veranstaltung kein zweiter Versand gestartet werden.</div>
                    </div>
                @elseif ($sendResult === null)
                    @php
                        $preview = $this->sendPreview;
                        $eventDays = $this->eventDays;
                    @endphp
                    @if (count($eventDays) > 1)
                        <label class="block text-sm">
                            <span class="mb-1 block font-medium text-gray-700">Tag</span>
                            <select wire:model.live="sendDay" class="w-full rounded-lg border border-gray-300 px-3 py-2 text-sm focus:border-blue-500 focus:ring-blue-500">
                                <option value="">Alle Tage</option>
                                @foreach ($eventDays as $day)
                                    @php $dayLabel = implode('.', array_reverse(explode('-', $day))); @endphp
                                    <option value="{{ $day }}">{{ $dayLabel }}</option>
                                @endforeach
                            </select>
                        </label>
                    @endif
                    <label class="block text-sm">
                        <span class="mb-1 block font-medium text-gray-700">Vorlaufzeit <span class="text-red-600">*</span></span>
                        <div class="flex items-center gap-2">
                            <input type="number" min="0" max="480" wire:model="vorlaufMinuten" placeholder="z. B. 30"
                                   class="w-28 rounded-lg border border-gray-300 px-3 py-2 text-base focus:border-blue-500 focus:ring-blue-500">
                            <span class="text-sm text-gray-600">Minuten vor Dienstbeginn</span>
                        </div>
                        <span class="mt-1 block text-xs text-gray-500">Steht in der WhatsApp und auf der Einsatz-Seite als „Bitte sei X Minuten vor Dienstbeginn vor Ort!".</span>
                    </label>
                    @error('vorlaufMinuten') <p class="text-sm text-red-600">{{ $message }}</p> @enderror

                    <label class="block text-sm">
                        <span class="mb-1 block font-medium text-gray-700">Ansprechpartner vor Ort <span class="text-gray-400">(optional)</span></span>
                        @include('recruiting::livewire.dispo.events._contact-field', ['leads' => $this->teamLeads])
                    </label>

                    {{-- Infos mitschicken (Markus 12.11.): Ticket, Ablauf, Video-Link landen
                         auf der Einsatz-Seite, BEVOR die Bestaetigung rausgeht — eine Nachricht.
                         Sheran 15.11.: Auswahl, Datei und Hinweis stehen direkt hier, kein
                         zweites Fenster mehr; „Jetzt senden“ hinterlegt sie mit. --}}
                    <div class="rounded-lg border border-gray-200 p-3 text-sm space-y-3">
                        <div class="flex items-center justify-between">
                            <div class="font-medium text-gray-700">Infos für die Crew <span class="text-gray-400">(optional)</span></div>
                            <button type="button" wire:click="infoImSendenUmschalten" class="text-xs text-blue-600 hover:underline">{{ $infoImSenden ? 'doch keine Infos' : 'Infos mitschicken' }}</button>
                        </div>
                        @if ($infoBeiBestaetigung !== null)
                            @php
                                $infoTeile = [];
                                if ($infoBeiBestaetigung['attached'] > 0) { $infoTeile[] = $infoBeiBestaetigung['attached'] . ' × Datei'; }
                                if ($infoBeiBestaetigung['noted'] > 0) { $infoTeile[] = 'Hinweis an ' . $infoBeiBestaetigung['noted'] . ' Einbuchung(en)'; }
                            @endphp
                            <p class="text-xs text-green-700">✓ Hinterlegt: {{ $infoTeile !== [] ? implode(', ', $infoTeile) : 'nichts Neues (schon vorhanden)' }}. Die Crew sieht es über den Link in der Bestätigung.</p>
                        @endif
                        @if ($infoImSenden)
                            <p class="rounded bg-blue-50 px-2 py-1.5 text-xs text-blue-900">Die Auswahl gilt <strong>nur für Datei und Hinweis</strong>. Die Bestätigung geht wie unten angezeigt an alle noch Offenen. „Jetzt senden“ hinterlegt die Infos mit.{{ $sendDay !== '' ? ' Ein Hinweis gilt für alle kommenden Tage der Person, nicht nur für den gewählten Tag.' : '' }}</p>
                            @include('recruiting::livewire.dispo.events._info-felder')
                            @php
                                // Angehakte, die mit dieser Sendung keine Bestaetigung bekommen (schon
                                // angeschrieben/bestaetigt): Infos liegen bereit, aber es geht kein Link raus.
                                $infoEmpfaenger = array_map('intval', array_column($preview['recipients'], 'employee_id'));
                                $infoOhneNachricht = collect($this->infoPreview['persons'])->where('selected', true)
                                    ->filter(fn ($p) => !in_array((int) $p['canonical'], $infoEmpfaenger, true))->count();
                            @endphp
                            @if ($infoOhneNachricht > 0)
                                <p class="rounded bg-amber-50 px-2 py-1.5 text-xs text-amber-800">{{ $infoOhneNachricht }} der Angehakten {{ $infoOhneNachricht === 1 ? 'bekommt' : 'bekommen' }} mit dieser Sendung keine Nachricht (z. B. schon angeschrieben oder bestätigt). Die Infos stehen trotzdem auf der Einsatz-Seite. Soll dazu eine WhatsApp rausgehen: Knopf „Info an Crew“ auf der Veranstaltungs-Seite.</p>
                            @endif
                        @elseif ($infoBeiBestaetigung === null)
                            <p class="text-xs text-gray-500">Dateien und Hinweise (z. B. Ticket, Ablauf, Link zum Video) für alle oder einzelne Mitarbeiter. Sie stehen dann auf der Einsatz-Seite, die die Bestätigung verlinkt. Keine zweite Nachricht.</p>
                        @endif
                    </div>

                    {{-- Kleidung-Umzug (10/2026): die Pflege ist auf die VA-Seite
                         gewandert (openDressModal). Hier bleibt nur die
                         Zusammenfassung plus der Riegel, der den Versand bedient —
                         wer nicht quittiert, kann unten nicht senden. --}}
                    @php
                        $dressSummarySend = $this->dressSummary;
                        $dressZasSend = trim((string) ($this->event->dresscode ?? ''));
                    @endphp
                    <div class="rounded-lg border border-gray-200 p-3 text-sm space-y-2">
                        <div class="flex items-center justify-between">
                            <div class="font-medium text-gray-700">Kleidung</div>
                            <button type="button" wire:click="openDressModalFromSend" class="text-xs text-blue-600 hover:underline">ändern</button>
                        </div>
                        @if ($dressSummarySend === [])
                            <p class="text-xs text-gray-500">Keine Kleidung hinterlegt</p>
                        @else
                            <div class="space-y-0.5">
                                @foreach ($dressSummarySend as $row)
                                    <div>{{ $row['label'] }} → {{ $row['paket'] }}</div>
                                @endforeach
                            </div>
                        @endif

                        @if ($dressSummarySend !== [] && $dressZasSend !== '')
                            <div class="rounded bg-amber-50 p-2">
                                <div class="text-xs font-medium text-amber-800">Bisheriger Text aus ZAS — verschwindet für alle mit Paket</div>
                                <div class="mt-1 whitespace-pre-line text-xs text-amber-900">{{ $dressZasSend }}</div>
                                <div class="mt-2 flex flex-wrap items-center gap-3">
                                    <label class="flex items-center gap-2 text-xs text-amber-900">
                                        <input type="checkbox" wire:model.live="dressAck" class="rounded border-gray-300">
                                        Gesehen — Wichtiges habe ich in den Hinweis übernommen
                                    </label>
                                    <button type="button" wire:click="copyZasToHinweis" class="rounded border border-amber-300 px-2 py-1 text-xs text-amber-900 hover:bg-amber-100">
                                        Text in den Hinweis übernehmen
                                    </button>
                                </div>
                                @error('dressAck') <p class="mt-1 text-xs text-red-600">{{ $message }}</p> @enderror
                            </div>
                        @endif
                    </div>

                    @php
                        $escDefaults = $this->dispoSettings['escalation_defaults'];
                        $escDayPart = match ($escDay) {
                            'einsatztag' => 'Einsatztag',
                            'datum'      => ($escDate !== '' ? 'am ' . \Carbon\Carbon::parse($escDate)->format('d.m.') : 'Datum'),
                            default      => 'Vortag',
                        };
                        $escSummary = $escDayPart . ' · '
                            . ($escTime1 !== '' ? ($escTime1 . ' / ' . $escTime2 . ' / ' . $escTime3) : ('Standard ' . $escDefaults[1] . ' / ' . $escDefaults[2] . ' / ' . $escDefaults[3]));
                    @endphp
                    @if ($escAngebot !== null)
                        {{-- Sheran 13.11.2026: die zuletzt von Hand gewaehlte Eskalation als
                             Angebot — ein Klick statt vier Felder, aber nie automatisch. --}}
                        <div class="flex flex-wrap items-center justify-between gap-2 rounded border border-violet-200 bg-violet-50 px-3 py-2 text-xs text-violet-900">
                            <span>Zuletzt von dir verwendet: <strong>{{ $escAngebot['label'] }}</strong></span>
                            <button type="button" wire:click="eskalationUebernehmen" class="rounded border border-violet-300 bg-white px-2 py-1 font-medium text-violet-900 hover:bg-violet-100">Für diese Veranstaltung übernehmen</button>
                        </div>
                    @endif
                    <details class="rounded border border-gray-200 p-3" @if ($errors->has('escTime1') || $escUebernommen) open @endif>
                        <summary class="cursor-pointer text-sm font-medium text-gray-700">Eskalation: {{ $escSummary }} <span class="text-xs font-normal text-blue-600">anpassen</span></summary>
                        <div class="mt-3 space-y-2">
                            @if ($escUebernommen)
                                <div class="rounded border border-violet-200 bg-violet-50 px-2 py-1.5 text-xs text-violet-900">
                                    Übernommen von deiner letzten Sendung. Sie gilt für <strong>alle noch Offenen</strong> dieser Veranstaltung, sobald du sendest oder „Nur Eskalation speichern“ drückst.
                                    <button type="button" wire:click="resetEscalation" class="ml-1 font-medium text-blue-700 hover:underline">Standard verwenden</button>
                                </div>
                            @endif
                            @include('recruiting::livewire.dispo.events._escalation-fields', ['defaults' => $escDefaults])
                            <div class="flex items-center justify-end gap-2">
                                @if ($escSaved)
                                    <span class="text-xs text-green-600">✓ Eskalation gespeichert</span>
                                @endif
                                <button type="button" wire:click="saveEscalation" class="rounded border border-gray-300 px-2.5 py-1 text-xs font-medium text-gray-700 hover:bg-gray-50">Nur Eskalation speichern</button>
                            </div>
                        </div>
                    </details>

                    <label class="flex items-center gap-2 text-sm text-gray-600">
                        <input type="checkbox" wire:model.live="includeReminders" class="rounded border-gray-300">
                        Erinnerung an bereits Angeschriebene ohne Antwort erneut senden
                    </label>
                    <label class="flex items-center gap-2 text-sm text-gray-600">
                        <input type="checkbox" wire:model.live="onlyFailed" class="rounded border-gray-300">
                        Nur nicht zugestellte erneut anschreiben <span class="text-xs text-gray-400">(z. B. nach Nummernkorrektur — übrige Unbeantwortete bleiben außen vor)</span>
                    </label>

                    {{-- Eskalation pro Sendung (Kunde 04.09.): Nachzuegler bekommen ihren
                         eigenen Plan mitgestempelt — alle anderen behalten den VA-Plan. --}}
                    <div class="rounded-lg border border-gray-200 p-3 text-sm space-y-2">
                        @php
                            $espEff = $this->escalationEffective;
                            $espLabel = match ($espEff['day']) {
                                'einsatztag' => 'am Einsatztag',
                                'datum'      => 'am ' . \Carbon\Carbon::parse($espEff['date'])->format('d.m.Y'),
                                default      => 'am Vortag',
                            };
                            $espOver = $espEff['day'] === 'datum' && (string) ($espEff['date'] ?? '') <= now()->toDateString();
                        @endphp
                        <div class="font-medium text-gray-700">Eskalation dieser Sendung</div>
                        <label class="flex items-center gap-2 text-gray-600">
                            <input type="radio" wire:model.live="escPlanMode" value="va" class="border-gray-300">
                            wie VA-Plan <span class="text-xs text-gray-400">({{ $espLabel }} · {{ $espEff['times'][1] }} / {{ $espEff['times'][2] }} / {{ $espEff['times'][3] }})</span>
                        </label>
                        @if ($espOver && $escPlanMode === 'va')
                            <div class="text-xs text-amber-600">Achtung: Der VA-Eskalationstag ist {{ (string) ($espEff['date'] ?? '') < now()->toDateString() ? 'vorbei — Empfänger dieser Sendung würden nicht mehr automatisch eskaliert' : 'heute — nur noch Stufen nach dem Versandzeitpunkt greifen für diese Empfänger' }}.</div>
                        @endif
                        <label class="flex items-center gap-2 text-gray-600">
                            <input type="radio" wire:model.live="escPlanMode" value="own" class="border-gray-300">
                            eigener Plan für diese Empfänger
                        </label>
                        @if ($escPlanMode === 'own')
                            <div class="flex flex-wrap items-center gap-2 pl-6">
                                <input type="date" wire:model="escPlanDate" class="rounded border border-gray-300 px-2 py-1 text-sm">
                                <input type="time" wire:model="escPlanT1" class="rounded border border-gray-300 px-2 py-1 text-sm" title="Stufe 1 (Erinnerung)">
                                <input type="time" wire:model="escPlanT2" class="rounded border border-gray-300 px-2 py-1 text-sm" title="Stufe 2 (letzte Frist)">
                                <input type="time" wire:model="escPlanT3" class="rounded border border-gray-300 px-2 py-1 text-sm" title="Stufe 3 (Rausnahme)">
                            </div>
                            <p class="pl-6 text-xs text-gray-400">Stufe 1 (Erinnerung) / Stufe 2 (letzte Frist) / Stufe 3 (Rausnahme + Portalsperre). Gilt nur für die Empfänger dieser Sendung.</p>
                            @error('escPlanDate')<div class="pl-6 text-xs text-red-600">{{ $message }}</div>@enderror
                        @endif
                    </div>

                    <div class="rounded bg-gray-50 p-3 text-sm space-y-1">
                        <div>Sendet an <strong>{{ count($preview['recipients']) }}</strong> Mitarbeiter.</div>
                        @if (($preview['reconfirm'] ?? 0) > 0)
                            <div class="text-amber-700">{{ $preview['reconfirm'] }} × Zeit geändert — erneute Bestätigung (gleiches Template)</div>
                        @endif
                        @php
                            $labels = ['past' => 'in der Vergangenheit', 'not_matched' => 'ohne MA-Zuordnung', 'no_phone' => 'ohne Handynummer', 'confirmed' => 'bereits bestätigt', 'declined' => 'abgesagt', 'already_sent' => 'bereits angeschrieben', 'wrong_status' => 'nicht im Status Auftrag', 'missing' => 'aus ZAS verschwunden', 'deletion_marked' => 'zur Löschung gemeldet', 'not_failed' => 'ohne Zustellfehler (Nur-Zustellfehler-Modus)'];
                        @endphp
                        @foreach ($labels as $key => $label)
                            @if (($preview['skipped'][$key] ?? 0) > 0)
                                <div class="text-gray-500">{{ $preview['skipped'][$key] }} × {{ $label }}</div>
                            @endif
                        @endforeach
                    </div>
                @else
                    @if (!empty($sendResult['message']))
                        <div class="rounded bg-red-50 p-3 text-sm text-red-800">{{ $sendResult['message'] }}</div>
                    @endif
                    <div class="rounded bg-green-50 p-3 text-sm text-green-800">{{ $sendResult['sent'] }} Nachricht(en) gesendet.</div>
                    @if (($sendResult['skipped'] ?? 0) > 0)
                        <div class="rounded bg-gray-50 p-3 text-sm text-gray-700">{{ $sendResult['skipped'] }} × ausgelassen, weil inzwischen schon angeschrieben.</div>
                    @endif
                    @if ($infoBeiBestaetigung !== null)
                        <div class="rounded bg-green-50 p-3 text-sm text-green-800">Infos hinterlegt: {{ $infoBeiBestaetigung['attached'] }} × Datei, Hinweis an {{ $infoBeiBestaetigung['noted'] }} Einbuchung(en).</div>
                    @endif
                    @if ($sendResult['failed'] !== [])
                        <div class="rounded bg-red-50 p-3 text-sm text-red-800">
                            <div class="font-medium">{{ count($sendResult['failed']) }} fehlgeschlagen:</div>
                            @foreach ($sendResult['failed'] as $failure)
                                <div>MA #{{ $failure['employee_id'] }}: {{ $failure['error'] }}</div>
                            @endforeach
                        </div>
                    @endif
                @endif
                </div>
                <div class="shrink-0 border-t border-gray-100 px-6 py-4">
                @if ($sendJobUuid !== null)
                    <div class="flex justify-end">
                        <button wire:click="$set('showSendModal', false)" class="rounded px-4 py-2 text-sm text-gray-600 hover:bg-gray-100">Schließen</button>
                    </div>
                @elseif ($sendResult === null)
                    <div class="flex justify-end gap-3">
                        <button wire:click="$set('showSendModal', false)" class="rounded px-4 py-2 text-sm text-gray-600 hover:bg-gray-100">Abbrechen</button>
                        <button wire:click="sendConfirmations"
                                wire:loading.attr="disabled" wire:target="sendConfirmations, infoUploads"
                                @if (count($preview['recipients']) === 0) disabled @endif
                                class="rounded px-4 py-2 text-sm font-medium disabled:cursor-not-allowed disabled:opacity-60 {{ count($preview['recipients']) > 0 ? 'bg-blue-600 text-white hover:bg-blue-700' : 'bg-gray-200 text-gray-400 cursor-not-allowed' }}">
                            <span wire:loading.remove wire:target="sendConfirmations">Jetzt senden</span>
                            <span wire:loading wire:target="sendConfirmations">Wird gesendet …</span>
                        </button>
                    </div>
                @else
                    <div class="flex justify-end">
                        <button wire:click="$set('showSendModal', false)" class="rounded bg-blue-600 px-4 py-2 text-sm font-medium text-white hover:bg-blue-700">Schließen</button>
                    </div>
                @endif
                </div>
            </div>
        </div>
    @endif

    @if ($showDeclineModal)
        <div class="fixed inset-0 z-50 flex items-start justify-center overflow-y-auto bg-black/40 p-4 sm:items-center" wire:click.self="$set('showDeclineModal', false)">
            <div class="w-full max-w-lg my-auto flex max-h-[calc(100dvh-2rem)] flex-col rounded-lg bg-white">
                <div class="shrink-0 px-6 pt-6 pb-3">
                    <h2 class="text-lg font-semibold">Absage erfassen</h2>
                </div>
                <div class="min-h-0 flex-1 overflow-y-auto px-6 pb-2 space-y-4">
                <p class="text-sm text-gray-500">Stoppt Eskalation und weitere Erinnerungen für die gewählten Tage.</p>

                @php $dayOpts = $this->declineDayOptions; @endphp
                @if (count($dayOpts) > 1)
                    <div class="rounded-lg border border-gray-200 p-3">
                        <div class="mb-1.5 text-sm font-medium text-gray-700">Für welche Tage?</div>
                        <div class="max-h-44 space-y-1 overflow-y-auto">
                            @foreach ($dayOpts as $opt)
                                <label class="flex items-center gap-2 text-sm text-gray-700">
                                    <input type="checkbox" wire:model="declineDays" value="{{ $opt['id'] }}" class="rounded border-gray-300">
                                    <span class="tabular-nums">{{ $opt['datum'] }}</span>
                                    <span class="text-gray-500 tabular-nums">{{ $opt['zeit'] }}</span>
                                    @if ($opt['taetigkeit'] !== '')
                                        <span class="text-gray-500">· {{ $opt['taetigkeit'] }}</span>
                                    @endif
                                </label>
                            @endforeach
                        </div>
                        <div class="mt-1 text-xs text-gray-400">Alle Tage sind vorausgewählt — abwählen, was bestehen bleiben soll.</div>
                    </div>
                @elseif (count($dayOpts) === 1)
                    <div class="rounded-lg bg-gray-50 px-3 py-2 text-sm text-gray-600">
                        Betrifft: <span class="font-medium tabular-nums">{{ $dayOpts[0]['datum'] }}</span> {{ $dayOpts[0]['zeit'] }}@if ($dayOpts[0]['taetigkeit'] !== '') · {{ $dayOpts[0]['taetigkeit'] }}@endif
                    </div>
                @endif

                <div class="flex items-center gap-4 text-sm">
                    <label class="flex items-center gap-2"><input type="radio" wire:model="declineReason" value="abgesagt" class="border-gray-300"> abgesagt</label>
                    <label class="flex items-center gap-2"><input type="radio" wire:model="declineReason" value="krank" class="border-gray-300"> krank gemeldet</label>
                </div>

                <textarea wire:model="declineNote" rows="3" placeholder="Kommentar (z. B. für HR: krank bis Freitag, AU angekündigt)"
                          class="w-full rounded-lg border border-gray-300 px-3 py-2 text-sm focus:border-blue-500 focus:ring-blue-500"></textarea>

                <label class="flex items-center gap-2 text-sm text-gray-700">
                    <input type="checkbox" wire:model="declineLock" class="rounded border-gray-300">
                    MA-Portal sperren
                </label>
                <label class="flex items-center gap-2 text-sm text-gray-700">
                    <input type="checkbox" wire:model="declineHr" class="rounded border-gray-300">
                    An HR-Schreibtisch übergeben (zur Bearbeitung durch HR)
                </label>

                @error('declineReason')<div class="text-sm text-red-600">{{ $message }}</div>@enderror
                @error('declineNote')<div class="text-sm text-red-600">{{ $message }}</div>@enderror
                </div>
                <div class="shrink-0 border-t border-gray-100 px-6 py-4">
                <div class="flex justify-end gap-2">
                    <button type="button" wire:click="$set('showDeclineModal', false)" class="rounded-lg px-4 py-2 text-sm text-gray-600 hover:bg-gray-100">Abbrechen</button>
                    <button type="button" wire:click="saveDecline" wire:loading.attr="disabled" class="rounded-lg bg-red-600 px-4 py-2 text-sm font-medium text-white hover:bg-red-700">Absage speichern</button>
                </div>
                </div>
            </div>
        </div>
    @endif

    {{-- Hinweise aufraeumen (Kunde 25.09.): gruppiert nach Wortlaut. Einzelfaelle
         stehen als eigene Zeile mit Namen unten — sie koennen von einer
         Sammelaktion gar nicht getroffen werden. Hier wird nichts versendet. --}}
    @if ($showNotesModal)
        @php
            $variants = $this->noteVariants;
            $variantPersons = $this->noteVariantPersonTotal;
        @endphp
        <div class="fixed inset-0 z-50 flex items-start justify-center overflow-y-auto bg-black/40 p-4" wire:click.self="closeNotesModal">
            <div class="my-8 w-full max-w-3xl space-y-4 rounded-lg bg-white p-6">
                <div class="flex items-start justify-between gap-4">
                    <div>
                        <h2 class="text-lg font-semibold">Hinweise dieser Veranstaltung</h2>
                        <p class="text-sm text-gray-500">
                            {{ count($variants) }} {{ count($variants) === 1 ? 'Fassung' : 'Fassungen' }} · {{ $variantPersons }} {{ $variantPersons === 1 ? 'Person' : 'Personen' }}
                            — hier wird nichts versendet. Die Crew sieht die Änderung auf ihrer Einsatz-Seite.
                        </p>
                    </div>
                    <button type="button" wire:click="closeNotesModal" class="shrink-0 text-gray-400 hover:text-gray-600" title="Schließen">✕</button>
                </div>

                <div class="divide-y divide-gray-100 rounded-lg border border-gray-200">
                    @forelse ($variants as $variant)
                        <div class="space-y-2 p-4">
                            <div class="flex flex-wrap items-center gap-2 text-xs text-gray-500">
                                @if ($variant['count'] === 1)
                                    <span class="font-semibold text-gray-800">{{ $variant['persons'][0] }}</span>
                                    <span class="rounded bg-amber-50 px-1.5 py-0.5 font-medium text-amber-700">individuell</span>
                                @else
                                    <span class="font-semibold text-gray-800">{{ $variant['count'] }} Personen</span>
                                @endif
                                @if ($variant['inactive'] === $variant['count'])
                                    <span class="rounded bg-gray-100 px-1.5 py-0.5 font-medium text-gray-500" title="Aus der Disposition genommen (verschwunden oder zur Löschung gemeldet). Der Hinweis käme zurück, sobald ZAS die Zeile wieder liefert.">nicht mehr eingebucht</span>
                                @elseif ($variant['inactive'] > 0)
                                    <span class="rounded bg-gray-100 px-1.5 py-0.5 font-medium text-gray-500" title="Aus der Disposition genommen (verschwunden oder zur Löschung gemeldet).">{{ $variant['inactive'] }} nicht mehr eingebucht</span>
                                @endif
                                @if ($variant['days'] !== [])
                                    <span class="tabular-nums">· {{ count($variant['days']) > 4 ? implode(', ', array_slice($variant['days'], 0, 4)) . ' +' . (count($variant['days']) - 4) : implode(', ', $variant['days']) }}</span>
                                @endif
                                @if ($variant['updated_at'])
                                    <span class="tabular-nums">· {{ $variant['updated_at'] }}</span>
                                @endif
                                @if ($variant['count'] > 1)
                                    <span x-data="{ open: false }" class="ml-auto">
                                        <button type="button" x-on:click="open = !open" class="text-blue-600 hover:underline">
                                            <span x-text="open ? '▾ Namen verbergen' : '▸ Namen zeigen'">▸ Namen zeigen</span>
                                        </button>
                                        <div x-show="open" x-cloak class="mt-1 max-h-32 overflow-y-auto text-right text-gray-500">
                                            {{ implode(', ', $variant['persons']) }}
                                        </div>
                                    </span>
                                @endif
                            </div>

                            @if ($variant['shared_persons'] > 0)
                                <div class="text-xs text-amber-700">
                                    {{ $variant['shared_persons'] === 1 ? 'Eine dieser Personen hat' : $variant['shared_persons'] . ' dieser Personen haben' }} an anderen Tagen einen anderen Hinweis — hier wird nur dieser Tag geändert.
                                </div>
                            @endif
                            @if ($noteVariantKey === $variant['key'])
                                <textarea wire:model="noteVariantDraft" rows="8"
                                          class="w-full rounded-lg border border-gray-300 px-3 py-2 text-sm focus:border-blue-500 focus:ring-blue-500"></textarea>
                                <label class="flex items-center gap-2 text-xs text-gray-600">
                                    <input type="checkbox" wire:model="noteVariantSilent" class="rounded border-gray-300">
                                    still korrigieren (nicht als neuen Hinweis markieren)
                                </label>
                                <div class="flex justify-end gap-3">
                                    <button type="button" wire:click="cancelNoteVariantEdit" class="rounded px-3 py-1.5 text-sm text-gray-600 hover:bg-gray-100">Abbrechen</button>
                                    <button type="button" wire:click="saveNoteVariant" class="rounded bg-blue-600 px-3 py-1.5 text-sm font-medium text-white hover:bg-blue-700">Speichern</button>
                                </div>
                            @else
                                <div class="max-h-24 overflow-y-auto whitespace-pre-line rounded bg-gray-50 px-3 py-2 text-sm text-gray-700">{{ $variant['text'] }}</div>
                                <div class="flex justify-end gap-3">
                                    <button type="button" wire:click="editNoteVariant('{{ $variant['key'] }}')" class="text-sm font-medium text-blue-600 hover:underline">Bearbeiten</button>
                                    <button type="button" wire:click="removeNoteVariant('{{ $variant['key'] }}')"
                                            wire:confirm="Hinweis bei {{ $variant['count'] }} {{ $variant['count'] === 1 ? 'Person' : 'Personen' }} entfernen?"
                                            class="text-sm font-medium text-red-600 hover:underline">Entfernen</button>
                                </div>
                            @endif
                        </div>
                    @empty
                        <div class="px-4 py-8 text-center text-sm text-gray-500">Keine Hinweise hinterlegt.</div>
                    @endforelse
                </div>

                <div class="flex justify-end">
                    <button type="button" wire:click="closeNotesModal" class="rounded px-4 py-2 text-sm text-gray-600 hover:bg-gray-100">Fertig</button>
                </div>
            </div>
        </div>
    @endif

    @if ($showZeitModal)
        @include('recruiting::livewire.dispo.events._zeit-fenster')
    @endif

    @if ($showNoteModal)
        <div class="fixed inset-0 z-50 flex items-start justify-center overflow-y-auto bg-black/40 p-4 sm:items-center" wire:click.self="closeNoteModal">
            <div class="w-full max-w-lg my-auto flex max-h-[calc(100dvh-2rem)] flex-col rounded-lg bg-white">
                <div class="shrink-0 px-6 pt-6 pb-3">
                    <h2 class="text-lg font-semibold">Hinweis für {{ $noteEmployeeName !== '' ? $noteEmployeeName : 'diesen Mitarbeiter' }}</h2>
                </div>
                <div class="min-h-0 flex-1 overflow-y-auto px-6 pb-2 space-y-4">
                <p class="text-sm text-gray-500">Erscheint auf der Einsatz-Seite dieses Mitarbeiters unter „Hinweis für dich" — für alle Tage dieser Veranstaltung.</p>

                <textarea wire:model="noteDraft" rows="5" placeholder="z. B. Bitte am Nebeneingang melden, Türcode 1234"
                          class="w-full rounded-lg border border-gray-300 px-3 py-2 text-sm focus:border-blue-500 focus:ring-blue-500"></textarea>
                </div>
                <div class="shrink-0 border-t border-gray-100 px-6 py-4">
                <div class="flex justify-end gap-3">
                    <button wire:click="closeNoteModal" class="rounded px-4 py-2 text-sm text-gray-600 hover:bg-gray-100">Abbrechen</button>
                    <button wire:click="saveNoteFromModal" class="rounded bg-blue-600 px-4 py-2 text-sm font-medium text-white hover:bg-blue-700">Speichern</button>
                </div>
                </div>
            </div>
        </div>
    @endif

    @if ($showAttachmentModal)
        <div class="fixed inset-0 z-50 flex items-start justify-center overflow-y-auto bg-black/40 p-4 sm:items-center" wire:click.self="closeAttachmentModal">
            <div class="w-full max-w-lg my-auto flex max-h-[calc(100dvh-2rem)] flex-col rounded-lg bg-white">
                <div class="shrink-0 px-6 pt-6 pb-3">
                    <h2 class="text-lg font-semibold">Anhänge für {{ $attachmentEmployeeName !== '' ? $attachmentEmployeeName : 'diesen Mitarbeiter' }}</h2>
                </div>
                <div class="min-h-0 flex-1 overflow-y-auto px-6 pb-2 space-y-4">
                <p class="text-sm text-gray-500">PDF, JPG oder PNG, max. 10 MB — der Mitarbeiter öffnet sie über seine Einsatz-Seite, für alle Tage dieser Veranstaltung. Hochladen fügt hinzu; gelöscht wird gezielt je Datei.</p>

                @php $modalAtts = $attachmentEmployeeId !== null ? ($this->attachmentsByEmployee[$attachmentEmployeeId] ?? []) : []; @endphp
                @if ($modalAtts !== [])
                    <div class="divide-y divide-gray-100 rounded-lg border border-gray-200">
                        @foreach ($modalAtts as $att)
                            <div class="flex items-center gap-2 px-3 py-2 text-sm">
                                <a href="{{ route('recruiting.dispo.attachments.download', ['uuid' => $att->uuid]) }}" target="_blank" rel="noopener"
                                   class="min-w-0 flex-1 truncate text-blue-600 hover:underline" title="{{ $att->original_filename }}">📎 {{ $att->original_filename }}</a>
                                <span class="shrink-0 text-xs text-gray-400">{{ $att->created_at?->format('d.m. H:i') }}</span>
                                <button type="button" wire:click="removeAttachment({{ $att->id }})" wire:confirm="Anhang „{{ $att->original_filename }}" entfernen?"
                                        class="shrink-0 text-gray-400 hover:text-red-600" title="Entfernen">✕</button>
                            </div>
                        @endforeach
                    </div>
                @endif

                <div x-data="{ drag: false }"
                     x-on:dragover.prevent="drag = true" x-on:dragleave.prevent="drag = false"
                     x-on:drop.prevent="drag = false; $refs.attIn.files = $event.dataTransfer.files; $refs.attIn.dispatchEvent(new Event('change'))"
                     :class="drag ? 'border-blue-400 bg-blue-50/60' : 'border-gray-300'"
                     class="rounded-lg border-2 border-dashed p-3">
                    <input type="file" multiple x-ref="attIn" wire:model="attachmentUploads" accept=".pdf,.jpg,.jpeg,.png"
                           class="block w-full text-sm text-gray-600 file:mr-3 file:cursor-pointer file:rounded-lg file:border-0 file:bg-blue-50 file:px-3 file:py-1.5 file:text-sm file:font-semibold file:text-blue-700 hover:file:bg-blue-100">
                    <div class="mt-1 text-xs text-gray-400">… oder Dateien hierher ziehen — mehrere auf einmal möglich.</div>
                </div>
                <div wire:loading wire:target="attachmentUploads" class="text-xs text-gray-500">Wird hochgeladen …</div>
                @if ($attachmentUploads !== [])
                    <div class="text-xs text-gray-500">{{ count($attachmentUploads) }} Datei(en) ausgewählt</div>
                @endif
                @error('attachmentUploads') <p class="text-sm text-red-600">{{ $message }}</p> @enderror
                @error('attachmentUploads.*') <p class="text-sm text-red-600">{{ $message }}</p> @enderror
                </div>
                <div class="shrink-0 border-t border-gray-100 px-6 py-4">
                <div class="flex justify-end gap-3">
                    <button wire:click="closeAttachmentModal" class="rounded px-4 py-2 text-sm text-gray-600 hover:bg-gray-100">Abbrechen</button>
                    <button wire:click="saveAttachment" wire:loading.attr="disabled" class="rounded bg-blue-600 px-4 py-2 text-sm font-medium text-white hover:bg-blue-700 disabled:opacity-60">Hinzufügen</button>
                </div>
                </div>
            </div>
        </div>
    @endif
    @if ($showDokumentModal)
        @php
            $dokKategorien = \Platform\Recruiting\Support\DokumentKategorie::labelsFuerDatei();
            $dokAktionen = \Platform\Recruiting\Support\DokumentKategorie::aktionen();
            $dokAnzahl = count($this->eingebuchteIds);
        @endphp
        <div class="fixed inset-0 z-50 flex items-start justify-center overflow-y-auto bg-black/40 p-4 sm:items-center" wire:click.self="closeDokumentModal">
            <div class="w-full max-w-lg my-auto flex max-h-[calc(100dvh-2rem)] flex-col rounded-lg bg-white">
                <div class="shrink-0 px-6 pt-6 pb-3">
                    <h2 class="text-lg font-semibold">Dokument an {{ $dokAnzahl }} Eingebuchte</h2>
                </div>
                <div class="min-h-0 flex-1 overflow-y-auto px-6 pb-2 space-y-4">
                    <p class="text-sm text-gray-500">Geht an alle, die laut Dispo im Status Auftrag sind — einmalig jetzt. Nachrücker legst du über die Akte oder die Dokumente-Seite nach. Wer noch im alten Portal ist, bekommt keine WhatsApp, sieht das Dokument aber nach der Umstellung.</p>
                    <label class="block text-sm">
                        <span class="text-xs font-medium text-gray-500">PDF bis 12 MB</span>
                        <input type="file" accept=".pdf" wire:model="dokDatei" class="mt-1 block w-full text-sm text-gray-600 file:mr-3 file:cursor-pointer file:rounded-lg file:border-0 file:bg-blue-50 file:px-3 file:py-1.5 file:text-sm file:font-semibold file:text-blue-700 hover:file:bg-blue-100">
                    </label>
                    <div wire:loading wire:target="dokDatei" class="text-xs text-gray-500">Wird hochgeladen …</div>
                    @error('dokDatei') <p class="text-sm text-red-600">{{ $message }}</p> @enderror
                    <label class="block text-sm">
                        <span class="text-xs font-medium text-gray-500">Titel</span>
                        <input type="text" wire:model="dokTitel" class="mt-1 w-full rounded border border-gray-300 px-3 py-1.5 text-sm">
                    </label>
                    <div class="grid grid-cols-2 gap-3">
                        <label class="block text-sm">
                            <span class="text-xs font-medium text-gray-500">Kategorie</span>
                            <select wire:model.live="dokKategorie" class="mt-1 w-full rounded border border-gray-300 px-3 py-1.5 text-sm bg-white">
                                @foreach ($dokKategorien as $code => $label)
                                    <option value="{{ $code }}">{{ $label }}</option>
                                @endforeach
                            </select>
                        </label>
                        <label class="block text-sm">
                            <span class="text-xs font-medium text-gray-500">Der Mitarbeiter soll</span>
                            <select wire:model="dokAktion" class="mt-1 w-full rounded border border-gray-300 px-3 py-1.5 text-sm bg-white">
                                @foreach ($dokAktionen as $code => $label)
                                    <option value="{{ $code }}">{{ $label }}</option>
                                @endforeach
                            </select>
                        </label>
                    </div>
                    {{-- Haken "WhatsApp-Hinweis senden", vorausgewaehlt; aus = notify_mode none. --}}
                    <label class="flex items-center gap-2 text-sm cursor-pointer">
                        <input type="checkbox" wire:model="dokWhatsApp">
                        WhatsApp-Hinweis senden
                    </label>
                    <p class="text-xs text-gray-500">Ohne Haken geht keine WhatsApp raus. Wer im Portal Benachrichtigungen eingeschaltet hat, bekommt dort trotzdem einen kurzen Hinweis.</p>
                </div>
                <div class="shrink-0 border-t border-gray-100 px-6 py-4">
                    <div class="flex justify-end gap-3">
                        <button wire:click="closeDokumentModal" class="rounded px-4 py-2 text-sm text-gray-600 hover:bg-gray-100">Abbrechen</button>
                        <button wire:click="dokumentBereitstellen" wire:loading.attr="disabled" wire:target="dokumentBereitstellen,dokDatei" class="rounded bg-blue-600 px-4 py-2 text-sm font-medium text-white hover:bg-blue-700 disabled:opacity-60">An {{ $dokAnzahl }} Personen bereitstellen</button>
                    </div>
                </div>
            </div>
        </div>
    @endif

    @if ($showContactModal)
        <div class="fixed inset-0 z-50 flex items-start justify-center overflow-y-auto bg-black/40 p-4 sm:items-center" wire:click.self="$set('showContactModal', false)">
            <div class="w-full max-w-lg my-auto flex max-h-[calc(100dvh-2rem)] flex-col rounded-lg bg-white">
                <div class="shrink-0 px-6 pt-6 pb-3">
                    <h2 class="text-lg font-semibold">Ansprechpartner vor Ort</h2>
                </div>
                <div class="min-h-0 flex-1 overflow-y-auto px-6 pb-2 space-y-4">
                <p class="text-sm text-gray-500">Gilt für alle Einsatztage dieser Veranstaltung und erscheint sofort auf der Einsatz-Seite — kein Neu-Senden nötig.</p>
                <label class="block text-sm">
                    @include('recruiting::livewire.dispo.events._contact-field', ['leads' => $this->teamLeads])
                </label>
                </div>
                <div class="shrink-0 border-t border-gray-100 px-6 py-4">
                <div class="flex justify-end gap-3">
                    <button wire:click="$set('showContactModal', false)" class="rounded px-4 py-2 text-sm text-gray-600 hover:bg-gray-100">Abbrechen</button>
                    <button wire:click="saveContact" class="rounded bg-blue-600 px-4 py-2 text-sm font-medium text-white hover:bg-blue-700">Speichern</button>
                </div>
                </div>
            </div>
        </div>
    @endif

    {{-- Kleidung-Umzug (10/2026): eigenes Fenster, Muster Ansprechpartner-Modal
         oben. Die Kleidung ist eine Eigenschaft der Veranstaltung, nicht eines
         Versands — hier bleibt sie auch bei einer durchbestaetigten VA erreichbar. --}}
    @if ($showDressModal)
        <div class="fixed inset-0 z-50 flex items-start justify-center overflow-y-auto bg-black/40 p-4 sm:items-center" wire:click.self="closeDressModal">
            <div class="w-full max-w-lg my-auto flex max-h-[calc(100dvh-2rem)] flex-col rounded-lg bg-white">
                <div class="shrink-0 px-6 pt-6 pb-3">
                    <h2 class="text-lg font-semibold">Kleidung</h2>
                </div>
                <div class="min-h-0 flex-1 overflow-y-auto px-6 pb-2 space-y-4">
                @include('recruiting::livewire.dispo.events._dress-fields')
                </div>
                <div class="shrink-0 border-t border-gray-100 px-6 py-4">
                {{-- Rueckweg (Kunde-Wunsch): kam das Fenster ueber "aendern" aus
                     dem Sende-Fenster (dressFromSend), fuehren die Knoepfe
                     dorthin zurueck statt alles zu schliessen. --}}
                @if ($dressFromSend)
                    <div class="flex justify-end gap-3">
                        <button type="button" wire:click="closeDressModal" class="rounded px-4 py-2 text-sm text-gray-600 hover:bg-gray-100">Abbrechen</button>
                        <button type="button" wire:click="saveDressAndReturn"
                                wire:loading.attr="disabled" wire:target="saveDressAndReturn"
                                class="rounded bg-blue-600 px-4 py-2 text-sm font-medium text-white hover:bg-blue-700">Speichern und zurück</button>
                    </div>
                @else
                    <div class="flex items-center justify-end gap-2">
                        @if ($dressSaved)
                            <span class="text-xs text-green-600">✓ Kleidung gespeichert</span>
                        @endif
                        <button type="button" wire:click="saveDress"
                                wire:loading.attr="disabled" wire:target="saveDress"
                                class="rounded border border-gray-300 px-2.5 py-1 text-xs font-medium text-gray-700 hover:bg-gray-50">Nur Kleidung speichern</button>
                        <button type="button" wire:click="closeDressModal" class="rounded px-4 py-2 text-sm text-gray-600 hover:bg-gray-100">Schließen</button>
                    </div>
                @endif
                </div>
            </div>
        </div>
    @endif

    {{-- "Info an Crew" (Kunde 03.09.): Anhang/Hinweis gefiltert nach Qualifikation
         an viele MA auf einmal + Info-WhatsApp mit Link auf die Einsatz-Seite. --}}
    @if ($showInfoModal)
        <div class="fixed inset-0 z-50 flex items-start justify-center overflow-y-auto bg-black/40 p-4 sm:items-center" wire:click.self="closeInfoModal">
            <div class="w-full max-w-lg my-auto flex max-h-[calc(100dvh-2rem)] flex-col rounded-lg bg-white">
                <div class="shrink-0 px-6 pt-6 pb-3">
                    <h2 class="text-lg font-semibold">Info an Crew</h2>
                </div>
                <div class="min-h-0 flex-1 overflow-y-auto px-6 pb-2 space-y-4">

                @if ($infoResult === null)
                    @php $infoPrev = $this->infoPreview; @endphp

                    @include('recruiting::livewire.dispo.events._info-felder')

                    <label class="flex items-center gap-2 text-sm text-gray-700">
                        <input type="checkbox" wire:model.live="infoSendWhatsApp" class="rounded border-gray-300">
                        WhatsApp „Neue Infos" mitschicken
                    </label>

                    @php
                        $infoSelected = collect($infoPrev['persons'])->where('selected', true);
                        $infoSelNoPhone = $infoSelected->whereNull('phone')->count();
                        $infoWaOn = (bool) $infoSendWhatsApp;
                    @endphp
                    <div class="rounded bg-gray-50 p-3 text-sm space-y-1">
                        @if ($infoWaOn)
                            @php $infoMitNummer = max(0, $infoSelected->count() - $infoSelNoPhone); @endphp
                            <div>Geht an <strong>{{ $infoSelected->count() }}</strong> von {{ count($infoPrev['persons']) }} Mitarbeitern; <strong>{{ $infoMitNummer }}</strong> {{ $infoMitNummer === 1 ? 'bekommt' : 'bekommen' }} die WhatsApp „Neue Infos" mit Link auf die Einsatz-Seite.</div>
                            @if ($infoSelNoPhone > 0)
                                <div class="text-gray-500">{{ $infoSelNoPhone }} × ohne Handynummer (bekommen Anhang/Hinweis, aber keine WhatsApp)</div>
                            @endif
                        @else
                            <div>Wird <strong>{{ $infoSelected->count() }}</strong> von {{ count($infoPrev['persons']) }} Mitarbeitern zugewiesen — <span class="font-medium">ohne WhatsApp</span>. Die Infos stehen auf der Einsatz-Seite, sobald der Link rausgeht (z. B. mit der Bestätigung). Wer den Einsatz schon sieht und im Portal Benachrichtigungen eingeschaltet hat, bekommt dort einen kurzen Hinweis.</div>
                        @endif
                    </div>
                @else
                    <div class="rounded bg-green-50 p-3 text-sm text-green-800">
                        @if ($infoResult['sent'] > 0)
                            {{ $infoResult['sent'] }} WhatsApp(s) gesendet
                        @else
                            Zugewiesen (ohne WhatsApp)
                        @endif
                        @if ($infoResult['attached'] > 0)
                            · {{ $infoResult['attached'] }} × Datei angehängt
                        @endif
                        @if ($infoResult['noted'] > 0)
                            · {{ $infoResult['noted'] }} Einbuchung(en) mit neuem Hinweis
                        @endif
                    </div>
                    @if ($infoResult['no_phone'] > 0)
                        <div class="rounded bg-amber-50 p-3 text-sm text-amber-800">{{ $infoResult['no_phone'] }} Person(en) ohne Handynummer — Infos liegen auf der Einsatz-Seite, aber keine WhatsApp.</div>
                    @endif
                    @if ($infoResult['failed'] !== [])
                        <div class="rounded bg-red-50 p-3 text-sm text-red-800">
                            <div class="font-medium">{{ count($infoResult['failed']) }} nicht zugestellt:</div>
                            @foreach ($infoResult['failed'] as $failure)
                                <div>MA #{{ $failure['employee_id'] }}: {{ $failure['error'] }}</div>
                            @endforeach
                        </div>
                    @endif
                @endif
                </div>
                <div class="shrink-0 border-t border-gray-100 px-6 py-4">
                @if ($infoResult === null)
                    <div class="flex justify-end gap-3">
                        <button wire:click="closeInfoModal" class="rounded px-4 py-2 text-sm text-gray-600 hover:bg-gray-100">Abbrechen</button>
                        <button wire:click="sendCrewInfo"
                                wire:loading.attr="disabled" wire:target="sendCrewInfo, infoUploads"
                                @if ($infoSelected->count() === 0) disabled @endif
                                class="rounded px-4 py-2 text-sm font-medium disabled:cursor-not-allowed disabled:opacity-60 {{ $infoSelected->count() > 0 ? 'bg-blue-600 text-white hover:bg-blue-700' : 'bg-gray-200 text-gray-400' }}">
                            <span wire:loading.remove wire:target="sendCrewInfo">{{ $infoWaOn ? 'Info senden' : 'Zuweisen' }}</span>
                            <span wire:loading wire:target="sendCrewInfo">{{ $infoWaOn ? 'Wird gesendet …' : 'Wird zugewiesen …' }}</span>
                        </button>
                    </div>
                @else
                    <div class="flex justify-end">
                        <button wire:click="closeInfoModal" class="rounded bg-blue-600 px-4 py-2 text-sm font-medium text-white hover:bg-blue-700">Schließen</button>
                    </div>
                @endif
                </div>
            </div>
        </div>
    @endif

    {{-- Crew-Modal (Kunde 02.09.): abgespecktes Personal-Kaertchen — Selfie, Sterne,
         bestaetigte Einsaetze, Qualifikationen. Mobil als Bottom-Sheet. --}}
    @if ($crewEmployeeId !== null)
        @php $crew = $this->crewCard; @endphp
        <div class="fixed inset-0 z-50 flex items-end justify-center bg-black/40 p-0 sm:items-center sm:p-4" wire:click.self="closeCrew"
             x-data="{ zoom: false }">
            <div class="flex w-full max-h-[calc(100dvh-2rem)] flex-col rounded-t-2xl bg-white sm:max-w-lg sm:rounded-2xl" wire:key="crew-{{ $crewEmployeeId }}">
            <div class="min-h-0 flex-1 overflow-y-auto p-6 sm:p-7">
                @if ($crew === null)
                    <div class="text-sm text-gray-500">Keine Daten gefunden.</div>
                @else
                    <div class="flex items-start gap-4 sm:gap-5">
                        @if ($crew['selfie_url'])
                            {{-- Tipp aufs Foto vergroessert (Teamleiter muss das Gesicht zuordnen koennen). --}}
                            <button type="button" x-on:click="zoom = true" class="group relative shrink-0" title="Foto vergrößern">
                                <img src="{{ $crew['selfie_url'] }}" alt="Foto von {{ $crew['name'] }}"
                                     class="h-28 w-28 rounded-2xl border border-gray-200 object-cover sm:h-32 sm:w-32">
                                <span class="absolute bottom-1 right-1 grid h-6 w-6 place-items-center rounded-full bg-black/50 text-xs text-white">⤢</span>
                            </button>
                        @else
                            <div class="grid h-28 w-28 shrink-0 place-items-center rounded-2xl bg-gray-100 text-3xl font-bold text-gray-400 sm:h-32 sm:w-32">
                                {{ mb_strtoupper(mb_substr($crew['name'], 0, 1)) }}
                            </div>
                        @endif
                        <div class="min-w-0 flex-1">
                            <div class="text-xl font-semibold leading-tight text-gray-900">{{ $crew['name'] }}</div>
                            @if ($crew['pnrs'] !== [])
                                <div class="mt-1 flex flex-wrap gap-1">
                                    @foreach ($crew['pnrs'] as $pnr)
                                        <span class="rounded bg-gray-100 px-1.5 py-0.5 text-[10.5px] font-semibold text-gray-600 tabular-nums">{{ $pnr }}</span>
                                    @endforeach
                                </div>
                            @endif

                        </div>
                        <button type="button" wire:click="closeCrew" class="grid h-9 w-9 shrink-0 place-items-center rounded-lg bg-gray-100 text-gray-600" aria-label="Schließen">✕</button>
                    </div>

                    <div class="mt-5 rounded-xl bg-gray-50 px-4 py-3.5">
                        <span class="text-3xl font-bold tabular-nums text-gray-900">{{ $crew['confirmed_past'] }}</span>
                        <span class="ml-1.5 text-sm text-gray-600">bestätigte {{ $crew['confirmed_past'] === 1 ? 'Einsatz' : 'Einsätze' }} bisher</span>
                    </div>

                    <div class="mt-4">
                        <div class="text-[10.5px] font-bold uppercase tracking-wider text-gray-400">Bewertung</div>
                        @if ($crew['ratings'] !== [])
                            <div class="mt-1.5 space-y-1.5">
                                @foreach ($crew['ratings'] as $ratingLabel => $ratingValue)
                                    <div class="flex items-center justify-between gap-3">
                                        <span class="text-sm text-gray-700">{{ $ratingLabel }}</span>
                                        <span class="shrink-0 text-base leading-none tracking-wide"><span class="text-amber-400">{{ str_repeat('★', $ratingValue) }}</span><span class="text-gray-300">{{ str_repeat('★', 5 - $ratingValue) }}</span></span>
                                    </div>
                                @endforeach
                            </div>
                        @else
                            <div class="mt-1 text-sm text-gray-400">noch keine Bewertung</div>
                        @endif
                    </div>

                    @php
                        $quals = $crew['qualifications'];
                        $qualsSichtbar = array_slice($quals, 0, 10);
                        $qualsRest = array_slice($quals, 10);
                    @endphp
                    <div class="mt-4" x-data="{ alleQuals: false }">
                        <div class="flex flex-wrap items-baseline gap-x-2">
                            <span class="text-[10.5px] font-bold uppercase tracking-wider text-gray-400">Qualifikationen</span>
                            @if ($crew['qualifications_synced_at'])
                                <span class="text-[10.5px] text-gray-400">aus ZAS · Stand {{ $crew['qualifications_synced_at'] }}</span>
                            @endif
                        </div>
                        @if ($quals !== [])
                            <div class="mt-1.5 flex flex-wrap gap-1.5">
                                @foreach ($qualsSichtbar as $qual)
                                    <span class="rounded-lg border border-gray-200 bg-white px-2.5 py-1.5 text-sm font-medium text-gray-700">{{ $qual }}</span>
                                @endforeach
                                @if ($qualsRest !== [])
                                    {{-- style statt x-cloak: im Projekt ist keine [x-cloak]-CSS-Regel
                                         definiert (vgl. interview-schedule/index.blade.php) — sonst blitzen alle Chips beim Oeffnen auf --}}
                                    @foreach ($qualsRest as $qual)
                                        <span x-show="alleQuals" style="display: none;" class="rounded-lg border border-gray-200 bg-white px-2.5 py-1.5 text-sm font-medium text-gray-700">{{ $qual }}</span>
                                    @endforeach
                                    <button type="button" x-on:click="alleQuals = !alleQuals"
                                            class="rounded-lg bg-gray-100 px-2.5 py-1.5 text-sm font-medium text-gray-600 hover:bg-gray-200">
                                        <span x-show="!alleQuals">+{{ count($qualsRest) }} weitere</span>
                                        <span x-show="alleQuals" style="display: none;">weniger anzeigen</span>
                                    </button>
                                @endif
                            </div>
                        @else
                            <div class="mt-1 text-sm text-gray-400">Noch keine aus ZAS — bei neu angelegten Mitarbeitern ist das normal.</div>
                        @endif
                    </div>
                @endif
            </div>
            </div>

            {{-- Vollbild-Zoom des Selfies (Alpine, kein Server-Roundtrip). --}}
            @if ($crew !== null && $crew['selfie_full_url'])
                <div x-show="zoom" x-on:click="zoom = false" style="display: none;"
                     class="fixed inset-0 z-[60] flex items-center justify-center bg-black/80 p-4">
                    <img src="{{ $crew['selfie_full_url'] }}" alt="Foto von {{ $crew['name'] }}"
                         class="max-h-[90vh] max-w-full rounded-xl object-contain">
                    <button type="button" x-on:click.stop="zoom = false" class="absolute right-4 top-4 grid h-10 w-10 place-items-center rounded-full bg-white/20 text-xl text-white" aria-label="Schließen">✕</button>
                </div>
            @endif
        </div>
    @endif

    @php $chat = $chatEmployeeId !== null ? $this->chat : null; @endphp
    @if ($chatEmployeeId !== null)
        <div class="fixed inset-0 z-40 bg-black/30 lg:hidden" wire:click="closeChat"></div>
        <aside class="fixed inset-y-0 right-0 z-50 flex w-full flex-col bg-gray-50 shadow-xl lg:w-[28rem]" wire:key="chat-{{ $chatEmployeeId }}">
            @if ($chat === null)
                <div class="p-4 text-sm text-gray-500">Kein Thread gefunden. <button type="button" wire:click="closeChat" class="text-blue-600 underline">Schließen</button></div>
            @else
                @php
                    $w = $chat['window'];
                    $wcClass = $w['state'] === 'open' ? 'bg-green-50 text-green-700' : ($w['state'] === 'closed' ? 'bg-amber-50 text-amber-700' : 'bg-gray-100 text-gray-500');
                    $wcText = $w['state'] === 'open' ? ('offen · ' . $w['left']) : ($w['state'] === 'closed' ? 'Fenster abgelaufen' : 'noch keine Antwort');
                @endphp
                <div class="flex items-center gap-3 border-b border-gray-200 bg-white px-4 py-3">
                    <div class="min-w-0 flex-1">
                        <div class="flex flex-wrap items-center gap-2 text-[15px] font-semibold">
                            <span class="truncate">{{ $chat['name'] }}</span>
                            @foreach ($chat['pnrs'] as $pnr)
                                <span class="rounded bg-gray-100 px-1.5 py-0.5 text-[10.5px] font-semibold text-gray-600 tabular-nums">{{ $pnr }}</span>
                            @endforeach
                            <span class="rounded px-1.5 py-0.5 text-[10.5px] font-semibold {{ $wcClass }}">{{ $wcText }}</span>
                        </div>
                        <div class="flex items-center gap-2 text-xs text-gray-500 tabular-nums">
                            {{ $chat['phone'] }}
                            @if ($chat['portal_url'] && !$eventOnly)
                                <a href="{{ $chat['portal_url'] }}" target="_blank" rel="noopener" class="font-semibold text-blue-700 hover:underline" title="Persönlicher Link des Mitarbeiters — nicht weitergeben.">Was der MA sieht ↗</a>
                            @endif
                            @if (!$eventOnly && $chatEmployeeId)
                                <a href="{{ route('recruiting.employees.show', ['employee' => $chatEmployeeId]) }}" class="font-semibold text-blue-700 hover:underline" title="Mitarbeiter-Akte öffnen">MA-Akte ↗</a>
                            @endif
                        </div>
                    </div>
                    <button type="button" wire:click="closeChat" class="grid h-9 w-9 place-items-center rounded-lg bg-gray-100 text-gray-600" aria-label="Schließen">✕</button>
                </div>
                @php $otherChats = $this->chatOtherThreads; @endphp
                @if ($otherChats !== [])
                    <div class="flex flex-wrap items-center gap-1.5 border-b border-gray-200 bg-gray-50 px-4 py-1.5 text-xs">
                        <span class="text-[10.5px] font-bold uppercase tracking-wider text-gray-400">Gespräche</span>
                        @foreach ($otherChats as $oc)
                            <button type="button" wire:click="switchChatThread({{ $oc['thread_id'] }})"
                                    class="rounded-full border px-2 py-0.5 {{ $oc['active'] ? 'border-blue-600 bg-blue-50 font-semibold text-blue-700' : 'border-gray-200 text-gray-600 hover:bg-white' }}"
                                    title="Gespräch über {{ $oc['label'] }} anzeigen">
                                {{ $oc['label'] }}
                                @if ($oc['is_unread'])
                                    <span class="ml-0.5 inline-block h-1.5 w-1.5 rounded-full bg-blue-600 align-middle"></span>
                                @endif
                            </button>
                        @endforeach
                        <span class="text-[11px] text-gray-400">— derselbe Mitarbeiter, andere Filial-Nummer</span>
                    </div>
                @endif
                <div class="flex items-center gap-2 border-b border-gray-200 bg-white px-4 py-2 text-xs">
                    <button type="button" wire:click="setChatFilter('seit_versand')" class="rounded px-2 py-1 {{ $chatFilter === 'seit_versand' ? 'bg-blue-600 text-white' : 'bg-gray-100 text-gray-600' }}">seit Versand</button>
                    <button type="button" wire:click="setChatFilter('alle')" class="rounded px-2 py-1 {{ $chatFilter === 'alle' ? 'bg-blue-600 text-white' : 'bg-gray-100 text-gray-600' }}">alle</button>
                    @if ($chat['since'])
                        <span class="text-gray-400">ab {{ $chat['since'] }}</span>
                    @endif
                    <span class="ml-auto flex items-center gap-1">
                        @if (!$eventOnly)
                            <button type="button" wire:click="openDeclineModal" class="rounded px-2 py-1 text-red-600 hover:bg-red-50" title="MA sagt ab / meldet sich krank — stoppt Eskalation und weitere Erinnerungen für diese VA">Absage erfassen</button>
                        @endif
                        <button type="button" wire:click="markChatUnread" class="rounded px-2 py-1 text-blue-700 hover:bg-blue-50" title="Chat schließen und wieder blau markieren — z. B. um später zu antworten">als ungelesen schließen</button>
                    </span>
                </div>
                @php
                    $dcReports = $this->declineReports[$chatEmployeeId] ?? [];
                    $dcDays = [];
                    if ($dcReports !== []) {
                        $dcIds = array_merge(...array_column($dcReports, 'assignment_ids'));
                        foreach ($this->event->assignments->whereIn('id', $dcIds)->sortBy(fn ($a) => $a->datum->format('Y-m-d')) as $dcRow) {
                            $dcDays[$dcRow->datum->format('Y-m-d')] = $dcRow->datum->format('d.m.');
                        }
                    }
                @endphp
                @if ($dcReports !== [])
                    {{-- Absage-Erkennung (Spec 2026-10-08): die KI meldet nur — abgesagt
                         wird erst ueber das Absage-Fenster, vorbelegt mit dieser Meldung. --}}
                    <div class="border-b border-amber-200 bg-amber-50 px-4 py-3 text-sm text-amber-900">
                        <div class="font-semibold">⚠ Mögliche Absage{{ $dcDays !== [] ? ' für ' . implode(', ', $dcDays) : '' }}</div>
                        @foreach ($dcReports as $dcReport)
                            <div class="mt-1">„{{ \Illuminate\Support\Str::limit($dcReport['excerpt'], 300) }}“ <span class="text-xs text-amber-700 tabular-nums">· {{ $dcReport['at'] }}</span></div>
                            @if ($dcReport['reason'] !== '')
                                <div class="text-xs text-amber-700">Einschätzung der KI: {{ $dcReport['reason'] }}</div>
                            @endif
                        @endforeach
                        @if (!$eventOnly)
                            <div class="mt-2 flex flex-wrap gap-2">
                                <button type="button" wire:click="openDeclineFromReport" class="rounded-lg bg-red-600 px-3 py-1.5 text-xs font-medium text-white hover:bg-red-700">Absage erfassen …</button>
                                <button type="button" wire:click="dismissDeclineReport({{ json_encode(array_column($dcReports, 'id')) }})" class="rounded-lg border border-amber-300 bg-white px-3 py-1.5 text-xs font-medium text-amber-800 hover:bg-amber-100">Keine Absage</button>
                            </div>
                        @else
                            <div class="mt-1 text-xs text-amber-700">Die Dispo entscheidet darüber.</div>
                        @endif
                    </div>
                @endif
                @if (!empty($chat['stale_number']))
                    <div class="border-b border-red-200 bg-red-50 px-4 py-2 text-xs font-medium text-red-700">⚠ Dieses Gespräch läuft auf einer alten Nummer ({{ $chat['phone'] }}) — die Akte hat inzwischen eine andere. Nur-Lesen; der aktuelle Chat öffnet sich beim nächsten Öffnen der Person.</div>
                @endif
                <div class="flex min-h-0 flex-1 flex-col gap-2 overflow-y-auto px-4 py-4"
                     wire:key="chatmsgs-{{ $chatEmployeeId }}-{{ count($chat['messages']) }}-{{ $chatFilter }}"
                     x-data x-init="$nextTick(() => { $el.scrollTop = $el.scrollHeight })">
                    @include('recruiting::livewire.dispo._messages', ['messages' => $chat['messages'], 'portalUrl' => $eventOnly ? null : $chat['portal_url']])
                </div>
                <div class="border-t border-gray-200 bg-white p-3">
                    @if (!empty($chat['stale_number']))
                        <div class="rounded-lg bg-red-50 px-3 py-2 text-[13px] text-red-700">Senden gesperrt — alte Nummer. Bitte die Person neu öffnen, um den aktuellen Chat zu nutzen.</div>
                    @elseif ($w['state'] === 'open')
                        {{-- Vorlagen auch bei offenem Fenster (Kunde 02.09.). --}}
                        <div class="mb-2 flex flex-wrap gap-2">
                            @foreach ($this->chatTemplates as $tpl)
                                <button type="button" wire:click="sendChatTemplate('{{ $tpl['key'] }}')"
                                        wire:loading.attr="disabled" wire:target="sendChatTemplate"
                                        class="rounded-lg border border-gray-200 bg-white px-3 py-1 text-xs font-semibold text-gray-600 hover:border-blue-300 hover:text-blue-700 disabled:cursor-not-allowed disabled:opacity-60">
                                    {{ $tpl['label'] }}
                                </button>
                            @endforeach
                        </div>
                        <form wire:submit="sendChatReply" class="flex items-end gap-2">
                            <textarea wire:model="chatReply" rows="2" placeholder="Antwort schreiben …" class="flex-1 resize-none rounded-lg border border-gray-300 px-3 py-2 text-sm"></textarea>
                            <button type="submit" class="rounded-lg bg-blue-600 px-3 py-2 text-sm font-semibold text-white hover:bg-blue-700">Senden</button>
                        </form>
                    @else
                        {{-- Kein Fenster offen: die drei festen Chat-Vorlagen (Kunde 01.09.). --}}
                        <div class="mb-2 flex flex-wrap gap-2">
                            @foreach ($this->chatTemplates as $tpl)
                                <button type="button" wire:click="sendChatTemplate('{{ $tpl['key'] }}')"
                                        wire:loading.attr="disabled" wire:target="sendChatTemplate"
                                        class="rounded-lg border border-blue-200 bg-blue-50 px-3 py-1.5 text-[13px] font-semibold text-blue-700 hover:bg-blue-100 disabled:cursor-not-allowed disabled:opacity-60">
                                    {{ $tpl['label'] }}
                                </button>
                            @endforeach
                        </div>
                        <div class="text-xs text-gray-500">Freitext geht erst, wenn der Mitarbeiter antwortet — die Vorlage öffnet das Gespräch.</div>
                    @endif
                    @if ($chatError)
                        <div class="mt-2 text-sm text-red-600">{{ $chatError }}</div>
                    @endif
                </div>
            @endif
        </aside>
    @endif
</div>
