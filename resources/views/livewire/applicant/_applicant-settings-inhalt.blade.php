{{-- Inhalt der Bewerber-Einstellungen (Reiter + Felder). Eingebunden vom Fenster und von Einstellungen → Bewerbung/Mitarbeiter.
     Greift auf $this-> der Komponente ApplicantSettingsModal zu. --}}
    <div class="flex-grow-1 overflow-y-auto">
        {{-- Tabs --}}
        <div class="border-b border-[var(--ui-border)]/40 mb-6 px-4 pt-4">
            <nav class="-mb-px flex space-x-6" aria-label="Tabs">
                @if (in_array($bereich, ['alle', 'bewerbung', 'mitarbeiter'], true))
                <button
                    @click="$wire.set('activeTab', 'general')"
                    :class="$wire.activeTab === 'general' ? 'border-[var(--ui-primary)] text-[var(--ui-primary)]' : 'border-transparent text-[var(--ui-muted)] hover:text-[var(--ui-secondary)] hover:border-[var(--ui-border)]'"
                    class="whitespace-nowrap border-b-2 py-4 px-1 text-sm font-medium transition-colors"
                    wire:click="$set('activeTab', 'general')"
                >
                    Allgemein
                </button>
                @endif
                @if (in_array($bereich, ['alle', 'bewerbung'], true))
                <button
                    @click="$wire.set('activeTab', 'service-hours')"
                    :class="$wire.activeTab === 'service-hours' ? 'border-[var(--ui-primary)] text-[var(--ui-primary)]' : 'border-transparent text-[var(--ui-muted)] hover:text-[var(--ui-secondary)] hover:border-[var(--ui-border)]'"
                    class="whitespace-nowrap border-b-2 py-4 px-1 text-sm font-medium transition-colors"
                    wire:click="$set('activeTab', 'service-hours')"
                >
                    Service-Zeiten
                </button>
                @endif
                @if (in_array($bereich, ['alle', 'bewerbung'], true))
                <button
                    @click="$wire.set('activeTab', 'auto-pilot')"
                    :class="$wire.activeTab === 'auto-pilot' ? 'border-[var(--ui-primary)] text-[var(--ui-primary)]' : 'border-transparent text-[var(--ui-muted)] hover:text-[var(--ui-secondary)] hover:border-[var(--ui-border)]'"
                    class="whitespace-nowrap border-b-2 py-4 px-1 text-sm font-medium transition-colors"
                    wire:click="$set('activeTab', 'auto-pilot')"
                >
                    AutoPilot
                </button>
                @endif
                @if (in_array($bereich, ['alle', 'bewerbung'], true))
                <button
                    @click="$wire.set('activeTab', 'sources')"
                    :class="$wire.activeTab === 'sources' ? 'border-[var(--ui-primary)] text-[var(--ui-primary)]' : 'border-transparent text-[var(--ui-muted)] hover:text-[var(--ui-secondary)] hover:border-[var(--ui-border)]'"
                    class="whitespace-nowrap border-b-2 py-4 px-1 text-sm font-medium transition-colors"
                    wire:click="$set('activeTab', 'sources')"
                >
                    Eingangs-Quellen
                </button>
                @endif
                @if (in_array($bereich, ['alle', 'bewerbung'], true))
                <button
                    @click="$wire.set('activeTab', 'intake-channels')"
                    :class="$wire.activeTab === 'intake-channels' ? 'border-[var(--ui-primary)] text-[var(--ui-primary)]' : 'border-transparent text-[var(--ui-muted)] hover:text-[var(--ui-secondary)] hover:border-[var(--ui-border)]'"
                    class="whitespace-nowrap border-b-2 py-4 px-1 text-sm font-medium transition-colors"
                    wire:click="$set('activeTab', 'intake-channels')"
                >
                    Eingangskanäle
                </button>
                @endif
                @if (in_array($bereich, ['alle', 'mitarbeiter'], true))
                <button
                    @click="$wire.set('activeTab', 'payroll')"
                    :class="$wire.activeTab === 'payroll' ? 'border-[var(--ui-primary)] text-[var(--ui-primary)]' : 'border-transparent text-[var(--ui-muted)] hover:text-[var(--ui-secondary)] hover:border-[var(--ui-border)]'"
                    class="whitespace-nowrap border-b-2 py-4 px-1 text-sm font-medium transition-colors"
                    wire:click="$set('activeTab', 'payroll')"
                >
                    Lohnbuchhaltung
                </button>
                @endif
                @if (in_array($bereich, ['alle', 'mitarbeiter'], true))
                <button
                    @click="$wire.set('activeTab', 'comms')"
                    :class="$wire.activeTab === 'comms' ? 'border-[var(--ui-primary)] text-[var(--ui-primary)]' : 'border-transparent text-[var(--ui-muted)] hover:text-[var(--ui-secondary)] hover:border-[var(--ui-border)]'"
                    class="whitespace-nowrap border-b-2 py-4 px-1 text-sm font-medium transition-colors"
                    wire:click="$set('activeTab', 'comms')"
                >
                    Kommunikation
                </button>
                @endif
            </nav>
        </div>

        <div class="p-4 space-y-6">
            @if($activeTab === 'general')
            {{-- Allgemein --}}
            <div class="space-y-4">
                <h3 class="text-lg font-medium text-[var(--ui-secondary)]">Allgemeine Einstellungen</h3>

                <div class="space-y-4">
                    @if (in_array($bereich, ['alle', 'bewerbung'], true))
                    {{-- Duzen --}}
                    <div class="p-4 bg-[var(--ui-muted-5)] rounded-lg border border-[var(--ui-border)]/40">
                        <label class="flex items-center gap-3 cursor-pointer">
                            <input type="checkbox"
                                   wire:model="settings.use_informal_address"
                                   class="w-5 h-5 text-[var(--ui-primary)] border-[var(--ui-border)] rounded focus:ring-[var(--ui-primary)]">
                            <div>
                                <span class="text-sm font-medium text-[var(--ui-secondary)]">Informelle Anrede (Duzen)</span>
                                <p class="text-xs text-[var(--ui-muted)] mt-0.5">Bewerber und Mitarbeiter werden auf allen öffentlichen Seiten (Formulare, Terminbuchung, Portale, Verträge) geduzt</p>
                            </div>
                        </label>
                    </div>

                    {{-- Standard-Status --}}
                    <x-ui-input-select
                        :value="$settings['default_status_id'] ?? null"
                        name="settings.default_status_id"
                        label="Standard-Status für neue Bewerber"
                        :options="$this->availableStatuses"
                        optionValue="id"
                        optionLabel="name"
                        :nullable="true"
                        nullLabel="Kein Standard-Status"
                        wire:model.live="settings.default_status_id"
                    />

                    {{-- Jugendschutz: Auto-Absage unter 16 --}}
                    <x-ui-input-select
                        :value="$settings['minor_rejection_status_id'] ?? null"
                        name="settings.minor_rejection_status_id"
                        label="Jugendschutz — Status bei Auto-Absage (unter 16)"
                        :options="$this->availableStatuses"
                        optionValue="id"
                        optionLabel="name"
                        :nullable="true"
                        nullLabel="– Status wählen –"
                        wire:model.live="settings.minor_rejection_status_id"
                    />
                    @if(!empty($this->availableWhatsAppTemplates))
                        <x-ui-input-select
                            :value="$settings['minor_rejection_template_id'] ?? null"
                            name="settings.minor_rejection_template_id"
                            label="Jugendschutz — WhatsApp-Template für Auto-Absage (unter 16)"
                            :options="$this->availableWhatsAppTemplates"
                            optionValue="id"
                            optionLabel="label"
                            :nullable="true"
                            nullLabel="– Template wählen –"
                            wire:model.live="settings.minor_rejection_template_id"
                        />
                    @endif
                    <p class="text-xs text-[var(--ui-muted)] -mt-2">
                        Bewerber unter 16 werden automatisch abgesagt (Template + Status oben), Buchungen storniert.
                        16–17-Jährige landen zur Prüfung auf dem HR-Schreibtisch und kommen erst nach Freigabe in die nächste Phase.
                        Solange Template oder Status fehlen, werden auch Unter-16-Fälle auf den HR-Schreibtisch gelegt — es geht nie eine stille Absage raus.
                    </p>

                    @endif
                    @if (in_array($bereich, ['alle', 'mitarbeiter'], true))
                    {{-- SCHULUNGSZERTIFIKAT — drei Teile in dieser Reihenfolge:
                         (1) Hauptschalter, (2) WhatsApp-Template, (3) Hinweis zum Template.

                         Die Gruppe steht als Ganzes NACH dem Jugendschutz-Hinweistext, und
                         zwischen dem Jugendschutz-Select und seinem Hinweis darf nichts
                         eingeschoben werden: der Hinweis stuende dann unter einem fremden
                         Bedienelement und laese sich als dessen Erklaerung. Dasselbe gilt fuer
                         das Paar dieser Gruppe. Neues zum Zertifikat kommt UNTER den
                         Template-Hinweis, alles Uebrige unter das Ansprechpartner-Select.
                         Festgenagelt in SettingsModalCertificateToggleTest.

                         Der Schalter ist ein rohes <input type="checkbox"> wie die beiden
                         Nachbarn dieser Sektion (Duzen oben, Auto-Assign weiter unten). NICHT
                         auf x-ui-input-checkbox umstellen: das ist ein Toggle-Button, der den
                         Wert per Alpine-entangle haelt, und entangle ist hier der empfindliche
                         Weg — es bindet nur, wenn der Schluessel schon beim Seitenaufbau in
                         $settings steht (siehe Docblock von $settings in
                         ApplicantSettingsModal). Ein rohes wire:model braucht diese
                         Vorbedingung nicht. Der Schalter ist die einzige Bremse des ganzen
                         Features, also laeuft er auf dem unempfindlicheren Weg. --}}
                    <div class="p-4 bg-[var(--ui-muted-5)] rounded-lg border border-[var(--ui-border)]/40">
                        <label class="flex items-center gap-3 cursor-pointer">
                            <input type="checkbox"
                                   wire:model="settings.issue_training_certificates"
                                   class="w-5 h-5 text-[var(--ui-primary)] border-[var(--ui-border)] rounded focus:ring-[var(--ui-primary)]">
                            <div>
                                <span class="text-sm font-medium text-[var(--ui-secondary)]">Schulungszertifikate ausstellen</span>
                                <p class="text-xs text-[var(--ui-muted)] mt-0.5">
                                    Ohne Haken wird kein Zertifikat ausgestellt: bei der Absage auf dem HR-Schreibtisch
                                    erscheint der Zertifikat-Haken nicht, und die Mitarbeiter-Anlage stellt keines aus.
                                    Gilt team-weit und ist der einzige Weg, das Feature ohne Deploy an- oder abzuschalten.
                                </p>
                            </div>
                        </label>
                    </div>

                    @if(!empty($this->availableWhatsAppTemplates))
                        <x-ui-input-select
                            :value="$settings['training_certificate_wa_template_id'] ?? null"
                            name="settings.training_certificate_wa_template_id"
                            label="Schulungszertifikat — WhatsApp-Template mit Link"
                            :options="$this->availableWhatsAppTemplates"
                            optionValue="id"
                            optionLabel="label"
                            :nullable="true"
                            nullLabel="– Template wählen –"
                            wire:model.live="settings.training_certificate_wa_template_id"
                        />
                    @endif
                    {{-- Die Form der Button-URL wird aus der Route abgeleitet, nicht als getippter
                         String gepflegt: Host, Praefix und Pfad stehen damit nur an einer Stelle.
                         Der Ausdruck steht bewusst EINMAL in dieser Datei — er ist der Anker, mit
                         dem SettingsModalCertificateToggleTest die Reihenfolge der Sektion prueft.

                         ZWEI Blade-Minen sind an genau dieser Stelle schon hochgegangen,
                         Waechter ist BladeCompileIntegrityTest:
                         (1) Die PHP-Kurzform mit runden Klammern verschluckt den naechsten
                             PHP-Block der Datei und erzeugt einen 500-ParseError — deshalb
                             hier nur die Block-Form.
                         (2) Die Direktiven-Woerter fuer PHP-Bloecke duerfen in KEINEM
                             Blade-Kommentar dieser Datei als Text stehen: der Raw-Block-Regex
                             laeuft VOR dem Kommentar-Stripper, kennt keine Wortgrenze und
                             paart ein solches Wort im Kommentar mit dem Ende eines spaeteren
                             echten Blocks. Weil das Kommentar-Ende mit im Fressbereich liegt,
                             verschwindet der ganze Abschnitt spurlos und ohne Fehler aus dem
                             Kompilat — so hat ein Vorgaenger dieses Kommentars am 13.08.2026
                             den halben General-Tab samt Zweiggrenze geloescht und die
                             Bewerberliste unsichtbar gemacht. --}}
                    <p class="text-xs text-[var(--ui-muted)] -mt-2">
                        Das Template braucht einen <strong>URL-Button mit Variable an erster Position</strong>;
                        seine URL muss lauten: <code>{{ $this->metaButtonUrl }}</code>.
                        Fehlt der Button oder steht er an einer anderen Position, wird nichts versendet
                        (sonst ginge eine Nachricht ohne Link raus) und die Ablehnung meldet es.
                        Ohne Template wird das Zertifikat trotzdem ausgestellt und muss von Hand verschickt werden.
                        <br>
                        <strong>Wichtig bei einem Domainwechsel:</strong> die Basis-URL steht bei Meta und muss
                        dort nachgezogen werden — das Modul kann nicht prüfen, ob sie stimmt.
                    </p>

                    @endif
                    @if (in_array($bereich, ['alle', 'bewerbung'], true))
                    {{-- Standard-Ansprechpartner --}}
                    <x-ui-input-select
                        :value="$settings['default_contact_user_id'] ?? null"
                        name="settings.default_contact_user_id"
                        label="Standard-Ansprechpartner"
                        :options="$teamUsers"
                        optionValue="id"
                        optionLabel="name"
                        :nullable="true"
                        nullLabel="Kein Standard-Ansprechpartner"
                        wire:model.live="settings.default_contact_user_id"
                    />

                    {{-- Auto-Assign Owner --}}
                    <div class="p-4 bg-[var(--ui-muted-5)] rounded-lg border border-[var(--ui-border)]/40">
                        <label class="flex items-center gap-3 cursor-pointer">
                            <input type="checkbox"
                                   wire:model="settings.auto_assign_owner"
                                   class="w-5 h-5 text-[var(--ui-primary)] border-[var(--ui-border)] rounded focus:ring-[var(--ui-primary)]">
                            <div>
                                <span class="text-sm font-medium text-[var(--ui-secondary)]">Ersteller automatisch als Besitzer zuweisen</span>
                                <p class="text-xs text-[var(--ui-muted)] mt-0.5">Der Ersteller eines Bewerbers wird automatisch als Besitzer eingetragen</p>
                            </div>
                        </label>
                    </div>
                    @endif

                    @if (in_array($bereich, ['alle', 'mitarbeiter'], true))
                    {{-- Mitarbeiterkonto & Erinnerungen (Spec HR-Bereich 2026-10-12 §6/§7.2).
                         Rohe Checkbox wie die Nachbarn (kein x-ui-input-checkbox, KEIN Select:
                         Select-Speicherfehler). Zahlen als x-ui-input-text type=number wie der Mindestlohn. --}}
                    @php
                        $serverRiegelZu = !(bool) config('recruiting.konto.weg4_aktiv', false);
                    @endphp
                    <div class="space-y-4 border-t border-[var(--ui-border)]/40 pt-4">
                        <h4 class="text-sm font-semibold text-[var(--ui-secondary)]">Mitarbeiterkonto &amp; Erinnerungen</h4>
                        <div class="p-4 bg-[var(--ui-muted-5)] rounded-lg border border-[var(--ui-border)]/40">
                            <label class="flex items-center gap-3 cursor-pointer">
                                <input type="checkbox"
                                       wire:model="settings.konto_notfall_weg_aktiv"
                                       class="w-5 h-5 text-[var(--ui-primary)] border-[var(--ui-border)] rounded focus:ring-[var(--ui-primary)]">
                                <div>
                                    <span class="text-sm font-medium text-[var(--ui-secondary)]">Notfallweg ‚Nummer und Passwort verloren‘ erlauben</span>
                                    <p class="text-xs text-[var(--ui-muted)] mt-0.5">
                                        Anträge erscheinen unter HR-Schreibtisch → Mitarbeiter → Konto-Anträge und werden nach 24 Stunden wirksam,
                                        wenn niemand stoppt. Nur einschalten, wenn verabredet ist, wer die Liste täglich ansieht.
                                    </p>
                                    @if ($serverRiegelZu)
                                        <p class="text-xs text-[var(--ui-muted)] mt-1">Auf dem Server noch abgeschaltet (RECRUITING_KONTO_WEG4_AKTIV) — der Haken wirkt erst danach.</p>
                                    @endif
                                </div>
                            </label>
                        </div>
                        <x-ui-input-text
                            name="settings.hr_erinnert_tage"
                            label="„Erinnert, aber keine Reaktion“ ab (Tage nach der Erinnerung)"
                            wire:model="settings.hr_erinnert_tage"
                            type="number"
                            step="1"
                            min="1"
                            max="60"
                            placeholder="5"
                            hint="Ab so vielen Tagen ohne Reaktion erscheint der Mensch auf dem HR-Schreibtisch (1–60)."
                        />
                        <x-ui-input-text
                            name="settings.hr_kontaktiert_ruhe_tage"
                            label="Ruhezeit nach „Kontaktiert“ (Tage)"
                            wire:model="settings.hr_kontaktiert_ruhe_tage"
                            type="number"
                            step="1"
                            min="1"
                            max="30"
                            placeholder="3"
                            hint="So lange ruht die Zeile nach einem Anruf; ist danach noch etwas offen, kommt sie zurück (1–30)."
                        />
                    </div>
                    @endif
                </div>
            </div>

            @elseif($activeTab === 'service-hours')
            {{-- Service-Zeiten --}}
            <div class="space-y-4">
                <div class="flex items-center justify-between">
                    <h3 class="text-lg font-medium text-[var(--ui-secondary)]">Service Hours</h3>
                    <x-ui-button variant="primary-outline" size="sm" wire:click="toggleServiceHoursForm">
                        {{ $showServiceHoursForm ? 'Abbrechen' : '+ Service Hours hinzufügen' }}
                    </x-ui-button>
                </div>

                @if($showServiceHoursForm)
                    <div class="bg-[var(--ui-muted-5)] p-4 rounded-lg space-y-4 border border-[var(--ui-border)]/60">
                        <x-ui-form-grid :cols="2" :gap="4">
                            <x-ui-input-text
                                name="newServiceZeit.name"
                                label="Name"
                                wire:model="newServiceZeit.name"
                                placeholder="z. B. Mo-Fr 9-17 Uhr"
                                required
                                :errorKey="'newServiceZeit.name'"
                            />

                            <x-ui-input-text
                                name="newServiceZeit.description"
                                label="Beschreibung"
                                wire:model="newServiceZeit.description"
                                placeholder="Optionale Beschreibung"
                                :errorKey="'newServiceZeit.description'"
                            />
                        </x-ui-form-grid>

                        <div class="flex items-center gap-4">
                            <label class="flex items-center gap-2 cursor-pointer">
                                <input type="checkbox"
                                       wire:model="newServiceZeit.is_active"
                                       class="w-4 h-4 text-[var(--ui-primary)] border-[var(--ui-border)] rounded focus:ring-[var(--ui-primary)]">
                                <span class="text-sm text-[var(--ui-secondary)]">Aktiv</span>
                            </label>

                            <label class="flex items-center gap-2 cursor-pointer">
                                <input type="checkbox"
                                       wire:model="newServiceZeit.use_auto_messages"
                                       class="w-4 h-4 text-[var(--ui-primary)] border-[var(--ui-border)] rounded focus:ring-[var(--ui-primary)]">
                                <span class="text-sm text-[var(--ui-secondary)]">Auto-Nachrichten verwenden</span>
                            </label>
                        </div>

                        {{-- Service Hours Zeitplan --}}
                        <div class="space-y-3">
                            <h4 class="text-sm font-medium text-[var(--ui-secondary)]">Öffnungszeiten</h4>
                            <div class="space-y-2">
                                @foreach(['Montag', 'Dienstag', 'Mittwoch', 'Donnerstag', 'Freitag', 'Samstag', 'Sonntag'] as $index => $dayName)
                                    @php
                                        $dayIndex = $index === 6 ? 0 : $index + 1;
                                    @endphp
                                    <div class="flex items-center justify-between p-3 bg-[var(--ui-surface)] border border-[var(--ui-border)]/40">
                                        <div class="flex items-center gap-3 flex-1">
                                            <label class="flex items-center gap-2 cursor-pointer">
                                                <input type="checkbox"
                                                       wire:model="newServiceZeit.service_hours.{{ $index }}.enabled"
                                                       class="w-4 h-4 text-[var(--ui-primary)] border-[var(--ui-border)] rounded focus:ring-[var(--ui-primary)]">
                                                <span class="text-sm font-medium text-[var(--ui-secondary)] w-24">{{ $dayName }}</span>
                                            </label>
                                        </div>
                                        <div class="flex items-center gap-2">
                                            <input type="time"
                                                   wire:model="newServiceZeit.service_hours.{{ $index }}.start"
                                                   class="px-3 py-1.5 text-sm border border-[var(--ui-border)] rounded-md bg-[var(--ui-surface)] text-[var(--ui-secondary)] focus:outline-none focus:ring-2 focus:ring-[var(--ui-primary)]/20 focus:border-[var(--ui-primary)]">
                                            <span class="text-sm text-[var(--ui-muted)]">bis</span>
                                            <input type="time"
                                                   wire:model="newServiceZeit.service_hours.{{ $index }}.end"
                                                   class="px-3 py-1.5 text-sm border border-[var(--ui-border)] rounded-md bg-[var(--ui-surface)] text-[var(--ui-secondary)] focus:outline-none focus:ring-2 focus:ring-[var(--ui-primary)]/20 focus:border-[var(--ui-primary)]">
                                        </div>
                                        <input type="hidden"
                                               wire:model="newServiceZeit.service_hours.{{ $index }}.day"
                                               value="{{ $dayIndex }}">
                                    </div>
                                @endforeach
                            </div>
                        </div>

                        @if($newServiceZeit['use_auto_messages'])
                            <div class="space-y-4">
                                <x-ui-input-textarea
                                    name="newServiceZeit.auto_message_inside"
                                    label="Nachricht während Service-Zeit"
                                    wire:model="newServiceZeit.auto_message_inside"
                                    rows="2"
                                    placeholder="z. B. Vielen Dank für Ihre Bewerbung. Wir melden uns innerhalb der nächsten 2 Stunden."
                                    :errorKey="'newServiceZeit.auto_message_inside'"
                                />

                                <x-ui-input-textarea
                                    name="newServiceZeit.auto_message_outside"
                                    label="Nachricht außerhalb Service-Zeit"
                                    wire:model="newServiceZeit.auto_message_outside"
                                    rows="2"
                                    placeholder="z. B. Vielen Dank für Ihre Bewerbung. Wir bearbeiten sie am nächsten Werktag."
                                    :errorKey="'newServiceZeit.auto_message_outside'"
                                />
                            </div>
                        @endif

                        <div class="d-flex justify-end">
                            <x-ui-button variant="success" size="sm" wire:click="addServiceHours">
                                Service Hours hinzufügen
                            </x-ui-button>
                        </div>
                    </div>
                @endif

                {{-- Bestehende Service Hours --}}
                <div class="space-y-2">
                    @forelse($serviceHours as $serviceHour)
                        <div class="flex items-center justify-between p-3 bg-[var(--ui-surface)] border border-[var(--ui-border)]/40">
                            <div class="flex items-center gap-3 flex-1 min-w-0">
                                <div class="w-3 h-3 rounded-full flex-shrink-0 {{ $serviceHour->is_active ? 'bg-[var(--ui-success)]' : 'bg-[var(--ui-muted)]' }}"></div>
                                <div class="flex-1 min-w-0">
                                    <div class="text-sm font-medium text-[var(--ui-secondary)]">{{ $serviceHour->name }}</div>
                                    @if($serviceHour->description)
                                        <div class="text-xs text-[var(--ui-muted)] mt-0.5">{{ $serviceHour->description }}</div>
                                    @endif
                                    <div class="text-xs text-[var(--ui-muted)] mt-1">
                                        {{ $serviceHour->getFormattedSchedule() }}
                                    </div>
                                    @if($serviceHour->use_auto_messages)
                                        <div class="text-xs text-[var(--ui-primary)] mt-1">Auto-Nachrichten aktiv</div>
                                    @endif
                                </div>
                            </div>
                            <button wire:click="deleteServiceHours({{ $serviceHour->id }})"
                                    class="text-[var(--ui-danger)] hover:text-[var(--ui-danger)]/80 transition-colors flex-shrink-0 ml-3"
                                    title="Löschen">
                                @svg('heroicon-o-trash', 'w-4 h-4')
                            </button>
                        </div>
                    @empty
                        <div class="text-center py-8 text-[var(--ui-muted)]">
                            <p class="text-sm">Noch keine Service Hours definiert</p>
                        </div>
                    @endforelse
                </div>
            </div>
            @elseif($activeTab === 'auto-pilot')
            {{-- AutoPilot --}}
            <div class="space-y-4">
                <h3 class="text-lg font-medium text-[var(--ui-secondary)]">AutoPilot-Einstellungen</h3>
                <p class="text-xs text-[var(--ui-muted)]">Diese Werte gelten als Team-Standard. Einzelne Stellen können eigene Overrides konfigurieren.</p>

                <div class="space-y-4">
                    {{-- Enabled --}}
                    <div class="p-4 bg-[var(--ui-muted-5)] rounded-lg border border-[var(--ui-border)]/40">
                        <label class="flex items-center gap-3 cursor-pointer">
                            <input type="checkbox"
                                   wire:model="settings.auto_pilot_enabled"
                                   class="w-5 h-5 text-[var(--ui-primary)] border-[var(--ui-border)] rounded focus:ring-[var(--ui-primary)]">
                            <div>
                                <span class="text-sm font-medium text-[var(--ui-secondary)]">AutoPilot aktiviert</span>
                                <p class="text-xs text-[var(--ui-muted)] mt-0.5">Neue Bewerbungen werden automatisch per Template/Email kontaktiert</p>
                            </div>
                        </label>
                    </div>

                    {{-- Auto-Start AutoPilot --}}
                    @php
                        $templatesConfigured = !empty($settings['auto_pilot_wa_initial_template_id']) && !empty($settings['auto_pilot_wa_reminder_template_id']);
                    @endphp
                    <div class="p-4 bg-[var(--ui-muted-5)] rounded-lg border border-[var(--ui-border)]/40">
                        <label class="flex items-center gap-3 {{ $templatesConfigured ? 'cursor-pointer' : 'opacity-50 cursor-not-allowed' }}">
                            <input type="checkbox"
                                   wire:model="settings.auto_start_auto_pilot"
                                   {{ $templatesConfigured ? '' : 'disabled' }}
                                   class="w-5 h-5 text-[var(--ui-primary)] border-[var(--ui-border)] rounded focus:ring-[var(--ui-primary)]">
                            <div>
                                <span class="text-sm font-medium text-[var(--ui-secondary)]">AutoPilot automatisch starten</span>
                                <p class="text-xs text-[var(--ui-muted)] mt-0.5">AutoPilot wird nach erfolgreicher Enrichment automatisch aktiviert</p>
                                @if(!$templatesConfigured)
                                    <p class="text-xs text-[var(--ui-danger)] mt-1">Beide WhatsApp-Templates müssen konfiguriert sein</p>
                                @endif
                            </div>
                        </label>
                    </div>

                    {{-- Channel Priority --}}
                    <div>
                        <label class="block text-sm font-medium text-[var(--ui-secondary)] mb-1">Kanal-Priorität</label>
                        <select wire:model="settings.auto_pilot_channel_priority"
                                class="w-full px-3 py-2 text-sm border border-[var(--ui-border)] rounded-md bg-[var(--ui-surface)] text-[var(--ui-secondary)] focus:outline-none focus:ring-2 focus:ring-[var(--ui-primary)]/20 focus:border-[var(--ui-primary)]">
                            <option value="whatsapp_first">WhatsApp bevorzugt (Fallback Email)</option>
                            <option value="email_first">Email bevorzugt (Fallback WhatsApp)</option>
                            <option value="whatsapp_only">Nur WhatsApp</option>
                            <option value="email_only">Nur Email</option>
                        </select>
                    </div>

                    {{-- WA Account --}}
                    @if(!empty($this->availableWhatsAppAccounts))
                        <x-ui-input-select
                            :value="$settings['auto_pilot_wa_account_id'] ?? null"
                            name="settings.auto_pilot_wa_account_id"
                            label="WhatsApp Account"
                            :options="$this->availableWhatsAppAccounts"
                            optionValue="id"
                            optionLabel="label"
                            :nullable="true"
                            nullLabel="– Account wählen –"
                            wire:model.live="settings.auto_pilot_wa_account_id"
                        />
                    @endif

                    {{-- WA Templates --}}
                    @if(!empty($this->availableWhatsAppTemplates))
                        <x-ui-input-select
                            :value="$settings['auto_pilot_wa_initial_template_id'] ?? null"
                            name="settings.auto_pilot_wa_initial_template_id"
                            label="WhatsApp Template — Erstkontakt"
                            :options="$this->availableWhatsAppTemplates"
                            optionValue="id"
                            optionLabel="label"
                            :nullable="true"
                            nullLabel="– Template wählen –"
                            wire:model.live="settings.auto_pilot_wa_initial_template_id"
                        />

                        <x-ui-input-select
                            :value="$settings['auto_pilot_wa_reminder_template_id'] ?? null"
                            name="settings.auto_pilot_wa_reminder_template_id"
                            label="WhatsApp Template — Erinnerung"
                            :options="$this->availableWhatsAppTemplates"
                            optionValue="id"
                            optionLabel="label"
                            :nullable="true"
                            nullLabel="– Template wählen –"
                            wire:model.live="settings.auto_pilot_wa_reminder_template_id"
                        />
                    @else
                        <div class="p-3 bg-[var(--ui-muted-5)] rounded-lg border border-[var(--ui-border)]/40 text-sm text-[var(--ui-muted)]">
                            Keine WhatsApp Templates verfügbar. Templates werden über die WhatsApp-Integration synchronisiert.
                        </div>
                    @endif

                    {{-- Interview Booking Template --}}
                    @if(!empty($this->availableWhatsAppTemplates))
                        <x-ui-input-select
                            :value="$settings['interview_booking_wa_template_id'] ?? null"
                            name="settings.interview_booking_wa_template_id"
                            label="WhatsApp Template — Interview Buchung"
                            :options="$this->availableWhatsAppTemplates"
                            optionValue="id"
                            optionLabel="label"
                            :nullable="true"
                            nullLabel="– Template wählen –"
                            wire:model.live="settings.interview_booking_wa_template_id"
                        />
                        <p class="text-xs text-[var(--ui-muted)] -mt-2">Wird automatisch gesendet wenn alle Phasen abgeschlossen sind. Der Interview-Buchungslink wird als URL-Button übergeben.</p>
                    @endif

                    {{-- Interview Waitlist Template (Termin frei geworden) --}}
                    @if(!empty($this->availableWhatsAppTemplates))
                        <x-ui-input-select
                            :value="$settings['interview_waitlist_wa_template_id'] ?? null"
                            name="settings.interview_waitlist_wa_template_id"
                            label="WhatsApp Template — Termin frei geworden (Warteliste)"
                            :options="$this->availableWhatsAppTemplates"
                            optionValue="id"
                            optionLabel="label"
                            :nullable="true"
                            nullLabel="– Template wählen –"
                            wire:model.live="settings.interview_waitlist_wa_template_id"
                        />
                        <p class="text-xs text-[var(--ui-muted)] -mt-2">Wird an wartende Bewerber gesendet, sobald in einem ihrer Wunschorte ein Schulungstermin frei wird. Der Buchungslink wird als URL-Button übergeben.</p>
                    @endif

                    {{-- Termin-Warteliste Template (Platz im Termin frei, Dauerabo) --}}
                    @if(!empty($this->availableWhatsAppTemplates))
                        <x-ui-input-select
                            :value="$settings['interview_waitlist_termin_wa_template_id'] ?? null"
                            name="settings.interview_waitlist_termin_wa_template_id"
                            label="WhatsApp Template — Platz im Termin frei (Termin-Warteliste)"
                            :options="$this->availableWhatsAppTemplates"
                            optionValue="id"
                            optionLabel="label"
                            :nullable="true"
                            nullLabel="– Template wählen –"
                            wire:model.live="settings.interview_waitlist_termin_wa_template_id"
                        />
                        <p class="text-xs text-[var(--ui-muted)] -mt-2">Wird an Termin-Abonnenten gesendet, sobald in ihrem konkreten Termin ein Platz frei wird. Unterstützt die Variablen name und termin ("Samstag, 25. Juli 2026 um 15:00 Uhr"). Ohne Auswahl greift das generische Warteliste-Template.</p>
                    @endif

                    {{-- Kampagne „Neue Termine" — Template A: Bewerbung vervollständigen (Formular-Link) --}}
                    @if(!empty($this->availableWhatsAppTemplates))
                        <x-ui-input-select
                            :value="$settings['campaign_form_wa_template_id'] ?? null"
                            name="settings.campaign_form_wa_template_id"
                            label="WhatsApp Template — Neue Termine, Bewerbung vervollständigen (Kampagne A)"
                            :options="$this->availableWhatsAppTemplates"
                            optionValue="id"
                            optionLabel="label"
                            :nullable="true"
                            nullLabel="– Template wählen –"
                            wire:model.live="settings.campaign_form_wa_template_id"
                        />
                        <p class="text-xs text-[var(--ui-muted)] -mt-2">Geht aus der Statistik („Ohne Termin") an Bewerber, deren Bewerbung noch unvollständig ist. URL-Button muss auf <code>/form/@verbatim{{1}}@endverbatim</code> zeigen.</p>
                    @endif

                    {{-- Kampagne „Neue Termine" — Template B: Terminauswahl (Buchungs-Link) --}}
                    @if(!empty($this->availableWhatsAppTemplates))
                        <x-ui-input-select
                            :value="$settings['campaign_booking_wa_template_id'] ?? null"
                            name="settings.campaign_booking_wa_template_id"
                            label="WhatsApp Template — Neue Termine, Terminauswahl (Kampagne B)"
                            :options="$this->availableWhatsAppTemplates"
                            optionValue="id"
                            optionLabel="label"
                            :nullable="true"
                            nullLabel="– Template wählen –"
                            wire:model.live="settings.campaign_booking_wa_template_id"
                        />
                        <p class="text-xs text-[var(--ui-muted)] -mt-2">Geht aus der Statistik („Ohne Termin") an Bewerber, die nur noch einen Termin brauchen. URL-Button muss auf <code>/recruiting/interviews/@verbatim{{1}}@endverbatim</code> zeigen.</p>
                    @endif

                    {{-- Kampagne „Schulung voll" — freie Termine an Bewerber der Ausschreibung eines ausgebuchten Termins --}}
                    @if(!empty($this->availableWhatsAppTemplates))
                        <x-ui-input-select
                            :value="$settings['campaign_full_training_wa_template_id'] ?? null"
                            name="settings.campaign_full_training_wa_template_id"
                            label="WhatsApp Template — Schulung voll, freie Termine"
                            :options="$this->availableWhatsAppTemplates"
                            optionValue="id"
                            optionLabel="label"
                            :nullable="true"
                            nullLabel="– Template wählen –"
                            wire:model.live="settings.campaign_full_training_wa_template_id"
                        />
                        <p class="text-xs text-[var(--ui-muted)] -mt-2">Geht aus der Statistik (Schulungstermine, Pille „ohne Termin" an einem ausgebuchten Termin) an Bewerber der Ausschreibung, die noch keinen Termin haben — nur ab dem Buchungsschritt. URL-Button muss auf <code>/recruiting/interviews/@verbatim{{1}}@endverbatim</code> zeigen. Ohne Auswahl greift das Template „Terminauswahl (Kampagne B)".</p>
                    @endif

                    {{-- Sammelversand „ohne Einsatz" — Nachfrage an Schulungsteilnehmer ohne Zuweisung --}}
                    @if(!empty($this->availableWhatsAppTemplates))
                        <x-ui-input-select
                            :value="$settings['no_assignment_campaign_wa_template_id'] ?? null"
                            name="settings.no_assignment_campaign_wa_template_id"
                            label="WhatsApp Template — Nachfrage bei Teilnehmern ohne Einsatz"
                            :options="$this->availableWhatsAppTemplates"
                            optionValue="id"
                            optionLabel="label"
                            :nullable="true"
                            nullLabel="– Template wählen –"
                            wire:model.live="settings.no_assignment_campaign_wa_template_id"
                        />
                        <p class="text-xs text-[var(--ui-muted)] -mt-2">Geht aus der Schulungs-Detailansicht („ohne Einsatz") an Teilnehmer, die nach der Schulung nie in einen Einsatz gekommen sind. Darf außer dem Vornamen keine Variable und keinen URL-Button mit Variable enthalten.</p>
                    @endif

                    {{-- Contract Portal Template --}}
                    @if(!empty($this->availableWhatsAppTemplates))
                        <x-ui-input-select
                            :value="$settings['contract_wa_template_id'] ?? null"
                            name="settings.contract_wa_template_id"
                            label="WhatsApp Template — Vertrags-Portal"
                            :options="$this->availableWhatsAppTemplates"
                            optionValue="id"
                            optionLabel="label"
                            :nullable="true"
                            nullLabel="– Template wählen –"
                            wire:model.live="settings.contract_wa_template_id"
                        />
                        <p class="text-xs text-[var(--ui-muted)] -mt-2">Wird beim Klick auf "Portal per WhatsApp senden" genutzt. Der Portal-Link (Übersicht aller zugewiesenen Verträge zum Unterschreiben) wird als URL-Button-Parameter übergeben. Ohne Konfiguration fällt der Versand auf einen Kopier-Link zurück.</p>
                    @endif

                    {{-- Employee Portal Template (neuer kombinierter Flow) --}}
                    @if(!empty($this->availableWhatsAppTemplates))
                        <x-ui-input-select
                            :value="$settings['employee_portal_wa_template_id'] ?? null"
                            name="settings.employee_portal_wa_template_id"
                            label="WhatsApp Template — Mitarbeiter-Portal"
                            :options="$this->availableWhatsAppTemplates"
                            optionValue="id"
                            optionLabel="label"
                            :nullable="true"
                            nullLabel="– Template wählen –"
                            wire:model.live="settings.employee_portal_wa_template_id"
                        />
                        <p class="text-xs text-[var(--ui-muted)] -mt-2">Wird beim Klick auf "Portallink versenden" (Schulungsnachbereitung) und beim HR-Backend-Resend genutzt. Sendet den MA-Portal-Link nach Vertragsversand. Vertrags-WA wird in diesem Flow unterdrueckt – der MA sieht die Vertraege direkt im Portal.</p>
                    @endif

                    {{-- Enrichment Template --}}
                    <div class="pt-4 mt-4 border-t border-[var(--ui-border)]/40">
                        <h4 class="text-sm font-medium text-[var(--ui-secondary)] mb-3">Enrichment</h4>

                        <div class="space-y-4">
                            <div class="p-4 bg-[var(--ui-muted-5)] rounded-lg border border-[var(--ui-border)]/40">
                                <label class="flex items-center gap-3 cursor-pointer">
                                    <input type="checkbox"
                                           wire:model.live="settings.send_initial_whatsapp_template"
                                           class="w-5 h-5 text-[var(--ui-primary)] border-[var(--ui-border)] rounded focus:ring-[var(--ui-primary)]">
                                    <div>
                                        <span class="text-sm font-medium text-[var(--ui-secondary)]">WhatsApp-Template nach Enrichment senden</span>
                                        <p class="text-xs text-[var(--ui-muted)] mt-0.5">Sendet ein Template direkt nach der Datenextraktion, noch bevor der AutoPilot startet</p>
                                    </div>
                                </label>
                            </div>

                            @if(!empty($settings['send_initial_whatsapp_template']) && !empty($this->availableWhatsAppTemplates))
                                <x-ui-input-select
                                    :value="$settings['enrichment_wa_template_id'] ?? null"
                                    name="settings.enrichment_wa_template_id"
                                    label="WhatsApp Template — nach Enrichment"
                                    :options="$this->availableWhatsAppTemplates"
                                    optionValue="id"
                                    optionLabel="label"
                                    :nullable="true"
                                    nullLabel="– Template wählen –"
                                    wire:model.live="settings.enrichment_wa_template_id"
                                />
                            @endif
                        </div>
                    </div>

                    {{-- Reminder Interval --}}
                    <div>
                        <label class="block text-sm font-medium text-[var(--ui-secondary)] mb-1">Erinnerungsintervall (Stunden)</label>
                        <input type="number"
                               wire:model="settings.auto_pilot_reminder_interval_hours"
                               min="1" max="168"
                               class="w-full px-3 py-2 text-sm border border-[var(--ui-border)] rounded-md bg-[var(--ui-surface)] text-[var(--ui-secondary)] focus:outline-none focus:ring-2 focus:ring-[var(--ui-primary)]/20 focus:border-[var(--ui-primary)]">
                        <p class="text-xs text-[var(--ui-muted)] mt-1">Wie viele Stunden zwischen Erinnerungen gewartet wird</p>
                    </div>

                    {{-- Max Reminders --}}
                    <div>
                        <label class="block text-sm font-medium text-[var(--ui-secondary)] mb-1">Max. Erinnerungen</label>
                        <input type="number"
                               wire:model="settings.auto_pilot_max_reminders"
                               min="1" max="10"
                               class="w-full px-3 py-2 text-sm border border-[var(--ui-border)] rounded-md bg-[var(--ui-surface)] text-[var(--ui-secondary)] focus:outline-none focus:ring-2 focus:ring-[var(--ui-primary)]/20 focus:border-[var(--ui-primary)]">
                        <p class="text-xs text-[var(--ui-muted)] mt-1">Nach Erreichen des Maximums wird der Status auf "Prüfung erforderlich" gesetzt</p>
                    </div>
                </div>
            </div>

            @elseif($activeTab === 'sources')
            {{-- Eingangs-Quellen --}}
            <div class="space-y-4">
                <div>
                    <h3 class="text-lg font-medium text-[var(--ui-secondary)]">Eingangs-Quellen</h3>
                    <p class="text-sm text-[var(--ui-muted)] mt-1">
                        Pflege hier von welchen Plattformen Bewerbungen kommen. Beim Eingang wird der Sender automatisch erkannt und der Bewerber der passenden Quelle zugeordnet.
                    </p>
                    <p class="text-xs text-[var(--ui-muted)] mt-1">
                        Pattern-Beispiele: <code>@indeedemail.com</code> (Domain) oder <code>website@mitarbeiter.rheingedeck.de</code> (volle Adresse). Spezifischere Patterns gewinnen.
                    </p>
                </div>

                <div class="flex justify-end">
                    <x-ui-button variant="primary-outline" size="sm" wire:click="toggleSourceForm">
                        {{ $showSourceForm ? 'Abbrechen' : ($editingSourceId ? 'Bearbeiten abbrechen' : '+ Neue Quelle anlegen') }}
                    </x-ui-button>
                </div>

                @if($showSourceForm)
                    <div class="bg-[var(--ui-muted-5)] p-4 rounded-lg space-y-4 border border-[var(--ui-border)]/60">
                        <x-ui-form-grid :cols="2" :gap="4">
                            <x-ui-input-text
                                name="newSource.name"
                                label="Name"
                                wire:model="newSource.name"
                                placeholder="z.B. INDEED, Webseite, Kleinanzeigen"
                                required
                                :errorKey="'newSource.name'"
                            />
                            <x-ui-input-text
                                name="newSource.url"
                                label="URL (optional)"
                                wire:model="newSource.url"
                                placeholder="https://de.indeed.com"
                                :errorKey="'newSource.url'"
                            />
                        </x-ui-form-grid>

                        <x-ui-input-text
                            name="newSource.match_pattern"
                            label="Match-Pattern (Sender-Adresse)"
                            wire:model="newSource.match_pattern"
                            placeholder="@indeedemail.com  oder  website@mitarbeiter.rheingedeck.de"
                            required
                            :errorKey="'newSource.match_pattern'"
                            hint="Substring-Match auf den FROM-Header. Längere/spezifischere Patterns gewinnen vor kürzeren."
                        />

                        <div class="flex items-center gap-6">
                            <label class="flex items-center gap-2 cursor-pointer">
                                <input type="checkbox"
                                       wire:model="newSource.is_active"
                                       class="w-4 h-4 text-[var(--ui-primary)] border-[var(--ui-border)] rounded focus:ring-[var(--ui-primary)]">
                                <span class="text-sm text-[var(--ui-secondary)]">Aktiv</span>
                            </label>

                            <div class="flex items-center gap-2">
                                <label class="text-sm text-[var(--ui-secondary)]">Priorität</label>
                                <input type="number"
                                       wire:model="newSource.priority"
                                       min="1" max="1000"
                                       class="w-20 px-2 py-1 text-sm border border-[var(--ui-border)] rounded-md bg-[var(--ui-surface)] text-[var(--ui-secondary)] focus:outline-none focus:ring-2 focus:ring-[var(--ui-primary)]/20 focus:border-[var(--ui-primary)]">
                                <span class="text-xs text-[var(--ui-muted)]">(kleiner = wichtiger)</span>
                            </div>
                        </div>

                        <div class="flex justify-end">
                            <x-ui-button variant="success" size="sm" wire:click="saveSource">
                                {{ $editingSourceId ? 'Änderungen speichern' : 'Quelle anlegen' }}
                            </x-ui-button>
                        </div>
                    </div>
                @endif

                @if(empty($sourcePlatforms))
                    <div class="text-center py-8 text-[var(--ui-muted)] text-sm border border-dashed border-[var(--ui-border)]/40 rounded-lg">
                        Noch keine Eingangs-Quellen definiert. Lege oben eine an, um eingehende Bewerbungen automatisch zuzuordnen.
                    </div>
                @else
                    <div class="border border-[var(--ui-border)]/60 rounded-lg overflow-hidden">
                        <table class="w-full text-sm">
                            <thead class="bg-[var(--ui-muted-5)] text-xs uppercase text-[var(--ui-muted)]">
                                <tr>
                                    <th class="px-3 py-2 text-left font-medium">Name</th>
                                    <th class="px-3 py-2 text-left font-medium">URL</th>
                                    <th class="px-3 py-2 text-left font-medium">Pattern</th>
                                    <th class="px-3 py-2 text-center font-medium">Prio</th>
                                    <th class="px-3 py-2 text-center font-medium">Aktiv</th>
                                    <th class="px-3 py-2 text-right font-medium">Aktionen</th>
                                </tr>
                            </thead>
                            <tbody class="divide-y divide-[var(--ui-border)]/40">
                                @foreach($sourcePlatforms as $source)
                                    <tr class="hover:bg-[var(--ui-muted-5)]">
                                        <td class="px-3 py-2 font-medium text-[var(--ui-secondary)]">{{ $source['name'] }}</td>
                                        <td class="px-3 py-2 text-[var(--ui-muted)]">
                                            @if(!empty($source['url']))
                                                <a href="{{ $source['url'] }}" target="_blank" rel="noopener" class="text-[var(--ui-primary)] hover:underline">{{ $source['url'] }}</a>
                                            @else
                                                –
                                            @endif
                                        </td>
                                        <td class="px-3 py-2 font-mono text-xs text-[var(--ui-secondary)]">{{ $source['match_pattern'] }}</td>
                                        <td class="px-3 py-2 text-center text-[var(--ui-muted)]">{{ $source['priority'] }}</td>
                                        <td class="px-3 py-2 text-center">
                                            <button wire:click="toggleSourceActive({{ $source['id'] }})" class="inline-flex">
                                                @if($source['is_active'])
                                                    <span class="inline-block w-2.5 h-2.5 rounded-full bg-emerald-500"></span>
                                                @else
                                                    <span class="inline-block w-2.5 h-2.5 rounded-full bg-gray-300"></span>
                                                @endif
                                            </button>
                                        </td>
                                        <td class="px-3 py-2 text-right space-x-2">
                                            <button wire:click="editSource({{ $source['id'] }})"
                                                    class="text-xs text-[var(--ui-primary)] hover:underline">Bearbeiten</button>
                                            <button wire:click="deleteSource({{ $source['id'] }})"
                                                    wire:confirm="Wirklich löschen?"
                                                    class="text-xs text-red-600 hover:underline">Löschen</button>
                                        </td>
                                    </tr>
                                @endforeach
                            </tbody>
                        </table>
                    </div>
                @endif
            </div>
            @elseif($activeTab === 'intake-channels')
            {{-- Eingangskanäle --}}
            <div class="space-y-4">
                <div>
                    <h3 class="text-lg font-medium text-[var(--ui-secondary)]">Eingangskanäle</h3>
                    <p class="text-sm text-[var(--ui-muted)] mt-1">
                        Lege fest, auf welchen Kanälen Bewerbungen eingehen. Nur markierte Kanäle erzeugen Bewerber. Optional kann pro Kanal eine Fallback-Ausschreibung gesetzt werden, die greift, wenn keine automatische Zuordnung möglich ist.
                    </p>
                </div>

                @if(empty($intakeChannels))
                    <div class="text-center py-8 text-[var(--ui-muted)] text-sm border border-dashed border-[var(--ui-border)]/40 rounded-lg">
                        Keine CRM-Kanäle für dieses Team gefunden.
                    </div>
                @else
                    <div class="border border-[var(--ui-border)]/60 rounded-lg overflow-hidden">
                        <table class="w-full text-sm">
                            <thead class="bg-[var(--ui-muted-5)] text-xs uppercase text-[var(--ui-muted)]">
                                <tr>
                                    <th class="px-3 py-2 text-left font-medium">Kanal</th>
                                    <th class="px-3 py-2 text-left font-medium">Typ</th>
                                    <th class="px-3 py-2 text-center font-medium">Bewerbungs-Eingang</th>
                                    <th class="px-3 py-2 text-left font-medium">Fallback-Ausschreibung</th>
                                </tr>
                            </thead>
                            <tbody class="divide-y divide-[var(--ui-border)]/40">
                                @foreach($intakeChannels as $channel)
                                    <tr class="hover:bg-[var(--ui-muted-5)]">
                                        <td class="px-3 py-2 font-medium text-[var(--ui-secondary)]">{{ $channel['name'] }}</td>
                                        <td class="px-3 py-2 text-[var(--ui-muted)] text-xs">{{ $channel['type'] }}</td>
                                        <td class="px-3 py-2 text-center">
                                            <input type="checkbox"
                                                   wire:click="toggleIntakeChannel({{ $channel['channel_id'] }})"
                                                   @checked($channel['is_intake'])
                                                   class="w-4 h-4 text-[var(--ui-primary)] border-[var(--ui-border)] rounded focus:ring-[var(--ui-primary)] cursor-pointer">
                                        </td>
                                        <td class="px-3 py-2">
                                            @if($channel['is_intake'])
                                                @php
                                                    $currentPostingId = $channel['default_posting_id'];
                                                @endphp
                                                <select
                                                    wire:change="setIntakeDefaultPosting({{ $channel['channel_id'] }}, $event.target.value)"
                                                    class="w-full px-2 py-1 text-sm border border-[var(--ui-border)] rounded-md bg-[var(--ui-surface)] text-[var(--ui-secondary)] focus:outline-none focus:ring-2 focus:ring-[var(--ui-primary)]/20 focus:border-[var(--ui-primary)]">
                                                    <option value="" @selected($currentPostingId === null)>— keine —</option>
                                                    @foreach($this->openPostings as $posting)
                                                        <option value="{{ $posting['id'] }}" @selected($currentPostingId == $posting['id'])>{{ $posting['title'] }}</option>
                                                    @endforeach
                                                </select>
                                            @else
                                                <span class="text-xs text-[var(--ui-muted)]">–</span>
                                            @endif
                                        </td>
                                    </tr>
                                @endforeach
                            </tbody>
                        </table>
                    </div>
                @endif
            </div>
            @elseif($activeTab === 'payroll')
            {{-- Lohnbuchhaltung: welche Felder sollen als lohnrelevant getrackt werden? --}}
            <div class="space-y-4">
                @if (in_array($bereich, ['alle', 'mitarbeiter'], true))
                <h3 class="text-lg font-medium text-[var(--ui-secondary)]">Lohnrelevante Felder</h3>
                <p class="text-sm text-[var(--ui-muted)]">
                    Aenderungen an den hier ausgewaehlten Mitarbeiter-Feldern werden auf der Seite
                    <em>Lohnrelevante Aenderungen</em> gesammelt und koennen als CSV an die Lohnbuchhaltung
                    uebergeben werden. Initiale Befuellung (leer → Wert) wird nicht getrackt.
                </p>

                {{-- Lohn (Sebastian 19.10.2026): Mindestlohn RG editierbar, EG 1 nur lesend —
                     der Tarif hat datierte Stufen und steht im Code (EntgeltgruppeEins),
                     ein frei editierbarer Wert ohne Datum stuende im April 2027 falsch da. --}}
                <div class="p-4 bg-[var(--ui-muted-5)] rounded-lg border border-[var(--ui-border)]/40 space-y-4">
                    <div class="text-sm font-medium text-[var(--ui-secondary)]">Lohn</div>

                    {{-- Mindestlohn (hier unveraendert aus "Allgemein" verschoben) --}}
                    <x-ui-input-text
                        name="settings.minimum_wage_hourly"
                        label="Gesetzlicher Mindestlohn RG (€/h)"
                        wire:model="settings.minimum_wage_hourly"
                        type="number"
                        step="0.01"
                        min="0"
                        placeholder="13.90"
                        hint="Grundlohn der RG-Verträge und des RG-Exports; fließt in den Angleich-Zuschlag der MA-Zeilen ein. Nach einer Änderung: recruiting:lohn-ma-export --markieren (Olaf vorher ankündigen)."
                    />

                    @php
                        $eg1Heute = \Platform\Recruiting\Support\EntgeltgruppeEins::gueltigAb(now()->toDateString());
                    @endphp
                    <div>
                        <div class="text-xs font-semibold text-[var(--ui-secondary)] uppercase tracking-wider mb-2">Entgeltgruppe 1 (Tarif DGB/GVP) — Grundlohn MA, nur lesend</div>
                        <table class="text-sm">
                            <thead>
                                <tr class="text-xs text-[var(--ui-muted)]">
                                    <th class="pr-6 text-left font-medium">gilt ab</th>
                                    <th class="text-left font-medium">€/h</th>
                                </tr>
                            </thead>
                            <tbody>
                                @foreach (\Platform\Recruiting\Support\EntgeltgruppeEins::STUFEN as $stufe)
                                    @php
                                        $aktiv = $stufe['ab'] === $eg1Heute;
                                        $zeilenKlasse = $aktiv ? 'font-semibold text-[var(--ui-secondary)]' : 'text-[var(--ui-muted)]';
                                        $abText = \Carbon\Carbon::parse($stufe['ab'])->format('d.m.Y');
                                        $satzText = number_format($stufe['satz'], 2, ',', '.');
                                    @endphp
                                    <tr class="{{ $zeilenKlasse }}">
                                        <td class="pr-6 py-0.5">{{ $abText }}</td>
                                        <td class="py-0.5">{{ $satzText }}{!! $aktiv ? ' <span class="ml-2 rounded bg-emerald-50 px-1.5 py-0.5 text-xs font-medium text-emerald-800">gilt heute</span>' : '' !!}</td>
                                    </tr>
                                @endforeach
                            </tbody>
                        </table>
                        <p class="text-xs text-[var(--ui-muted)] mt-2">Neue Tarifstufe = Code-Änderung (EntgeltgruppeEins) und danach <code>recruiting:lohn-ma-export --markieren</code>.</p>
                    </div>
                </div>

                {{-- Schalter „Steuerklasse und Haupt-/Nebenarbeitgeber je Gesellschaft"
                     entfallen: Kundenentscheidung Markus 12.10.2026 (E7/E8) — die Felder
                     gelten immer je Anstellung, siehe PersonenFelder::JE_GESELLSCHAFT. --}}

                @endif
                @if (in_array($bereich, ['alle', 'mitarbeiter'], true))
                <div class="p-4 bg-[var(--ui-muted-5)] rounded-lg border border-[var(--ui-border)]/40">
                    <div class="text-sm font-medium text-[var(--ui-secondary)]">Vertragsprüfung bei Einsätzen</div>
                    <p class="text-xs text-[var(--ui-muted)] mt-0.5 mb-3">
                        Die stündliche Einsatz-Prüfung legt einen Fall auf den HR-Schreibtisch, wenn jemand für eine
                        dieser Gesellschaften eingebucht ist (Einsätze der nächsten 30 Tage) und kein unterschriebener
                        Arbeitsvertrag den Einsatztag deckt. Beide aus = keine Prüfung (Standard). Vor dem Einschalten
                        einen Trockenlauf machen: <code>recruiting:einsatz-pruefung --dry-run</code>.
                    </p>
                    <label class="flex items-center gap-2 cursor-pointer text-sm">
                        <input type="checkbox"
                               wire:model="settings.contract_check_companies"
                               value="RG"
                               class="w-4 h-4 text-[var(--ui-primary)] border-[var(--ui-border)] rounded focus:ring-[var(--ui-primary)]">
                        <span class="text-[var(--ui-secondary)]">Gesellschaft RG</span>
                    </label>
                    <label class="flex items-center gap-2 cursor-pointer text-sm mt-2">
                        <input type="checkbox"
                               wire:model="settings.contract_check_companies"
                               value="MA"
                               class="w-4 h-4 text-[var(--ui-primary)] border-[var(--ui-border)] rounded focus:ring-[var(--ui-primary)]">
                        <span class="text-[var(--ui-secondary)]">Gesellschaft MA</span>
                    </label>
                </div>
                @endif
@if (in_array($bereich, ['alle', 'mitarbeiter'], true))

                @foreach($this->payrollFieldGroups as $groupLabel => $fields)
                    <div class="p-4 bg-[var(--ui-muted-5)] rounded-lg border border-[var(--ui-border)]/40">
                        <div class="text-xs font-semibold text-[var(--ui-secondary)] uppercase tracking-wider mb-3">{{ $groupLabel }}</div>
                        <div class="grid grid-cols-1 md:grid-cols-2 gap-2">
                            @foreach($fields as $fieldKey => $fieldLabel)
                                <label class="flex items-center gap-2 cursor-pointer text-sm">
                                    <input type="checkbox"
                                           wire:model="settings.employee_payroll_tracked_fields"
                                           value="{{ $fieldKey }}"
                                           class="w-4 h-4 text-[var(--ui-primary)] border-[var(--ui-border)] rounded focus:ring-[var(--ui-primary)]">
                                    <span class="text-[var(--ui-secondary)]">{{ $fieldLabel }}</span>
                                    <span class="text-xs text-[var(--ui-muted)] font-mono">{{ $fieldKey }}</span>
                                </label>
                            @endforeach
                        </div>
                    </div>
                @endforeach
@endif
            </div>
            @elseif($activeTab === 'comms')
            {{-- Kommunikation: Eskalations-Schwellen für das WhatsApp 24h-Fenster --}}
            <div class="space-y-5">
                <div>
                    <h3 class="text-lg font-medium text-[var(--ui-secondary)]">Kommunikations-Übersicht & Eskalation</h3>
                    <p class="text-sm text-[var(--ui-muted)] mt-1">
                        Steuert die Ampel der Kommunikations-Übersicht. WhatsApp lässt freie Antworten nur
                        innerhalb von 24h nach der letzten eingehenden Nachricht zu — die Schwellen beziehen
                        sich auf die <strong>Restzeit</strong> in diesem Fenster.
                    </p>
                </div>

                <div class="grid grid-cols-1 md:grid-cols-2 gap-4">
                    {{-- Gelb-Schwelle --}}
                    <x-ui-input-text
                        type="number"
                        name="settings.comms_window_yellow_hours_left"
                        label="Gelb ab Restzeit (Stunden)"
                        wire:model="settings.comms_window_yellow_hours_left"
                    />
                    {{-- Rot-Schwelle --}}
                    <x-ui-input-text
                        type="number"
                        name="settings.comms_window_red_hours_left"
                        label="Rot ab Restzeit (Stunden)"
                        wire:model="settings.comms_window_red_hours_left"
                    />
                </div>
                <p class="text-xs text-[var(--ui-muted)] -mt-2">
                    Grün = Fenster offen mit viel Zeit · Gelb = läuft bald ab · Rot = nur noch wenige Stunden
                    offen (jetzt antworten) · Verpasst = Fenster geschlossen und unbeantwortet.
                </p>

                {{-- Eskalations-Verantwortlicher --}}
                <x-ui-input-select
                    :value="$settings['comms_escalation_user_id'] ?? null"
                    name="settings.comms_escalation_user_id"
                    label="Eskalations-Verantwortliche/r"
                    :options="$teamUsers"
                    optionValue="id"
                    optionLabel="name"
                    :nullable="true"
                    nullLabel="– Niemand –"
                    wire:model.live="settings.comms_escalation_user_id"
                />
                <p class="text-xs text-[var(--ui-muted)] -mt-2">
                    Sieht verpasste/rote Konversationen team-weit — greift auch, wenn der zuständige Owner
                    krank oder im Urlaub ist.
                </p>

                {{-- Eingangsbestätigungs-Template ("wir melden uns") --}}
                @if(!empty($this->availableWhatsAppTemplates))
                    <x-ui-input-select
                        :value="$settings['comms_holding_template_id'] ?? null"
                        name="settings.comms_holding_template_id"
                        label="WhatsApp Template — Eingangsbestätigung (wir melden uns)"
                        :options="$this->availableWhatsAppTemplates"
                        optionValue="id"
                        optionLabel="label"
                        :nullable="true"
                        nullLabel="– Template wählen –"
                        wire:model.live="settings.comms_holding_template_id"
                    />
                    <p class="text-xs text-[var(--ui-muted)] -mt-2">
                        Wird in der Kommunikations-Übersicht über „Eingangsbestätigung an Markierte senden"
                        an mehrere markierte Kontakte gleichzeitig verschickt („deine Nachricht wird bearbeitet,
                        wir melden uns"). Eine Body-Variable <span class="font-mono">@{{name}}</span> bzw.
                        <span class="font-mono">@{{vorname}}</span> wird automatisch mit dem Vornamen gefüllt.
                    </p>

                    {{-- Auto-Antwort auf Sprachnachrichten --}}
                    <x-ui-input-select
                        :value="$settings['comms_voice_not_supported_template_id'] ?? null"
                        name="settings.comms_voice_not_supported_template_id"
                        label="WhatsApp Template — Hinweis bei Sprachnachricht"
                        :options="$this->availableWhatsAppTemplates"
                        optionValue="id"
                        optionLabel="label"
                        :nullable="true"
                        nullLabel="– kein Auto-Hinweis –"
                        wire:model.live="settings.comms_voice_not_supported_template_id"
                    />
                    <p class="text-xs text-[var(--ui-muted)] -mt-2">
                        Geht eine Sprachnachricht ein, wird dieses Template automatisch zurückgesendet
                        (z.&nbsp;B. „Sprachnachrichten können wir leider nicht bearbeiten, bitte schreib uns als Text").
                        Höchstens 1× pro 24&nbsp;h je Konversation. Leer = kein automatischer Hinweis.
                    </p>

                    {{-- HR-Abwesenheitsmodus (OOO) --}}
                    <x-ui-input-select
                        :value="$settings['comms_ooo_template_id'] ?? null"
                        name="settings.comms_ooo_template_id"
                        label="WhatsApp Template — Abwesenheitsnotiz (HR in Abwesenheit)"
                        :options="$this->availableWhatsAppTemplates"
                        optionValue="id"
                        optionLabel="label"
                        :nullable="true"
                        nullLabel="– kein Abwesenheitsmodus –"
                        wire:model.live="settings.comms_ooo_template_id"
                    />
                    <p class="text-xs text-[var(--ui-muted)] -mt-2">
                        Wird bei aktivem Abwesenheitsmodus (Kommunikations-Übersicht) automatisch auf eingehende
                        Nachrichten gesendet — höchstens 1× pro 24&nbsp;h je Konversation. Body-Variablen
                        <span class="font-mono">@{{von}}</span>, <span class="font-mono">@{{bis}}</span> und
                        <span class="font-mono">@{{wieder_da}}</span> werden automatisch mit den Abwesenheitsdaten
                        gefüllt. Die Antwort zählt nicht als Bearbeitung — Konversationen bleiben „verpasst".
                    </p>
                @else
                    <div class="p-3 bg-[var(--ui-muted-5)] rounded-lg border border-[var(--ui-border)]/40 text-sm text-[var(--ui-muted)]">
                        Keine WhatsApp Templates verfügbar. Templates werden über die WhatsApp-Integration synchronisiert.
                    </div>
                @endif

                {{-- Themen-Auswahl fuer Mitarbeiter (WhatsApp). Rohe Checkbox/Textareas und
                     KEIN x-ui-input-select: der Select-Save-Bug (siehe oben) gilt auch hier.
                     Der Schalter bleibt AUS, bis Markus die Texte abgenommen hat. --}}
                <div class="space-y-4 border-t border-[var(--ui-border)]/40 pt-5">
                    <div>
                        <h3 class="text-lg font-medium text-[var(--ui-secondary)]">Themen-Auswahl für Mitarbeiter (WhatsApp)</h3>
                        <p class="text-sm text-[var(--ui-muted)] mt-1">
                            Schreibt ein aktiver Mitarbeiter ohne Anlass, fragt das System per Knopfauswahl nach dem Thema
                            (Disposition, Lohn &amp; Gehalt oder HR allgemein): Disposition leitet an die gewählte Dispo weiter,
                            Lohn &amp; Gehalt antwortet mit dem Hinweis aus der Akte, HR allgemein bleibt hier. Die Filialen kommen aus den Dispo-Kanälen
                            (Dispo-Einstellungen) — hier ist nichts einzutragen.
                        </p>
                    </div>

                    <div class="p-4 bg-[var(--ui-muted-5)] rounded-lg border border-[var(--ui-border)]/40">
                        <label class="flex items-center gap-3 cursor-pointer">
                            <input type="checkbox"
                                   wire:model="settings.comms_topic_enabled"
                                   class="w-5 h-5 text-[var(--ui-primary)] border-[var(--ui-border)] rounded focus:ring-[var(--ui-primary)]">
                            <div>
                                <span class="text-sm font-medium text-[var(--ui-secondary)]">Themen-Auswahl aktiv</span>
                                <p class="text-xs text-[var(--ui-muted)] mt-0.5">
                                    Bleibt AUS, bis Markus die Texte abgenommen hat.
                                </p>
                            </div>
                        </label>
                        <label class="flex items-center gap-3 cursor-pointer mt-3">
                            <input type="checkbox"
                                   wire:model="settings.comms_topic_nur_pilot"
                                   class="w-5 h-5 text-[var(--ui-primary)] border-[var(--ui-border)] rounded focus:ring-[var(--ui-primary)]">
                            <div>
                                <span class="text-sm font-medium text-[var(--ui-secondary)]">Nur für Mitarbeiter mit neuem Portal</span>
                                <p class="text-xs text-[var(--ui-muted)] mt-0.5">
                                    Aus = alle aktiven Mitarbeiter des Teams.
                                </p>
                            </div>
                        </label>
                        <label class="flex items-center gap-3 cursor-pointer mt-3">
                            <input type="checkbox"
                                   wire:model="settings.comms_topic_portal_link"
                                   class="w-5 h-5 text-[var(--ui-primary)] border-[var(--ui-border)] rounded focus:ring-[var(--ui-primary)]">
                            <div>
                                <span class="text-sm font-medium text-[var(--ui-secondary)]">Punkt „Link zum Portal“ anbieten</span>
                                <p class="text-xs text-[var(--ui-muted)] mt-0.5">
                                    Die Auswahl wird dann eine Liste mit vier Punkten. Wer „Link zum Portal“ wählt, bekommt seinen Zugang
                                    geschickt; der Chat bleibt für HR erledigt. Nur für Mitarbeiter mit neuem Portal — alle anderen sehen
                                    weiter die drei Knöpfe.
                                </p>
                            </div>
                        </label>
                    </div>

                    <div class="grid grid-cols-1 md:grid-cols-2 gap-4">
                        <x-ui-input-text
                            type="number"
                            name="settings.comms_topic_quiet_hours"
                            label="Ruhezeit (Stunden, 0–48; 0 nur zum Testen)"
                            wire:model="settings.comms_topic_quiet_hours"
                        />
                        <x-ui-input-text
                            name="settings.comms_topic_lohn_url"
                            label="Login-Anleitung Lohn (URL)"
                            wire:model="settings.comms_topic_lohn_url"
                        />
                    </div>
                    <p class="text-xs text-[var(--ui-muted)] -mt-2">
                        Ruhezeit: so lange nach der letzten Nachricht (in beide Richtungen) wird nicht erneut gefragt.
                        Ohne URL geht der Lohn-Text ohne Knopf raus. Nur Adressen mit https://.
                        Texte höchstens 1000 Zeichen (WhatsApp-Grenze).
                    </p>

                    <div>
                        <label class="block text-sm font-medium text-[var(--ui-secondary)] mb-1">Text der Themen-Frage</label>
                        <textarea wire:model="settings.comms_topic_text_ask" rows="3"
                                  class="w-full rounded-lg border border-[var(--ui-border)] bg-[var(--ui-surface)] text-sm text-[var(--ui-secondary)] p-2"></textarea>
                        @error('settings.comms_topic_text_ask')
                            <p class="text-xs text-red-600 mt-1">{{ $message }}</p>
                        @enderror
                        <p class="text-xs text-[var(--ui-muted)] mt-1">Leer = Vorgabetext.</p>
                    </div>
                    <div>
                        <label class="block text-sm font-medium text-[var(--ui-secondary)] mb-1">Abwesenheitstext vor der Themen-Frage</label>
                        <textarea wire:model="settings.comms_ooo_topic_text" rows="5"
                                  class="w-full rounded-lg border border-[var(--ui-border)] bg-[var(--ui-surface)] text-sm text-[var(--ui-secondary)] p-2"></textarea>
                        @error('settings.comms_ooo_topic_text')
                            <p class="text-xs text-red-600 mt-1">{{ $message }}</p>
                        @enderror
                        <p class="text-xs text-[var(--ui-muted)] mt-1">
                            Gilt nur, solange der Abwesenheitsmodus aktiv ist. Der Text steht dann in derselben Nachricht über der
                            Themen-Frage („Danke für deine Nachricht! Worum geht es? …“) und der Auswahl. Mitarbeiter mit Themen-Auswahl
                            bekommen diese eine Nachricht statt der Abwesenheits-Vorlage.
                            <span class="font-mono">{von}</span>, <span class="font-mono">{bis}</span> und <span class="font-mono">{wieder_da}</span>
                            werden mit den Abwesenheitsdaten gefüllt. Leer, ein verwendetes Datum fehlt oder zusammen mit der Frage mehr als
                            1024 Zeichen = automatischer Satz „Wir sind vom … bis … nicht erreichbar“.
                        </p>
                    </div>
                    <div>
                        <label class="block text-sm font-medium text-[var(--ui-secondary)] mb-1">Text Lohn — mit offenen Punkten</label>
                        <textarea wire:model="settings.comms_topic_text_lohn_offen" rows="3"
                                  class="w-full rounded-lg border border-[var(--ui-border)] bg-[var(--ui-surface)] text-sm text-[var(--ui-secondary)] p-2"></textarea>
                        @error('settings.comms_topic_text_lohn_offen')
                            <p class="text-xs text-red-600 mt-1">{{ $message }}</p>
                        @enderror
                        <p class="text-xs text-[var(--ui-muted)] mt-1">
                            Leer = Vorgabetext. Platzhalter <span class="font-mono">{PUNKTE}</span> wird durch die offenen Punkte ersetzt.
                        </p>
                    </div>
                    <div>
                        <label class="block text-sm font-medium text-[var(--ui-secondary)] mb-1">Text Lohn — alles erledigt</label>
                        <textarea wire:model="settings.comms_topic_text_lohn_ok" rows="3"
                                  class="w-full rounded-lg border border-[var(--ui-border)] bg-[var(--ui-surface)] text-sm text-[var(--ui-secondary)] p-2"></textarea>
                        @error('settings.comms_topic_text_lohn_ok')
                            <p class="text-xs text-red-600 mt-1">{{ $message }}</p>
                        @enderror
                        <p class="text-xs text-[var(--ui-muted)] mt-1">Leer = Vorgabetext.</p>
                    </div>
                    <div>
                        <label class="block text-sm font-medium text-[var(--ui-secondary)] mb-1">Text Lohn — Akte nachgereicht</label>
                        <textarea wire:model="settings.comms_topic_text_lohn_frei" rows="3"
                                  class="w-full rounded-lg border border-[var(--ui-border)] bg-[var(--ui-surface)] text-sm text-[var(--ui-secondary)] p-2"></textarea>
                        @error('settings.comms_topic_text_lohn_frei')
                            <p class="text-xs text-red-600 mt-1">{{ $message }}</p>
                        @enderror
                        <p class="text-xs text-[var(--ui-muted)] mt-1">
                            Leer = Vorgabetext („Danke, deine Akte ist jetzt vollständig!“). Geht raus, wenn ein Lohn-Chat auf die Akte gewartet hat. Danach folgen Agenda-Frage bzw. Anleitung und „Ich habe eine Frage“ — erst dieser Klick zeigt HR den Chat. Bitte nicht „wir melden uns“ versprechen.
                        </p>
                    </div>
                </div>

                {{-- Mitarbeiterportal (Spec Portal-Vorlagen §2/§7): acht Vorlagen plus der
                     Schalter Einsatz-Pruefung. Feldliste, Beschriftung und Hinweise kommen
                     fertig aus ApplicantSettingsModal::portalVorlagenFelder() (Beschriftung =
                     PortalVorlagen::FELDNAMEN, derselbe Text wie in den Sender-Logs), daher
                     hier eine Schleife statt acht Kopien. Die Vorlage Offene Aufgaben Erinnerung
                     ist entfallen (Markus 12.10.2026). Alle Schluessel stehen in
                     DEFAULT_SETTINGS, das entangle der Selects findet sie also schon beim
                     Seitenaufbau. Festgenagelt in SettingsModalPortalVorlagenTest. --}}
                <div class="space-y-4 border-t border-[var(--ui-border)]/40 pt-5">
                    <div>
                        <h3 class="text-lg font-medium text-[var(--ui-secondary)]">Mitarbeiterportal</h3>
                        <p class="text-sm text-[var(--ui-muted)] mt-1">
                            WhatsApp-Vorlagen und Schalter für das neue Mitarbeiterportal. Ohne gewählte Vorlage geht die jeweilige Nachricht nicht raus — der Grund steht im Log.
                        </p>
                    </div>

                    @if(!empty($this->availableWhatsAppTemplates))
                        @foreach($this->portalVorlagenFelder() as $feld)
                            <div wire:key="portal-vorlage-{{ $feld['key'] }}">
                                <x-ui-input-select
                                    :value="$settings[$feld['key']] ?? null"
                                    name="settings.{{ $feld['key'] }}"
                                    label="{{ $feld['label'] }}"
                                    :options="$this->availableWhatsAppTemplates"
                                    optionValue="id"
                                    optionLabel="label"
                                    :nullable="true"
                                    nullLabel="{{ $feld['nullLabel'] }}"
                                    wire:model.live="settings.{{ $feld['key'] }}"
                                />
                                <p class="text-xs text-[var(--ui-muted)] mt-1">{!! $feld['hinweis'] !!}</p>
                            </div>
                        @endforeach
                    @else
                        <div class="p-3 bg-[var(--ui-muted-5)] rounded-lg border border-[var(--ui-border)]/40 text-sm text-[var(--ui-muted)]">
                            Keine genehmigten WhatsApp-Vorlagen gefunden.
                        </div>
                    @endif

                    <div class="p-4 bg-[var(--ui-muted-5)] rounded-lg border border-[var(--ui-border)]/40">
                        <label class="flex items-center gap-3 cursor-pointer">
                            <input type="checkbox"
                                   wire:model="settings.einsatz_pruefung_aktiv"
                                   class="w-5 h-5 text-[var(--ui-primary)] border-[var(--ui-border)] rounded focus:ring-[var(--ui-primary)]">
                            <div>
                                <span class="text-sm font-medium text-[var(--ui-secondary)]">Einsatz-Prüfung läuft</span>
                                <p class="text-xs text-[var(--ui-muted)] mt-0.5">
                                    Stündliche Prüfung der kommenden Einsätze: legt HR-Fälle an (z. B. Arbeitserlaubnis fehlt) und bereitet die Aufgaben-Nachrichten vor. Erst einschalten, wenn der Nachweis-Umzug und der Trockenlauf erledigt sind.
                                </p>
                            </div>
                        </label>
                        <label class="flex items-center gap-3 cursor-pointer mt-3">
                            <input type="checkbox"
                                   wire:model="settings.einsatz_pruefung_nur_pilot"
                                   class="w-5 h-5 text-[var(--ui-primary)] border-[var(--ui-border)] rounded focus:ring-[var(--ui-primary)]">
                            <div>
                                <span class="text-sm font-medium text-[var(--ui-secondary)]">HR-Fälle nur für Mitarbeiter mit neuem Portal</span>
                                <p class="text-xs text-[var(--ui-muted)] mt-0.5">
                                    Aus = für alle eingebuchten Mitarbeiter.
                                </p>
                            </div>
                        </label>
                    </div>
                </div>
            </div>
            @endif
        </div>
    </div>

