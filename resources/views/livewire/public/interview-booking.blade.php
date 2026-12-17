<div class="applicant-wrap min-h-screen relative overflow-hidden">

    {{-- Background --}}
    @php
        $bgFiles = glob(public_path('images/bg-images/*.{jpeg,jpg,png,webp}'), GLOB_BRACE);
        $bgImage = !empty($bgFiles) ? basename($bgFiles[array_rand($bgFiles)]) : null;
    @endphp
    <div class="fixed inset-0 -z-10" aria-hidden="true">
        <div class="applicant-bg"></div>
        @if($bgImage)
            <img src="{{ asset('images/bg-images/' . $bgImage) }}"
                 class="absolute inset-0 w-full h-full object-cover"
                 alt="" loading="eager">
        @endif
        <div class="absolute inset-0 bg-gradient-to-br from-black/50 via-black/30 to-black/50"></div>
        <div class="absolute inset-0 backdrop-blur-[6px]"></div>
    </div>

    {{-- Loading --}}
    @if($state === 'loading')
        <div class="flex items-center justify-center min-h-screen p-4">
            <div class="applicant-card w-full max-w-md p-10 text-center">
                <div class="w-16 h-16 rounded-full bg-blue-50 flex items-center justify-center mx-auto mb-6">
                    <svg class="animate-spin w-8 h-8 text-blue-500" fill="none" viewBox="0 0 24 24">
                        <circle class="opacity-25" cx="12" cy="12" r="10" stroke="currentColor" stroke-width="4"/>
                        <path class="opacity-75" fill="currentColor" d="M4 12a8 8 0 018-8V0C5.373 0 0 5.373 0 12h4z"/>
                    </svg>
                </div>
                <p class="text-gray-500 text-lg">Wird geladen...</p>
            </div>
        </div>

    {{-- Not Found --}}
    @elseif($state === 'notFound')
        <div class="flex items-center justify-center min-h-screen p-4">
            <div class="applicant-card w-full max-w-md p-10 text-center">
                <div class="w-20 h-20 rounded-full bg-red-50 flex items-center justify-center mx-auto mb-6">
                    <svg class="w-10 h-10 text-red-400" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="1.5" d="M6 18L18 6M6 6l12 12"/>
                    </svg>
                </div>
                <h1 class="text-2xl font-bold text-gray-900 mb-3">Link ungültig</h1>
                <p class="text-gray-500 text-lg">{{ $duzen ? 'Dieser Link ist ungültig oder existiert nicht mehr. Bitte kontaktiere die Personalabteilung.' : 'Dieser Link ist ungültig oder existiert nicht mehr. Bitte kontaktieren Sie die Personalabteilung.' }}</p>
            </div>
        </div>

    {{-- Not Active --}}
    @elseif($state === 'notActive')
        <div class="flex items-center justify-center min-h-screen p-4">
            <div class="applicant-card w-full max-w-md p-10 text-center">
                <div class="w-20 h-20 rounded-full bg-amber-50 flex items-center justify-center mx-auto mb-6">
                    <svg class="w-10 h-10 text-amber-400" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="1.5" d="M12 9v2m0 4h.01m-6.938 4h13.856c1.54 0 2.502-1.667 1.732-2.5L13.732 4c-.77-.833-1.964-.833-2.732 0L4.082 16.5c-.77.833.192 2.5 1.732 2.5z"/>
                    </svg>
                </div>
                <h1 class="text-2xl font-bold text-gray-900 mb-3">Bewerbung nicht aktiv</h1>
                <p class="text-gray-500 text-lg">{{ $duzen ? 'Deine Bewerbung ist derzeit nicht aktiv. Bitte kontaktiere die Personalabteilung.' : 'Ihre Bewerbung ist derzeit nicht aktiv. Bitte kontaktieren Sie die Personalabteilung.' }}</p>
            </div>
        </div>

    {{-- Selection --}}
    @elseif($state === 'selection')
        <header class="sticky top-0 z-50">
            <div class="applicant-header-glass">
                <div class="max-w-3xl mx-auto px-6 py-4 flex items-center justify-between">
                    <div class="flex items-center gap-3 min-w-0">
                        <div class="w-8 h-8 rounded-lg bg-white/10 flex items-center justify-center flex-shrink-0">
                            <svg class="w-4 h-4 text-white/80" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M8 7V3m8 4V3m-9 8h10M5 21h14a2 2 0 002-2V7a2 2 0 00-2-2H5a2 2 0 00-2 2v12a2 2 0 002 2z"/>
                            </svg>
                        </div>
                        <h1 class="text-base font-semibold text-white truncate">Termin auswählen</h1>
                    </div>
                </div>
            </div>
        </header>

        <main class="max-w-3xl mx-auto px-6 py-8">
            @php
                // Einzelgespräche (erst Tag, dann Uhrzeit) neben den Karten der Schulungen.
                $alleTermine = collect($this->visibleInterviews);
                $nurSlots = $alleTermine->isNotEmpty() && $alleTermine->every(fn ($i) => (bool) $i->interviewType?->als_zeitslots);
                $slotsAlleVoll = $nurSlots && collect($slotGruppenJeStelle)->flatten(1)->every(fn ($g) => $g['tage'] === []);
                $einOrt = $alleTermine->pluck('rec_position_id')->unique()->count() <= 1;
            @endphp
            @if(!$nurSlots || !$einOrt)
            {{-- Info-Banner: Ortswahl-Hinweis --}}
            <div class="mb-6 bg-blue-50/95 border border-blue-200 rounded-2xl p-4 flex items-start gap-3">
                <svg class="w-5 h-5 text-blue-600 flex-shrink-0 mt-0.5" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M13 16h-1v-4h-1m1-4h.01M21 12a9 9 0 11-18 0 9 9 0 0118 0z"/>
                </svg>
                <p class="text-sm text-blue-900 leading-snug">
                    {{ $duzen ? 'Nimm den Ort der für dich am besten passt, danach kannst du dich nur noch innerhalb des Standortes umbuchen.' : 'Nehmen Sie den Ort, der für Sie am besten passt — danach können Sie sich nur noch innerhalb des Standortes umbuchen.' }}
                </p>
            </div>
            @endif

            @if(count($this->visibleInterviews) > 0)
                @php
                    $grouped = collect($this->visibleInterviews)->groupBy(fn ($i) => $i->position?->id ?? 0);
                    $showGroupHeaders = $grouped->count() > 1;
                @endphp
                <div class="space-y-8">
                    @foreach($grouped as $positionId => $interviewsInGroup)
                        <div>
                            @if($showGroupHeaders && $interviewsInGroup->first()->position)
                                @php
                                    $groupPos = $interviewsInGroup->first()->position;
                                    $groupName = $groupPos->location ?: $groupPos->title;
                                    $groupCount = $interviewsInGroup->reject(fn ($i) => (bool) $i->interviewType?->als_zeitslots)->count()
                                        + collect($slotGruppenJeStelle[$positionId] ?? [])->sum(fn ($g) => array_sum(array_map('count', $g['tage'])));
                                @endphp
                                <div class="flex items-center gap-2 mb-4 px-1">
                                    <svg class="w-5 h-5 text-white/80 flex-shrink-0" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M17.657 16.657L13.414 20.9a1.998 1.998 0 01-2.827 0l-4.244-4.243a8 8 0 1111.314 0z"/>
                                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M15 11a3 3 0 11-6 0 3 3 0 016 0z"/>
                                    </svg>
                                    <h2 class="text-lg font-bold text-white">{{ $groupName }}</h2>
                                    <span class="text-sm text-white/70">— {{ $groupCount }} {{ $groupCount === 1 ? 'Termin' : 'Termine' }}</span>
                                </div>
                            @endif
                            <div class="space-y-4">
                    @foreach($slotGruppenJeStelle[$positionId] ?? [] as $slotGruppe)
                        @include('recruiting::livewire.public._zeitslots', ['slotGruppe' => $slotGruppe])
                    @endforeach
                    @foreach($interviewsInGroup->reject(fn ($i) => (bool) $i->interviewType?->als_zeitslots) as $interview)
                        <div class="applicant-card p-6">
                            <div class="flex items-start justify-between gap-4">
                                <div class="flex-1 min-w-0">
                                    @if(!$showGroupHeaders && $interview->position)
                                        <div class="mb-3">
                                            <span class="inline-flex items-center gap-1.5 px-3 py-1 rounded-full bg-blue-100 text-blue-800 text-xs font-semibold uppercase tracking-wide">
                                                <svg class="w-3.5 h-3.5 flex-shrink-0" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M17.657 16.657L13.414 20.9a1.998 1.998 0 01-2.827 0l-4.244-4.243a8 8 0 1111.314 0z"/>
                                                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M15 11a3 3 0 11-6 0 3 3 0 016 0z"/>
                                                </svg>
                                                {{ $interview->position->location ?: $interview->position->title }}
                                            </span>
                                        </div>
                                    @endif
                                    <h3 class="text-lg font-bold text-gray-900 mb-3">{{ $interview->title }}</h3>

                                    <div class="space-y-2">
                                        {{-- Gesprächsart (Vorstellungsrunde / Einzelgespräch / …) --}}
                                        @if($interview->interviewType)
                                            <div class="flex items-center gap-2 text-sm text-gray-600">
                                                <svg class="w-4 h-4 text-gray-400 flex-shrink-0" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="1.5" d="M8.625 12a.375.375 0 11-.75 0 .375.375 0 01.75 0zm0 0H8.25m4.125 0a.375.375 0 11-.75 0 .375.375 0 01.75 0zm0 0H12m4.125 0a.375.375 0 11-.75 0 .375.375 0 01.75 0zm0 0h-.375M21 12c0 4.556-4.03 8.25-9 8.25a9.764 9.764 0 01-2.555-.337A5.972 5.972 0 015.41 20.97a5.969 5.969 0 01-.474-.065 4.48 4.48 0 00.978-2.025c.09-.457-.133-.901-.467-1.226C3.93 16.178 3 14.189 3 12c0-4.556 4.03-8.25 9-8.25s9 3.694 9 8.25z"/>
                                                </svg>
                                                <span>{{ $interview->interviewType->name }}</span>
                                            </div>
                                        @endif

                                        {{-- Date & Time --}}
                                        <div class="flex items-center gap-2 text-sm text-gray-600">
                                            <svg class="w-4 h-4 text-gray-400 flex-shrink-0" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="1.5" d="M8 7V3m8 4V3m-9 8h10M5 21h14a2 2 0 002-2V7a2 2 0 00-2-2H5a2 2 0 00-2 2v12a2 2 0 002 2z"/>
                                            </svg>
                                            <span>{{ $interview->starts_at->translatedFormat('l, d. F Y') }}</span>
                                        </div>
                                        <div class="flex items-center gap-2 text-sm text-gray-600">
                                            <svg class="w-4 h-4 text-gray-400 flex-shrink-0" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="1.5" d="M12 8v4l3 3m6-3a9 9 0 11-18 0 9 9 0 0118 0z"/>
                                            </svg>
                                            <span>
                                                {{ $interview->starts_at->format('H:i') }} Uhr
                                                @if($interview->ends_at)
                                                    – {{ $interview->ends_at->format('H:i') }} Uhr
                                                @endif
                                            </span>
                                        </div>

                                        {{-- Location --}}
                                        @if($interview->location)
                                            <div class="flex items-center gap-2 text-sm text-gray-600">
                                                <svg class="w-4 h-4 text-gray-400 flex-shrink-0" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="1.5" d="M17.657 16.657L13.414 20.9a1.998 1.998 0 01-2.827 0l-4.244-4.243a8 8 0 1111.314 0z"/>
                                                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="1.5" d="M15 11a3 3 0 11-6 0 3 3 0 016 0z"/>
                                                </svg>
                                                <span>{{ $interview->location }}</span>
                                            </div>
                                        @endif

                                        {{-- Available spots --}}
                                        @if($interview->max_participants)
                                            @php
                                                $freeSpots = $interview->max_participants - $interview->bookings_count;
                                            @endphp
                                            <div class="flex items-center gap-2 text-sm {{ $freeSpots <= 2 ? 'text-amber-600' : 'text-gray-600' }}">
                                                <svg class="w-4 h-4 {{ $freeSpots <= 2 ? 'text-amber-400' : 'text-gray-400' }} flex-shrink-0" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="1.5" d="M17 20h5v-2a3 3 0 00-5.356-1.857M17 20H7m10 0v-2c0-.656-.126-1.283-.356-1.857M7 20H2v-2a3 3 0 015.356-1.857M7 20v-2c0-.656.126-1.283.356-1.857m0 0a5.002 5.002 0 019.288 0M15 7a3 3 0 11-6 0 3 3 0 016 0z"/>
                                                </svg>
                                                <span>
                                                    @if($freeSpots <= 0)
                                                        Ausgebucht
                                                    @else
                                                        {{ $freeSpots }} {{ $freeSpots === 1 ? 'Platz' : 'Plätze' }} frei
                                                    @endif
                                                </span>
                                            </div>
                                        @endif
                                    </div>

                                    @if($interview->description)
                                        <p class="mt-3 text-sm text-gray-500">{{ $interview->description }}</p>
                                    @endif
                                </div>

                                <div class="flex-shrink-0 pt-1">
                                    @php
                                        $isFull = $interview->max_participants
                                            && $interview->bookings_count >= $interview->max_participants;
                                        $terminEntry = $isFull ? ($this->interviewWaitlistEntries[$interview->id] ?? null) : null;
                                        $terminSubscribed = (bool) $terminEntry;
                                    @endphp
                                    @if(!$isFull)
                                        <button
                                            wire:click="bookInterview({{ $interview->id }})"
                                            wire:loading.attr="disabled"
                                            wire:target="bookInterview({{ $interview->id }})"
                                            class="applicant-btn-primary whitespace-nowrap"
                                        >
                                            <span wire:loading.remove wire:target="bookInterview({{ $interview->id }})">Buchen</span>
                                            <span wire:loading wire:target="bookInterview({{ $interview->id }})" class="inline-flex items-center gap-2">
                                                <svg class="animate-spin w-4 h-4" fill="none" viewBox="0 0 24 24"><circle class="opacity-25" cx="12" cy="12" r="10" stroke="currentColor" stroke-width="4"/><path class="opacity-75" fill="currentColor" d="M4 12a8 8 0 018-8V0C5.373 0 0 5.373 0 12h4z"/></svg>
                                            </span>
                                        </button>
                                    @elseif($this->waitlistEnabled && $terminSubscribed)
                                        <div class="flex flex-col items-end gap-1.5">
                                            <span class="inline-flex items-center gap-1.5 px-3 py-2 rounded-full bg-blue-50 text-blue-700 text-xs font-semibold whitespace-nowrap">
                                                <svg class="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="1.5" d="M12 8v4l3 3m6-3a9 9 0 11-18 0 9 9 0 0118 0z"/>
                                                </svg>
                                                Wir melden uns bei einem freien Platz
                                            </span>
                                            <button
                                                type="button"
                                                x-data
                                                @click="if (confirm('{{ $duzen ? 'Möchtest du für diesen Termin wirklich keine Benachrichtigungen mehr bekommen?' : 'Möchten Sie für diesen Termin wirklich keine Benachrichtigungen mehr bekommen?' }}')) $wire.leaveInterviewWaitlist({{ $interview->id }})"
                                                wire:loading.attr="disabled"
                                                class="text-xs text-gray-400 hover:text-gray-600 underline underline-offset-2 transition-colors"
                                            >
                                                Nicht mehr benachrichtigen
                                            </button>
                                        </div>
                                    @elseif($this->waitlistEnabled)
                                        <button
                                            wire:click="joinInterviewWaitlist({{ $interview->id }})"
                                            wire:loading.attr="disabled"
                                            wire:target="joinInterviewWaitlist({{ $interview->id }})"
                                            class="applicant-btn-primary whitespace-nowrap"
                                        >
                                            <span wire:loading.remove wire:target="joinInterviewWaitlist({{ $interview->id }})">Platz frei? Benachrichtige mich</span>
                                            <span wire:loading wire:target="joinInterviewWaitlist({{ $interview->id }})">Wird eingetragen…</span>
                                        </button>
                                    @else
                                        <span class="inline-flex items-center px-3 py-2 rounded-full bg-gray-100 text-gray-500 text-xs font-semibold whitespace-nowrap">
                                            Ausgebucht
                                        </span>
                                    @endif
                                </div>
                            </div>
                        </div>
                    @endforeach
                            </div>
                        </div>
                    @endforeach
                </div>
                {{-- Nur anbieten, wenn ein Ort-Eintrag überhaupt entstehen kann
                     (ortResolvable) — sonst wäre der Klick ein stiller Noop
                     (Planner-Guard gegen Geister-Einträge). --}}
                @if($this->waitlistEnabled && $this->ortResolvable && !$slotsAlleVoll)
                    @php
                        $ortEntry = $this->waitlistEntry;
                        $ortWaiting = $ortEntry && !$ortEntry->notified_at;
                    @endphp
                    <div class="mt-6 text-center">
                        @if($ortWaiting)
                            <p class="text-sm text-white/70">
                                {{ $duzen ? 'Du stehst auf der Warteliste — wir melden uns, sobald es neue Termine für deinen Standort gibt.' : 'Sie stehen auf der Warteliste — wir melden uns, sobald es neue Termine für Ihren Standort gibt.' }}
                            </p>
                        @else
                            <button
                                type="button"
                                wire:click="joinWaitlist"
                                wire:loading.attr="disabled"
                                class="text-sm font-medium text-white/60 hover:text-white/80 underline underline-offset-2 transition-colors"
                            >
                                <span wire:loading.remove wire:target="joinWaitlist">Keiner der Termine passt? Benachrichtige mich, sobald es neue Termine gibt.</span>
                                <span wire:loading wire:target="joinWaitlist">Wird eingetragen…</span>
                            </button>
                        @endif
                    </div>
                @endif
            @else
                @php
                    $waitlistEntry = $this->waitlistEnabled ? $this->waitlistEntry : null;
                    $isWaiting     = $waitlistEntry && !$waitlistEntry->notified_at;
                    $wasNotified   = $waitlistEntry && $waitlistEntry->notified_at;
                @endphp
                <div class="applicant-card w-full max-w-md mx-auto p-10 text-center">
                    <div class="w-20 h-20 rounded-full {{ $isWaiting ? 'bg-blue-50' : 'bg-gray-50' }} flex items-center justify-center mx-auto mb-6">
                        @if($isWaiting)
                            <svg class="w-10 h-10 text-blue-500" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="1.5" d="M12 8v4l3 3m6-3a9 9 0 11-18 0 9 9 0 0118 0z"/>
                            </svg>
                        @else
                            <svg class="w-10 h-10 text-gray-300" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="1.5" d="M8 7V3m8 4V3m-9 8h10M5 21h14a2 2 0 002-2V7a2 2 0 00-2-2H5a2 2 0 00-2 2v12a2 2 0 002 2z"/>
                            </svg>
                        @endif
                    </div>
                    @if($isWaiting)
                        <h2 class="text-xl font-bold text-gray-900 mb-3">{{ $duzen ? 'Du stehst auf der Warteliste' : 'Sie stehen auf der Warteliste' }}</h2>
                        <p class="text-gray-500 text-lg">{{ $duzen ? 'Sobald in einem deiner Wunsch-Standorte ein Termin frei wird, melden wir uns automatisch per WhatsApp mit dem Buchungslink.' : 'Sobald in einem Ihrer Wunsch-Standorte ein Termin frei wird, melden wir uns automatisch per WhatsApp mit dem Buchungslink.' }}</p>
                    @elseif($this->waitlistEnabled)
                        <h2 class="text-xl font-bold text-gray-900 mb-3">Keine freien Termine</h2>
                        @if($wasNotified)
                            <p class="text-gray-500 text-lg mb-6">{{ $duzen ? 'Der letzte Termin war leider schon voll. Trag dich erneut ein und wir benachrichtigen dich automatisch, sobald wieder ein Termin frei wird.' : 'Der letzte Termin war leider schon voll. Tragen Sie sich erneut ein und wir benachrichtigen Sie automatisch, sobald wieder ein Termin frei wird.' }}</p>
                        @else
                            <p class="text-gray-500 text-lg mb-6">{{ $duzen ? 'Aktuell sind keine freien Termine verfügbar. Trag dich ein und wir benachrichtigen dich automatisch, sobald ein Termin frei wird.' : 'Aktuell sind keine freien Termine verfügbar. Tragen Sie sich ein und wir benachrichtigen Sie automatisch, sobald ein Termin frei wird.' }}</p>
                        @endif
                        <button
                            type="button"
                            wire:click="joinWaitlist"
                            wire:loading.attr="disabled"
                            class="applicant-btn-primary whitespace-nowrap"
                        >
                            <span wire:loading.remove wire:target="joinWaitlist">Benachrichtigt mich, sobald ein Termin frei wird</span>
                            <span wire:loading wire:target="joinWaitlist">Wird eingetragen…</span>
                        </button>
                    @else
                        <h2 class="text-xl font-bold text-gray-900 mb-3">Keine freien Termine</h2>
                        <p class="text-gray-500 text-lg">{{ $duzen ? 'Aktuell sind keine freien Termine verfügbar. Bitte versuch es später erneut.' : 'Aktuell sind keine freien Termine verfügbar. Bitte versuchen Sie es später erneut.' }}</p>
                    @endif
                </div>
            @endif

            {{-- Schulung absagen (auch im selection-State erreichbar) --}}
            <div class="mt-8 text-center">
                <button
                    type="button"
                    x-data
                    @click="if (confirm(@js($terminAbsagenConfirm))) $wire.cancelSchulung()"
                    wire:loading.attr="disabled"
                    class="text-sm font-medium text-white/60 hover:text-white/80 underline underline-offset-2 transition-colors"
                >
                    <span wire:loading.remove wire:target="cancelSchulung">{{ $terminAbsagenLabel }}</span>
                    <span wire:loading wire:target="cancelSchulung" class="inline-flex items-center gap-2">
                        <svg class="animate-spin w-4 h-4" fill="none" viewBox="0 0 24 24"><circle class="opacity-25" cx="12" cy="12" r="10" stroke="currentColor" stroke-width="4"/><path class="opacity-75" fill="currentColor" d="M4 12a8 8 0 018-8V0C5.373 0 0 5.373 0 12h4z"/></svg>
                        Wird abgesagt...
                    </span>
                </button>
            </div>
        </main>

        <footer class="max-w-3xl mx-auto px-6 pb-8 text-center">
            <p class="text-[11px] text-white/20 tracking-wider uppercase">Powered by Recruiting</p>
        </footer>

    {{-- Booked --}}
    @elseif($state === 'booked')
        @php $booking = $this->existingBooking; @endphp
        <div class="flex items-center justify-center min-h-screen p-4">
            <div class="applicant-card w-full max-w-md p-10 text-center">
                <div class="w-20 h-20 rounded-full bg-emerald-50 flex items-center justify-center mx-auto mb-6">
                    <svg class="w-10 h-10 text-emerald-500" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="1.5" d="M9 12l2 2 4-4m6 2a9 9 0 11-18 0 9 9 0 0118 0z"/>
                    </svg>
                </div>
                <h1 class="text-2xl font-bold text-gray-900 mb-3">{{ $terminGebuchtTitel }}</h1>
                <p class="text-gray-500 text-lg mb-6">{{ $terminGebuchtSatz }}</p>

                @if($booking && $booking->interview)
                    <div class="bg-gray-50 rounded-2xl p-6 text-left mb-6">
                        <h3 class="font-bold text-gray-900 mb-3">{{ $booking->interview->title }}</h3>
                        <div class="space-y-2">
                            <div class="flex items-center gap-2 text-sm text-gray-600">
                                <svg class="w-4 h-4 text-gray-400 flex-shrink-0" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="1.5" d="M8 7V3m8 4V3m-9 8h10M5 21h14a2 2 0 002-2V7a2 2 0 00-2-2H5a2 2 0 00-2 2v12a2 2 0 002 2z"/>
                                </svg>
                                <span>{{ $booking->interview->starts_at->translatedFormat('l, d. F Y') }}</span>
                            </div>
                            <div class="flex items-center gap-2 text-sm text-gray-600">
                                <svg class="w-4 h-4 text-gray-400 flex-shrink-0" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="1.5" d="M12 8v4l3 3m6-3a9 9 0 11-18 0 9 9 0 0118 0z"/>
                                </svg>
                                <span>
                                    {{ $booking->interview->starts_at->format('H:i') }} Uhr
                                    @if($booking->interview->ends_at)
                                        – {{ $booking->interview->ends_at->format('H:i') }} Uhr
                                    @endif
                                </span>
                            </div>
                            @if($booking->interview->location)
                                <div class="flex items-center gap-2 text-sm text-gray-600">
                                    <svg class="w-4 h-4 text-gray-400 flex-shrink-0" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="1.5" d="M17.657 16.657L13.414 20.9a1.998 1.998 0 01-2.827 0l-4.244-4.243a8 8 0 1111.314 0z"/>
                                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="1.5" d="M15 11a3 3 0 11-6 0 3 3 0 016 0z"/>
                                    </svg>
                                    <span>{{ $booking->interview->location }}</span>
                                </div>
                            @endif
                        </div>
                    </div>
                @endif

                <button
                    wire:click="cancelAndRebook"
                    wire:loading.attr="disabled"
                    class="text-sm font-medium text-gray-500 hover:text-gray-700 underline underline-offset-2 transition-colors"
                >
                    <span wire:loading.remove wire:target="cancelAndRebook">Umbuchen</span>
                    <span wire:loading wire:target="cancelAndRebook" class="inline-flex items-center gap-2">
                        <svg class="animate-spin w-4 h-4" fill="none" viewBox="0 0 24 24"><circle class="opacity-25" cx="12" cy="12" r="10" stroke="currentColor" stroke-width="4"/><path class="opacity-75" fill="currentColor" d="M4 12a8 8 0 018-8V0C5.373 0 0 5.373 0 12h4z"/></svg>
                        Wird umgebucht...
                    </span>
                </button>

                {{-- Schulung absagen (auch im booked-State erreichbar) --}}
                <button
                    type="button"
                    x-data
                    @click="if (confirm(@js($terminAbsagenConfirm))) $wire.cancelSchulung()"
                    wire:loading.attr="disabled"
                    class="text-sm font-medium text-red-500/70 hover:text-red-600 underline underline-offset-2 transition-colors"
                >
                    <span wire:loading.remove wire:target="cancelSchulung">{{ $terminAbsagenLabel }}</span>
                    <span wire:loading wire:target="cancelSchulung" class="inline-flex items-center gap-2">
                        <svg class="animate-spin w-4 h-4" fill="none" viewBox="0 0 24 24"><circle class="opacity-25" cx="12" cy="12" r="10" stroke="currentColor" stroke-width="4"/><path class="opacity-75" fill="currentColor" d="M4 12a8 8 0 018-8V0C5.373 0 0 5.373 0 12h4z"/></svg>
                        Wird abgesagt...
                    </span>
                </button>
            </div>
        </div>

    {{-- Cancelled (Bewerber hat selbst abgesagt) --}}
    @elseif($state === 'cancelled')
        <div class="flex items-center justify-center min-h-screen p-4">
            <div class="applicant-card w-full max-w-md p-10 text-center">
                <div class="w-20 h-20 rounded-full bg-amber-50 flex items-center justify-center mx-auto mb-6">
                    <svg class="w-10 h-10 text-amber-500" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="1.5" d="M12 8v4m0 4h.01M21 12a9 9 0 11-18 0 9 9 0 0118 0z"/>
                    </svg>
                </div>
                <h1 class="text-2xl font-bold text-gray-900 mb-3">Absage erhalten</h1>
                <p class="text-gray-500 text-lg">{{ $duzen ? 'Schade, dass du nicht teilnehmen kannst. Unser HR-Team wird sich in Kürze bei dir melden um die nächsten Schritte zu besprechen.' : 'Schade, dass Sie nicht teilnehmen können. Unser HR-Team wird sich in Kürze bei Ihnen melden um die nächsten Schritte zu besprechen.' }}</p>
            </div>
        </div>
    @endif
</div>

<style>
    .applicant-wrap {
        font-family: -apple-system, BlinkMacSystemFont, 'Segoe UI', Roboto, Helvetica, Arial, sans-serif;
    }
    .applicant-bg {
        position: fixed;
        inset: 0;
        background: linear-gradient(135deg, #1a1a2e 0%, #16213e 50%, #0f3460 100%);
        z-index: -10;
    }
    .applicant-card {
        background: white;
        border-radius: 24px;
        border: 1px solid rgba(0, 0, 0, 0.06);
        box-shadow:
            0 4px 6px -1px rgba(0, 0, 0, 0.05),
            0 25px 50px -12px rgba(0, 0, 0, 0.15);
    }
    .applicant-header-glass {
        background: rgba(15, 10, 26, 0.6);
        backdrop-filter: blur(30px);
        -webkit-backdrop-filter: blur(30px);
        border-bottom: 1px solid rgba(255, 255, 255, 0.06);
    }
    .applicant-btn-primary {
        padding: 12px 28px;
        background: #6366f1;
        color: white;
        font-size: 14px;
        font-weight: 600;
        border-radius: 14px;
        transition: all 0.2s ease;
    }
    .applicant-btn-primary:hover {
        background: #4f46e5;
        box-shadow: 0 4px 14px rgba(99, 102, 241, 0.3);
    }
    .applicant-btn-primary:disabled {
        opacity: 0.5;
    }
</style>
