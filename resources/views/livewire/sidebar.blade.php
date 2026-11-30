<div wire:poll.30s>
    {{-- Modul Header --}}
    <div x-show="!collapsed" class="p-3 text-sm italic text-[var(--ui-secondary)] uppercase border-b border-[var(--ui-border)] mb-2">
        Recruiting
    </div>

    {{-- Eingeschraenkte Konten (Gate-Stufen): nur die Eintraege ihrer Stufen.
         Ein Konto darf auf beiden Listen stehen und sieht dann beide. --}}
    @if ($this->restricted)
        @if ($this->eventOnly)
            <x-ui-sidebar-list label="Disposition">
                <x-ui-sidebar-item :href="route('recruiting.dispo.events.index')">
                    @svg('heroicon-o-calendar-days', 'w-4 h-4 text-[var(--ui-secondary)]')
                    <span class="ml-2 text-sm">Veranstaltungen</span>
                </x-ui-sidebar-item>
            </x-ui-sidebar-list>
        @endif
        @if ($this->trainingLeader)
            <x-ui-sidebar-list label="Schulungen">
                <x-ui-sidebar-item :href="route('recruiting.training-review.index')">
                    @svg('heroicon-o-star', 'w-4 h-4 text-[var(--ui-secondary)]')
                    <span class="ml-2 text-sm">Bewerten</span>
                </x-ui-sidebar-item>
            </x-ui-sidebar-list>
        @endif
        <x-ui-sidebar-list label="Hilfe">
            <x-ui-sidebar-item :href="route('recruiting.anleitungen.index')">
                @svg('heroicon-o-book-open', 'w-4 h-4 text-[var(--ui-secondary)]')
                <span class="ml-2 text-sm">Anleitungen</span>
            </x-ui-sidebar-item>
        </x-ui-sidebar-list>
    @else

    {{-- Abschnitt: Dashboard --}}
    <x-ui-sidebar-list label="Übersicht">
        <x-ui-sidebar-item :href="route('recruiting.dashboard')">
            @svg('heroicon-o-home', 'w-4 h-4 text-[var(--ui-secondary)]')
            <span class="ml-2 text-sm">Dashboard</span>
            <span class="ml-auto flex-shrink-0 inline-flex items-center justify-center px-1.5 py-0.5 rounded-full text-xs font-medium bg-[var(--ui-muted-5)] text-[var(--ui-muted)]">{{ $this->stats['active_applicants'] }}</span>
        </x-ui-sidebar-item>
        <x-ui-sidebar-item :href="route('recruiting.dashboard.legacy')">
            @svg('heroicon-o-archive-box', 'w-4 h-4 text-[var(--ui-muted)]')
            <span class="ml-2 text-sm text-[var(--ui-muted)]">Dashboard-alt</span>
            @if(($this->stats['legacy_applicants'] ?? 0) > 0)
                <span class="ml-auto flex-shrink-0 inline-flex items-center justify-center px-1.5 py-0.5 rounded-full text-xs font-medium bg-[var(--ui-muted-5)] text-[var(--ui-muted)]">{{ $this->stats['legacy_applicants'] }}</span>
            @endif
        </x-ui-sidebar-item>
        <x-ui-sidebar-item :href="route('recruiting.dashboard.parked')">
            @svg('heroicon-o-pause', 'w-4 h-4 text-[var(--ui-secondary)]')
            <span class="ml-2 text-sm">Geparkt</span>
            @if($this->stats['parked_applicants'] > 0)
                <span class="ml-auto flex-shrink-0 inline-flex items-center justify-center px-1.5 py-0.5 rounded-full text-xs font-medium bg-amber-50 text-amber-600">{{ $this->stats['parked_applicants'] }}</span>
            @endif
        </x-ui-sidebar-item>
        <x-ui-sidebar-item :href="route('recruiting.dashboard.hr-desk')">
            @svg('heroicon-o-shield-check', 'w-4 h-4 text-[var(--ui-secondary)]')
            <span class="ml-2 text-sm">HR-Schreibtisch</span>
            @if($this->stats['hr_desk_applicants'] > 0)
                <span class="ml-auto flex-shrink-0 inline-flex items-center justify-center px-1.5 py-0.5 rounded-full text-xs font-medium bg-red-50 text-red-600">{{ $this->stats['hr_desk_applicants'] }}</span>
            @endif
        </x-ui-sidebar-item>
        @php
            try {
                $vorschussAn = app(\Platform\Recruiting\Services\Vorschuss\VorschussEinstellungen::class)->aktiv();
            } catch (\Throwable) {
                $vorschussAn = false;
            }
        @endphp
        @if ($vorschussAn)
            <x-ui-sidebar-item :href="route('recruiting.vorschuss.index')">
                @svg('heroicon-o-banknotes', 'w-4 h-4 text-[var(--ui-secondary)]')
                <span class="ml-2 text-sm">Vorschüsse</span>
            </x-ui-sidebar-item>
        @endif
        <x-ui-sidebar-item :href="route('recruiting.inbox.index')">
            @svg('heroicon-o-inbox', 'w-4 h-4 text-[var(--ui-secondary)]')
            <span class="ml-2 text-sm">Eingangs-Inbox</span>
            @if($this->stats['unrouted_applicants'] > 0)
                <span class="ml-auto flex-shrink-0 inline-flex items-center justify-center px-1.5 py-0.5 rounded-full text-xs font-medium bg-orange-50 text-orange-600">{{ $this->stats['unrouted_applicants'] }}</span>
            @endif
        </x-ui-sidebar-item>
        <x-ui-sidebar-item :href="route('recruiting.conversations.index')">
            @svg('heroicon-o-chat-bubble-left-right', 'w-4 h-4 text-[var(--ui-secondary)]')
            <span class="ml-2 text-sm">Kommunikation</span>
            @php
                $unreadConv = $this->stats['unread_conversations'] ?? 0;
                $escalationConv = $this->stats['escalation_conversations'] ?? 0;
                $openForwards = $this->stats['open_forwards'] ?? 0;
            @endphp
            @if($escalationConv > 0 || $unreadConv > 0 || $openForwards > 0)
                <span class="ml-auto flex items-center gap-1">
                    @if($openForwards > 0)
                        <span class="flex-shrink-0 inline-flex items-center justify-center px-1.5 py-0.5 rounded-full text-xs font-medium bg-violet-50 text-violet-600" title="aus der Dispo weitergeleitet">{{ $openForwards }}</span>
                    @endif
                    @if($escalationConv > 0)
                        <span class="flex-shrink-0 inline-flex items-center justify-center px-1.5 py-0.5 rounded-full text-xs font-medium bg-red-50 text-red-600" title="dringend / verpasst">{{ $escalationConv }}</span>
                    @endif
                    @if($unreadConv > 0)
                        <span class="flex-shrink-0 inline-flex items-center justify-center px-1.5 py-0.5 rounded-full text-xs font-medium bg-orange-50 text-orange-600" title="ungelesen">{{ $unreadConv }}</span>
                    @endif
                </span>
            @endif
        </x-ui-sidebar-item>
        <x-ui-sidebar-item :href="route('recruiting.statistics.index')">
            @svg('heroicon-o-chart-bar', 'w-4 h-4 text-[var(--ui-secondary)]')
            <span class="ml-2 text-sm">Statistik</span>
        </x-ui-sidebar-item>
        @if(($this->stats['direct_hire_positions'] ?? 0) > 0)
            <x-ui-sidebar-item :href="route('recruiting.direct-hire.index')">
                @svg('heroicon-o-bolt', 'w-4 h-4 text-[var(--ui-secondary)]')
                <span class="ml-2 text-sm">Direkteinstellungen</span>
                @if(($this->stats['direct_hire_new'] ?? 0) > 0)
                    <span class="ml-auto flex-shrink-0 inline-flex items-center justify-center px-1.5 py-0.5 rounded-full text-xs font-medium bg-violet-50 text-violet-600">{{ $this->stats['direct_hire_new'] }}</span>
                @endif
            </x-ui-sidebar-item>
        @endif
    </x-ui-sidebar-list>

    {{-- Abschnitt: Recruiting --}}
    <x-ui-sidebar-list label="Recruiting">
        <x-ui-sidebar-item :href="route('recruiting.positions.index')">
            @svg('heroicon-o-briefcase', 'w-4 h-4 text-[var(--ui-secondary)]')
            <span class="ml-2 text-sm">Stellen</span>
        </x-ui-sidebar-item>
        <x-ui-sidebar-item :href="route('recruiting.postings.index')">
            @svg('heroicon-o-megaphone', 'w-4 h-4 text-[var(--ui-secondary)]')
            <span class="ml-2 text-sm">Ausschreibungen</span>
        </x-ui-sidebar-item>
        <x-ui-sidebar-item :href="route('recruiting.applicants.index')">
            @svg('heroicon-o-user-group', 'w-4 h-4 text-[var(--ui-secondary)]')
            <span class="ml-2 text-sm">Bewerber</span>
        </x-ui-sidebar-item>
        <x-ui-sidebar-item :href="route('recruiting.employees.index')" :active="$mitarbeiterBereichAktiv">
            @svg('heroicon-o-identification', 'w-4 h-4 text-emerald-600')
            <span class="ml-2 text-sm">Mitarbeiter</span>
            @if($this->stats['active_employees'] > 0)
                <span class="ml-auto flex-shrink-0 inline-flex items-center justify-center px-1.5 py-0.5 rounded-full text-xs font-medium bg-emerald-50 text-emerald-700">{{ $this->stats['active_employees'] }}</span>
            @endif
        </x-ui-sidebar-item>
        <x-ui-sidebar-item :href="route('recruiting.interview-schedule.index')">
            @svg('heroicon-o-calendar-days', 'w-4 h-4 text-[var(--ui-secondary)]')
            <span class="ml-2 text-sm">Interview-Termine</span>
        </x-ui-sidebar-item>
        <x-ui-sidebar-item :href="route('recruiting.interview-types.index')">
            @svg('heroicon-o-chat-bubble-left-right', 'w-4 h-4 text-[var(--ui-secondary)]')
            <span class="ml-2 text-sm">Gesprächsarten</span>
        </x-ui-sidebar-item>
        <x-ui-sidebar-item :href="route('recruiting.interview-waitlist.index')">
            @svg('heroicon-o-clock', 'w-4 h-4 text-[var(--ui-secondary)]')
            <span class="ml-2 text-sm">Warteliste</span>
        </x-ui-sidebar-item>
        <x-ui-sidebar-item :href="route('recruiting.contracts.index')">
            @svg('heroicon-o-document-text', 'w-4 h-4 text-[var(--ui-secondary)]')
            <span class="ml-2 text-sm">Verträge</span>
        </x-ui-sidebar-item>
        <x-ui-sidebar-item :href="route('recruiting.contract-templates.index')">
            @svg('heroicon-o-document-duplicate', 'w-4 h-4 text-[var(--ui-secondary)]')
            <span class="ml-2 text-sm">Vertragsvorlagen</span>
        </x-ui-sidebar-item>
        <x-ui-sidebar-item :href="route('recruiting.whatsapp-costs.index')">
            @svg('heroicon-o-currency-euro', 'w-4 h-4 text-[var(--ui-secondary)]')
            <span class="ml-2 text-sm">WhatsApp-Kosten</span>
        </x-ui-sidebar-item>
    </x-ui-sidebar-list>

    {{-- Abschnitt: Disposition (ZAS-Dispo-Inbound — Zwischenstation, Zielbild Staffing-Modul) --}}
    <x-ui-sidebar-list label="Disposition">
        <x-ui-sidebar-item :href="route('recruiting.dispo.events.index')">
            @svg('heroicon-o-calendar-days', 'w-4 h-4 text-[var(--ui-secondary)]')
            <span class="ml-2 text-sm">Veranstaltungen</span>
        </x-ui-sidebar-item>
        @php
            $dispoJobsOffen = \Platform\Recruiting\Services\Zas\Dispo\Jobs\DispoJobOffeneZusagen::count();
            // Wartende Freigaben (Spec 6.4); wirft nie, wie DispoJobOffeneZusagen.
            $dispoJobsFreigabe = \Platform\Recruiting\Services\Zas\Dispo\Jobs\DispoJobFreigabe::wartend();
        @endphp
        <x-ui-sidebar-item :href="route('recruiting.dispo.jobs.index')">
            @svg('heroicon-o-megaphone', 'w-4 h-4 text-[var(--ui-secondary)]')
            <span class="ml-2 text-sm">Jobs anbieten</span>
            @if ($dispoJobsFreigabe > 0)
                <span class="ml-auto flex-shrink-0 inline-flex items-center justify-center px-1.5 py-0.5 rounded-full text-xs font-medium bg-amber-50 text-amber-700" title="Anfragen warten auf Freigabe">{{ $dispoJobsFreigabe }}</span>
            @endif
            @if ($dispoJobsOffen > 0)
                <span class="{{ $dispoJobsFreigabe > 0 ? 'ml-1' : 'ml-auto' }} flex-shrink-0 inline-flex items-center justify-center px-1.5 py-0.5 rounded-full text-xs font-medium bg-orange-50 text-orange-600">{{ $dispoJobsOffen }}</span>
            @endif
        </x-ui-sidebar-item>
        @php
            $dispoUnread = \Platform\Recruiting\Services\Zas\Dispo\DispoUnreadCounter::count();
        @endphp
        <x-ui-sidebar-item :href="route('recruiting.dispo.conversations')">
            @svg('heroicon-o-chat-bubble-left-right', 'w-4 h-4 text-[var(--ui-secondary)]')
            <span class="ml-2 text-sm">Kommunikation</span>
            @if ($dispoUnread > 0)
                <span class="ml-auto flex-shrink-0 inline-flex items-center justify-center px-1.5 py-0.5 rounded-full text-xs font-medium bg-orange-50 text-orange-600">{{ $dispoUnread }}</span>
            @endif
        </x-ui-sidebar-item>
        <x-ui-sidebar-item :href="route('recruiting.dispo.index')">
            @svg('heroicon-o-inbox-arrow-down', 'w-4 h-4 text-[var(--ui-secondary)]')
            <span class="ml-2 text-sm">ZAS-Eingang</span>
        </x-ui-sidebar-item>
        <x-ui-sidebar-item :href="route('recruiting.dispo.dress-packages')">
            @svg('heroicon-o-archive-box', 'w-4 h-4 text-[var(--ui-secondary)]')
            <span class="ml-2 text-sm">Wäschepakete</span>
        </x-ui-sidebar-item>
        <x-ui-sidebar-item :href="route('recruiting.dispo.settings')">
            @svg('heroicon-o-cog-6-tooth', 'w-4 h-4 text-[var(--ui-secondary)]')
            <span class="ml-2 text-sm">Einstellungen</span>
        </x-ui-sidebar-item>
    </x-ui-sidebar-list>

    {{-- Abschnitt: Hilfe (Anleitungen, Spec 2026-10-12) --}}
    <x-ui-sidebar-list label="Hilfe">
        <x-ui-sidebar-item :href="route('recruiting.anleitungen.index')">
            @svg('heroicon-o-book-open', 'w-4 h-4 text-[var(--ui-secondary)]')
            <span class="ml-2 text-sm">Anleitungen</span>
        </x-ui-sidebar-item>
    </x-ui-sidebar-list>

    {{-- Collapsed: Icons-only --}}
    <div x-show="collapsed" class="px-2 py-2 border-b border-[var(--ui-border)]">
        <div class="flex flex-col gap-2">
            <a href="{{ route('recruiting.dashboard') }}" wire:navigate class="flex items-center justify-center p-2 rounded-md text-[var(--ui-secondary)] hover:bg-[var(--ui-muted-5)]" title="Dashboard">
                @svg('heroicon-o-home', 'w-5 h-5')
            </a>
            <a href="{{ route('recruiting.positions.index') }}" wire:navigate class="flex items-center justify-center p-2 rounded-md text-[var(--ui-secondary)] hover:bg-[var(--ui-muted-5)]" title="Stellen">
                @svg('heroicon-o-briefcase', 'w-5 h-5')
            </a>
            <a href="{{ route('recruiting.postings.index') }}" wire:navigate class="flex items-center justify-center p-2 rounded-md text-[var(--ui-secondary)] hover:bg-[var(--ui-muted-5)]" title="Ausschreibungen">
                @svg('heroicon-o-megaphone', 'w-5 h-5')
            </a>
            <a href="{{ route('recruiting.applicants.index') }}" wire:navigate class="flex items-center justify-center p-2 rounded-md text-[var(--ui-secondary)] hover:bg-[var(--ui-muted-5)]" title="Bewerber">
                @svg('heroicon-o-user-group', 'w-5 h-5')
            </a>
            <a href="{{ route('recruiting.employees.index') }}" wire:navigate class="flex items-center justify-center p-2 rounded-md text-emerald-600 hover:bg-[var(--ui-muted-5)]" title="Mitarbeiter">
                @svg('heroicon-o-identification', 'w-5 h-5')
            </a>
            <a href="{{ route('recruiting.interview-schedule.index') }}" wire:navigate class="flex items-center justify-center p-2 rounded-md text-[var(--ui-secondary)] hover:bg-[var(--ui-muted-5)]" title="Interview-Termine">
                @svg('heroicon-o-calendar-days', 'w-5 h-5')
            </a>
            <a href="{{ route('recruiting.interview-types.index') }}" wire:navigate class="flex items-center justify-center p-2 rounded-md text-[var(--ui-secondary)] hover:bg-[var(--ui-muted-5)]" title="Gesprächsarten">
                @svg('heroicon-o-chat-bubble-left-right', 'w-5 h-5')
            </a>
            <a href="{{ route('recruiting.contracts.index') }}" wire:navigate class="flex items-center justify-center p-2 rounded-md text-[var(--ui-secondary)] hover:bg-[var(--ui-muted-5)]" title="Verträge">
                @svg('heroicon-o-document-text', 'w-5 h-5')
            </a>
            <a href="{{ route('recruiting.contract-templates.index') }}" wire:navigate class="flex items-center justify-center p-2 rounded-md text-[var(--ui-secondary)] hover:bg-[var(--ui-muted-5)]" title="Vertragsvorlagen">
                @svg('heroicon-o-document-duplicate', 'w-5 h-5')
            </a>
        </div>
    </div>

    {{-- Abschnitt: Neueste Bewerber --}}
    <div>
        <div class="mt-2" x-show="!collapsed">
            @if($this->recentApplicants->count() > 0)
                <x-ui-sidebar-list label="Neueste Bewerber">
                    @foreach($this->recentApplicants as $applicant)
                        <x-ui-sidebar-item :href="route('recruiting.applicants.show', ['applicant' => $applicant->id])">
                            @svg('heroicon-o-user', 'w-5 h-5 flex-shrink-0 text-[var(--ui-secondary)]')
                            <span class="truncate text-sm ml-2">{{ $applicant->crmContactLinks->first()?->contact?->full_name ?? 'Unbekannt' }}</span>
                        </x-ui-sidebar-item>
                    @endforeach
                </x-ui-sidebar-list>
            @else
                <div class="px-3 py-1 text-xs text-[var(--ui-muted)]">Keine Bewerber</div>
            @endif
        </div>
    </div>

    {{-- Statistiken --}}
    <div x-show="!collapsed" class="mt-4 p-3 bg-[var(--ui-muted-5)] rounded-lg border border-[var(--ui-border)]/40">
        <div class="text-xs font-semibold text-[var(--ui-secondary)] uppercase tracking-wider mb-2">Übersicht</div>
        <div class="space-y-2">
            <div class="flex justify-between items-center text-sm">
                <span class="text-[var(--ui-muted)]">Stellen</span>
                <span class="font-medium text-[var(--ui-secondary)]">{{ $this->stats['total_positions'] }}</span>
            </div>
            <div class="flex justify-between items-center text-sm">
                <span class="text-[var(--ui-muted)]">Aktive Stellen</span>
                <span class="font-medium text-green-600">{{ $this->stats['active_positions'] }}</span>
            </div>
            <div class="flex justify-between items-center text-sm">
                <span class="text-[var(--ui-muted)]">Ausschreibungen</span>
                <span class="font-medium text-[var(--ui-secondary)]">{{ $this->stats['total_postings'] }}</span>
            </div>
            <div class="flex justify-between items-center text-sm">
                <span class="text-[var(--ui-muted)]">Aktive Ausschreibungen</span>
                <span class="font-medium text-green-600">{{ $this->stats['active_postings'] }}</span>
            </div>
            <div class="flex justify-between items-center text-sm">
                <span class="text-[var(--ui-muted)]">Bewerber</span>
                <span class="font-medium text-[var(--ui-secondary)]">{{ $this->stats['total_applicants'] }}</span>
            </div>
            <div class="flex justify-between items-center text-sm">
                <span class="text-[var(--ui-muted)]">Aktive Bewerber</span>
                <span class="font-medium text-green-600">{{ $this->stats['active_applicants'] }}</span>
            </div>
        </div>
    </div>
    @endif
</div>
