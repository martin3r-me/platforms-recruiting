<div class="{{ $eingebettet ? '' : 'p-6' }} max-w-4xl space-y-6">
    @unless ($eingebettet)
    <div>
        <div class="flex items-center gap-2">
            <h1 class="text-xl font-semibold">Dispo-Einstellungen</h1>
            @include('recruiting::anleitungen._hilfe', ['route' => 'recruiting.dispo.settings'])
        </div>
        <p class="text-sm text-gray-500">Konfiguration des Bestätigungs-Versands — getrennt von den Bewerber-Einstellungen.</p>
    </div>
    @endunless

    @if (in_array($bereich, ['alle', 'disposition'], true))
    <div class="rounded-lg border border-gray-200 bg-white p-4 space-y-4">
        <label class="block text-sm">
            <span class="mb-1 block text-gray-600">Bestätigungs-Template (WhatsApp, freigegeben)</span>
            <select wire:model="templateId" class="w-full rounded-lg border border-gray-300 px-3 py-2">
                <option value="">— kein Template gewählt (Sende-Button deaktiviert) —</option>
                @foreach ($this->templates as $template)
                    <option value="{{ $template['id'] }}">{{ $template['name'] }} (#{{ $template['id'] }})</option>
                @endforeach
            </select>
            <span class="mt-1 block text-xs text-gray-400">Der Sende-Kanal ergibt sich aus der Filial-Zuordnung unten, sonst aus dem WhatsApp-Account dieses Templates (Dispo-Nummer).</span>
        </label>

        <div class="border-t border-gray-200 pt-4 space-y-4">
            <label class="flex items-center gap-2 text-sm">
                <input type="checkbox" wire:model="escalationEnabled" class="rounded border-gray-300">
                <span class="text-gray-700 font-medium">Eskalation aktiv</span>
            </label>
            <p class="text-xs text-gray-400 -mt-2">Ohne diesen Schalter laeuft der Eskalations-Command als No-op.</p>

            <div class="grid grid-cols-3 gap-4">
                <label class="block text-sm">
                    <span class="mb-1 block text-gray-600">Stufe 1 (Uhrzeit)</span>
                    <input type="time" wire:model="escalationTime1" class="w-full rounded-lg border border-gray-300 px-3 py-2">
                </label>
                <label class="block text-sm">
                    <span class="mb-1 block text-gray-600">Stufe 2 (Uhrzeit)</span>
                    <input type="time" wire:model="escalationTime2" class="w-full rounded-lg border border-gray-300 px-3 py-2">
                </label>
                <label class="block text-sm">
                    <span class="mb-1 block text-gray-600">Stufe 3 (Uhrzeit, Alarm)</span>
                    <input type="time" wire:model="escalationTime3" class="w-full rounded-lg border border-gray-300 px-3 py-2">
                </label>
            </div>

            <label class="block text-sm">
                <span class="mb-1 block text-gray-600">Schonfrist vor Stufe 3 (Stunden)</span>
                <input type="number" min="0" max="24" wire:model="escalationGraceHours" class="w-32 rounded-lg border border-gray-300 px-3 py-2">
                <span class="mt-1 block text-xs text-gray-400">Rausnahme + Portalsperre erst, wenn die letzte Ansprache mindestens so lange her ist — schützt z. B. nach Nummernkorrektur + Neuversand am Eskalationstag. 0 = aus.</span>
            </label>

            <label class="block text-sm">
                <span class="mb-1 block text-gray-600">Eskalations-Template Stufe 1 (WhatsApp, freigegeben)</span>
                <select wire:model="escalationTemplate1Id" class="w-full rounded-lg border border-gray-300 px-3 py-2">
                    <option value="">— kein Template gewählt —</option>
                    @foreach ($this->templates as $template)
                        <option value="{{ $template['id'] }}">{{ $template['name'] }} (#{{ $template['id'] }})</option>
                    @endforeach
                </select>
            </label>

            <label class="block text-sm">
                <span class="mb-1 block text-gray-600">Eskalations-Template Stufe 2 (WhatsApp, freigegeben)</span>
                <select wire:model="escalationTemplate2Id" class="w-full rounded-lg border border-gray-300 px-3 py-2">
                    <option value="">— kein Template gewählt —</option>
                    @foreach ($this->templates as $template)
                        <option value="{{ $template['id'] }}">{{ $template['name'] }} (#{{ $template['id'] }})</option>
                    @endforeach
                </select>
            </label>

            <label class="block text-sm">
                <span class="mb-1 block text-gray-600">Alarm-Template Stufe 3 (WhatsApp, freigegeben)</span>
                <select wire:model="alarmTemplateId" class="w-full rounded-lg border border-gray-300 px-3 py-2">
                    <option value="">— kein Template gewählt —</option>
                    @foreach ($this->templates as $template)
                        <option value="{{ $template['id'] }}">{{ $template['name'] }} (#{{ $template['id'] }})</option>
                    @endforeach
                </select>
                <span class="mt-1 block text-xs text-gray-400">Stufe 3 markiert die Einbuchung als storniert und sperrt das Portal — das Alarm-Template ist die Info dazu (Kanal wie Stufe 1/2).</span>
            </label>

            <label class="block text-sm">
                <span class="mb-1 block text-gray-600">Info-Template „Neue Infos zum Einsatz" (WhatsApp, freigegeben)</span>
                <select wire:model="infoTemplateId" class="w-full rounded-lg border border-gray-300 px-3 py-2">
                    <option value="">— kein Template gewählt —</option>
                    @foreach ($this->templates as $template)
                        <option value="{{ $template['id'] }}">{{ $template['name'] }} (#{{ $template['id'] }})</option>
                    @endforeach
                </select>
                <span class="mt-1 block text-xs text-gray-400">Für „Info an Crew" auf der VA-Seite: kündigt neue Anhänge/Hinweise an, Button führt auf die Einsatz-Seite.</span>
            </label>

            <div class="space-y-3">
                <label class="block text-sm">
                    <span class="mb-1 block text-gray-600">Jobangebot „Nächste vier Wochen“ (WhatsApp, freigegeben)</span>
                    <select wire:model="jobTemplateVierWochenId" class="w-full rounded-lg border border-gray-300 px-3 py-2">
                        <option value="">— kein Template gewählt —</option>
                        @foreach ($this->templates as $template)
                            <option value="{{ $template['id'] }}">{{ $template['name'] }} (#{{ $template['id'] }})</option>
                        @endforeach
                    </select>
                </label>
                <label class="block text-sm">
                    <span class="mb-1 block text-gray-600">Jobangebot „Nächste Woche“ (WhatsApp, freigegeben)</span>
                    <select wire:model="jobTemplateNaechsteWocheId" class="w-full rounded-lg border border-gray-300 px-3 py-2">
                        <option value="">— kein Template gewählt —</option>
                        @foreach ($this->templates as $template)
                            <option value="{{ $template['id'] }}">{{ $template['name'] }} (#{{ $template['id'] }})</option>
                        @endforeach
                    </select>
                </label>
                <label class="block text-sm">
                    <span class="mb-1 block text-gray-600">Jobangebot „Dringend“ (WhatsApp, freigegeben)</span>
                    <select wire:model="jobTemplateDringendId" class="w-full rounded-lg border border-gray-300 px-3 py-2">
                        <option value="">— kein Template gewählt —</option>
                        @foreach ($this->templates as $template)
                            <option value="{{ $template['id'] }}">{{ $template['name'] }} (#{{ $template['id'] }})</option>
                        @endforeach
                    </select>
                </label>
                <span class="block text-xs text-gray-400">Für Disposition → Jobs anbieten. Je Anlass eine Vorlage: Text nur mit Vorname, Link-Button führt auf die Jobseite des Mitarbeiters.</span>
            </div>

            <label class="block text-sm">
                <span class="mb-1 block text-gray-600">Alarm-Template „Mögliche Absage" (WhatsApp, freigegeben)</span>
                <select wire:model="declineAlarmTemplateId" class="w-full rounded-lg border border-gray-300 px-3 py-2">
                    <option value="">— kein Template gewählt —</option>
                    @foreach ($this->templates as $template)
                        <option value="{{ $template['id'] }}">{{ $template['name'] }} (#{{ $template['id'] }})</option>
                    @endforeach
                </select>
                <span class="mt-1 block text-xs text-gray-400">Geht ans Diensthandy der Filiale, wenn die Absage-Erkennung eine Nachricht als mögliche Absage meldet. Platzhalter im Text der Reihe nach: Name, Veranstaltung, Datum. Ein URL-Knopf mit Platzhalter bekommt die Veranstaltung (Sprung in die VA).</span>
            </label>
        </div>

        <div class="flex items-center gap-3">
            <button wire:click="save" class="rounded bg-blue-600 px-4 py-2 text-sm font-medium text-white hover:bg-blue-700">Speichern</button>
            @if ($saved)
                <span class="text-sm text-green-600">✓ Gespeichert</span>
            @endif
        </div>
    </div>
    @endif

    @if (in_array($bereich, ['alle', 'disposition'], true))
    <div class="rounded-lg border border-gray-200 bg-white p-4 space-y-4">
        <div>
            <h2 class="text-base font-semibold">Filial-Konfiguration</h2>
            <p class="text-sm text-gray-500">Versand-Kanal und Diensthandy je Filiale — überschreibt den Default-Kanal aus dem Bestätigungs-Template. Jede Zeile wird einzeln gespeichert.</p>
            <p class="text-sm text-gray-500">Absage-Erkennung: eingehende Nachrichten von angeschriebenen Mitarbeitern werden von der KI geprüft. Eine mögliche Absage wird in der Veranstaltung markiert und ans Diensthandy gemeldet — abgesagt wird erst, wenn jemand das bestätigt. Geprüft wird nur, was nach dem Einschalten eingeht — und nur am selben Tag: um Mitternacht geht der Haken von selbst wieder aus.</p>
        </div>

        <div class="overflow-x-auto">
            <table class="min-w-full text-sm">
                <thead>
                    <tr class="text-left text-gray-500">
                        <th class="pb-2 pr-4">Filiale</th>
                        <th class="pb-2 pr-4">Kanal (WhatsApp)</th>
                        <th class="pb-2 pr-4">Diensthandy</th>
                        <th class="pb-2 pr-4" title="Hierhin geht morgens eine gebündelte Mail, wenn Mitarbeiter ihr Ende nachgemeldet haben und die Freigabe aussteht">E-Mail für Zeit-Meldungen</th>
                        <th class="pb-2 pr-4">Absage-Erkennung</th>
                        <th class="pb-2"></th>
                    </tr>
                </thead>
                <tbody>
                    @foreach ($this->filialen as $nr => $code)
                        <tr class="border-t border-gray-100">
                            <td class="py-2 pr-4 font-medium text-gray-700">{{ $code }} <span class="text-gray-400">(#{{ $nr }})</span></td>
                            <td class="py-2 pr-4">
                                <select wire:model="filialeChannelId.{{ $nr }}" class="w-full rounded-lg border border-gray-300 px-3 py-2">
                                    <option value="">— kein Kanal (nutzt Default) —</option>
                                    @foreach ($this->whatsappChannels as $channel)
                                        <option value="{{ $channel['id'] }}">{{ $channel['name'] }} (#{{ $channel['id'] }})</option>
                                    @endforeach
                                </select>
                            </td>
                            <td class="py-2 pr-4">
                                <input type="text" wire:model="filialeDutyPhone.{{ $nr }}" placeholder="z. B. 0170 1234567" class="w-full rounded-lg border border-gray-300 px-3 py-2">
                            </td>
                            <td class="py-2 pr-4">
                                <input type="email" wire:model="filialeZeitMeldungEmail.{{ $nr }}" maxlength="190" placeholder="z. B. dispo@beispiel.de" class="w-full rounded-lg border border-gray-300 px-3 py-2">
                                @error('filialeZeitMeldungEmail.' . $nr) <span class="block text-xs text-red-600">{{ $message }}</span> @enderror
                            </td>
                            <td class="py-2 pr-4 whitespace-nowrap">
                                @php
                                    $dcSince = $this->filialeSettings->get($nr)?->decline_check_enabled_at;
                                    $dcActive = \Platform\Recruiting\Models\RecDispoFilialeSettings::isDeclineCheckActive($dcSince, now());
                                    $dcCounts = $this->declineCheckCounts[$nr] ?? ['checked' => 0, 'failed' => 0, 'reported' => 0];
                                @endphp
                                <label class="flex items-center gap-2">
                                    <input type="checkbox" wire:model="filialeDeclineCheck.{{ $nr }}" class="rounded border-gray-300">
                                    <span>prüfen</span>
                                    @if ($dcActive)
                                        <span class="text-xs text-gray-400">heute ab {{ $dcSince->format('H:i') }} bis 24:00</span>
                                    @endif
                                </label>
                                <div class="mt-0.5 text-xs text-gray-500 tabular-nums" title="Laufender Monat: vom Sprachmodell geprüfte Nachrichten / davon als mögliche Absage gemeldet">
                                    diesen Monat: {{ $dcCounts['checked'] }} geprüft · {{ $dcCounts['reported'] }} gemeldet
                                </div>
                                @if ($dcCounts['failed'] > 0)
                                    <div class="text-xs text-red-600 tabular-nums" title="Das Sprachmodell hat auch nach Wiederholung nicht lesbar geantwortet — diese Nachrichten wurden nicht geprüft.">{{ $dcCounts['failed'] }} nicht prüfbar (KI antwortete nicht)</div>
                                @endif
                            </td>
                            <td class="py-2">
                                <button wire:click="saveFiliale({{ $nr }})" class="rounded bg-blue-600 px-3 py-1.5 text-xs font-medium text-white hover:bg-blue-700">Speichern</button>
                                @if ($savedFilialNr === $nr)
                                    <span class="ml-2 text-xs text-green-600">✓</span>
                                @endif
                            </td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
    </div>
    @endif

    @php
        $versandwegGesperrt = $this->versandwegGesperrt;
        $versandwegOhneFreigeber = $versandwegAktiv !== '' && \Platform\Recruiting\Services\Zas\Dispo\Jobs\DispoJobVersandweg::freigeberListe($freigeberEmail) === [];
        $ohneNeuesPortal = in_array($bereich, ['alle', 'disposition'], true) ? $this->ohneNeuesPortal : 0;
    @endphp
    @if (in_array($bereich, ['alle', 'disposition'], true))

    <div class="rounded-lg border border-gray-200 bg-white p-4 space-y-3">
        <h2 class="text-base font-semibold">Jobs anbieten: Versandweg</h2>
        <label class="flex items-center gap-2 text-sm">
            <input type="checkbox" wire:model="versandwegAktiv" class="rounded border-gray-300" {{ $versandwegGesperrt ? 'disabled' : '' }}>
            <span class="text-gray-700">Versandweg-Auswahl und WhatsApp-Freigabe für Monats- und Wochenübersichten</span>
        </label>
        @if ($versandwegGesperrt)
            <p class="text-xs text-gray-500">Nur ein Freigeber kann das ändern.</p>
        @else
            <p class="text-xs text-gray-500">Wird mit „Speichern“ (oben oder ganz unten) übernommen. Schalter aus: jede Anfrage geht sofort per WhatsApp raus, ohne Freigabe.</p>
        @endif
        @if ($versandwegOhneFreigeber)
            <p class="rounded-lg border border-amber-300 bg-amber-50 px-3 py-2 text-sm text-amber-800">
                Kein Freigeber hinterlegt: WhatsApp-Anfragen für Monats- und Wochenübersichten bleiben auf „wartet auf Freigabe“ stehen.
            </p>
        @endif
        @if ($ohneNeuesPortal > 0)
            <p class="rounded-lg border border-amber-300 bg-amber-50 px-3 py-2 text-sm text-amber-800">
                {{ $ohneNeuesPortal }} aktive Mitarbeiter (GO oder MA) sind noch nicht aufs neue Portal umgestellt. Sie bekämen Portal-Angebote, die sie nicht sehen, und belegen trotzdem einen Platz in der Welle.
            </p>
        @endif
    </div>

    <div class="rounded-lg border border-gray-200 bg-white p-4 space-y-3">
        <h2 class="text-base font-semibold">Jobs anbieten: Austragen an ZAS</h2>
        <label class="flex items-start gap-2 text-sm">
            <input type="checkbox" wire:model="zasAustragenAktiv" class="mt-0.5 rounded border-gray-300" {{ $versandwegGesperrt ? 'disabled' : '' }}>
            <span>
                <span class="block font-medium text-gray-700">Ausgetragene Zusagen automatisch aus ZAS entfernen</span>
                <span class="block text-xs text-gray-500">Erst einschalten, wenn ZAS die Spalte „Austragen“ verarbeitet. Gilt für Austragungen ab dem Einschalten, nur wenn die Buchung schon in ZAS steht und der Tag nicht vorbei ist. Alles andere bleibt Handarbeit in ZAS.</span>
            </span>
        </label>
        @if ($versandwegGesperrt)
            <p class="text-xs text-gray-500">Nur ein Freigeber kann das ändern.</p>
        @else
            <p class="text-xs text-gray-500">Wird mit „Speichern“ übernommen.</p>
        @endif
        @if ($austragenOffenBeimAus > 0)
            <p class="rounded-lg border border-amber-300 bg-amber-50 px-3 py-2 text-sm text-amber-800">
                {{ $austragenOffenBeimAus }} Austragungen hatte ZAS noch nicht abgeholt. Sie gehen jetzt nicht mehr automatisch raus — bitte in ZAS von Hand austragen.
            </p>
        @endif
    </div>
    @endif

    @if (in_array($bereich, ['alle', 'zugriffe'], true))
    <div class="rounded-lg border border-gray-200 bg-white p-4 space-y-3">
        <h2 class="text-base font-semibold">Freigeber</h2>
        <p class="text-sm text-gray-600">Ist hier jemand eingetragen, dürfen nur die Eingetragenen den Versandweg, die Zeiterfassung, den Vorschuss und die Zahlkonten ändern und Vorschüsse auf neu geänderte Bankverbindungen freigeben. Jeder Eingetragene darf das allein.</p>
        <label class="block text-sm">
            <span class="mb-1 block font-medium text-gray-700">E-Mail-Adressen der Freigeber</span>
            <span class="mb-1 block text-xs text-gray-500">Mehrere Adressen mit Komma trennen.</span>
            <input type="text" wire:model="freigeberEmail" placeholder="markus@rheingedeck.de, clara@rheingedeck.de" {{ $versandwegGesperrt ? 'disabled' : '' }}
                   class="w-full rounded-lg border border-gray-300 px-3 py-2 text-sm focus:border-blue-500 focus:ring-blue-500 disabled:bg-gray-100 disabled:text-gray-500">
            @error('freigeberEmail') <span class="mt-1 block text-sm text-red-600">{{ $message }}</span> @enderror
        </label>
        @if ($versandwegGesperrt)
            <p class="text-xs text-gray-500">Nur ein Freigeber kann das ändern.</p>
        @endif
    </div>
    @endif

    @if (in_array($bereich, ['alle', 'zugriffe'], true))
    <div class="rounded-lg border border-gray-200 bg-white p-4 space-y-2">
        <h2 class="text-base font-semibold">Zugriff „Nur Veranstaltungen"</h2>
        <p class="text-sm text-gray-600">
            Konten auf dieser Liste (z. B. Teamleiter wie <span class="font-mono text-xs">event@rheingedeck.de</span>) sehen im Recruiting ausschließlich
            Disposition → Veranstaltungen: VA-Liste und VA-Seite lesend, Chat mit Antworten und Vorlagen. Kein Dashboard, keine Bewerber, keine Mitarbeiter-Akten, keine Einstellungen.
        </p>
        <label class="block text-sm">
            <span class="mb-1 block font-medium text-gray-700">E-Mail-Adressen (eine pro Zeile)</span>
            <textarea wire:model="eventOnlyEmails" rows="3" placeholder="event@rheingedeck.de"
                      class="w-full rounded-lg border border-gray-300 px-3 py-2 font-mono text-sm focus:border-blue-500 focus:ring-blue-500"></textarea>
        </label>
        <p class="text-xs text-gray-500">Wird mit „Speichern“ übernommen. Gilt ab dem nächsten Seitenaufruf des Kontos.</p>
    </div>
    @endif

    @php
        $zeitGesperrt = $this->zeitGesperrt();
    @endphp
    @if (in_array($bereich, ['alle', 'mitarbeiter'], true))

    <div class="rounded-lg border border-gray-200 bg-white p-4 space-y-3">
        <h2 class="text-base font-semibold">Zeiterfassung</h2>
        <label class="flex items-start gap-2 text-sm">
            <input type="checkbox" wire:model="zeitStempelnAktiv" class="mt-0.5 rounded border-gray-300" {{ $zeitGesperrt ? 'disabled' : '' }}>
            <span>
                <span class="block font-medium text-gray-700">Stempeln im Mitarbeiter-Portal (Test)</span>
                <span class="block text-xs text-gray-500">Selbst ein- und auschecken können nur Mitarbeiter im neuen Portal; die Disposition trägt Zeiten für alle ein. Erledigte Zeiten holt ZAS ab.</span>
            </span>
        </label>
        <label class="flex items-start gap-2 text-sm">
            <input type="checkbox" wire:model="zeitUeberhangAktiv" class="mt-0.5 rounded border-gray-300" {{ $zeitGesperrt ? 'disabled' : '' }}>
            <span>
                <span class="block font-medium text-gray-700">Über Bedarf eingecheckt: nachfragen, ob der Kunde zahlt</span>
                <span class="block text-xs text-gray-500">Checkt jemand ein, obwohl an dem Tag schon so viele Mitarbeiter eingecheckt sind, wie der Kunde für die Veranstaltung bestellt hat (alle Tätigkeiten zusammen), hält der Teamleiter fest: „Kunde zahlt“ (mit Namen) oder „Kunde zahlt nicht“ (4 Stunden). Bei „zahlt nicht“ bekommt ZAS in der Zeiten-Datei die Spalte „Rabatt“ mit 100; der Lohn bleibt voll. Wirkt nur, wenn die Zeiterfassung an ist.</span>
            </span>
        </label>
        <label class="flex items-start gap-2 text-sm">
            <input type="checkbox" wire:model="zeitAuscheckErinnerung" class="mt-0.5 rounded border-gray-300" {{ $zeitGesperrt ? 'disabled' : '' }}>
            <span>
                <span class="block font-medium text-gray-700">Ans Auschecken erinnern (Benachrichtigung)</span>
                <span class="block text-xs text-gray-500">Wer nach Schichtende noch eingecheckt ist, bekommt eine Benachrichtigung aufs Handy: 30 Minuten nach dem geplanten Ende und noch einmal eine Stunde, bevor das Auschecken nicht mehr geht. Es geht keine WhatsApp raus; wer Benachrichtigungen nicht eingeschaltet hat, bekommt nichts.</span>
            </span>
        </label>
        <label class="flex items-start gap-2 text-sm">
            <input type="checkbox" wire:model="zeitNachmelden" class="mt-0.5 rounded border-gray-300" {{ $zeitGesperrt ? 'disabled' : '' }}>
            <span>
                <span class="block font-medium text-gray-700">Ende nachmelden nach dem Zeitfenster</span>
                <span class="block text-xs text-gray-500">Der Mitarbeiter meldet sein Ende, die Projektleitung gibt es frei. Hat jemand das Auschecken vergessen und das Zeitfenster ist vorbei, gibt er im Portal an, wann er aufgehört hat. Die Zeit zählt erst, wenn sie in der Veranstaltung übernommen oder selbst eingetragen wurde. Morgens um 8 Uhr geht dazu eine gebündelte Mail an die Adresse der Filiale (Reiter „Disposition“, Tabelle der Filialen, Spalte „E-Mail für Zeit-Meldungen“).</span>
            </span>
        </label>
        @if ($zeitGesperrt)
            <p class="text-xs text-gray-500">Nur ein Freigeber kann das ändern.</p>
        @else
            <p class="text-xs text-gray-500">Wird mit „Speichern“ übernommen.</p>
        @endif
    </div>

    {{-- Karte „Jobangebote“ im neuen Portal → bisheriges Portal der Webseite (Sebastian 18.12.2026, Übergang). --}}
    <div class="rounded-lg border border-gray-200 bg-white p-4 space-y-3">
        <h2 class="text-base font-semibold">Jobangebote im bisherigen Portal</h2>
        <label class="block text-sm">
            <span class="block font-medium text-gray-700">Adresse des bisherigen Mitarbeiterportals</span>
            <input type="url" wire:model="jobangeboteUrl" placeholder="https://…" class="mt-1 w-full rounded border-gray-300 text-sm" {{ $zeitGesperrt ? 'disabled' : '' }}>
            <span class="block text-xs text-gray-500 mt-1">Steht hier eine Adresse, zeigt das neue Portal ganz unten auf „Start“ die Karte „Jobangebote“ mit einem Knopf dorthin. Leer lassen, dann gibt es die Karte nicht. Eine Änderung ist nach spätestens zehn Minuten im Portal sichtbar.</span>
        </label>
        @error('jobangeboteUrl') <p class="text-xs text-red-600">{{ $message }}</p> @enderror
        @if ($zeitGesperrt)
            <p class="text-xs text-gray-500">Nur ein Freigeber kann das ändern.</p>
        @else
            <p class="text-xs text-gray-500">Wird mit „Speichern“ übernommen.</p>
        @endif
    </div>

    {{-- Alle Mitarbeiter im neuen Portal (Sebastian 17.12.2026). --}}
    @php $nochAlt = $this->nochImAltenPortal(); @endphp
    <div class="rounded-lg border border-gray-200 bg-white p-4 space-y-3">
        <h2 class="text-base font-semibold">Neues Mitarbeiterportal für alle</h2>
        <label class="flex items-start gap-2 text-sm">
            <input type="checkbox" wire:model="portalNeuFuerAlle" class="mt-0.5 rounded border-gray-300" {{ $zeitGesperrt ? 'disabled' : '' }}>
            <span>
                <span class="block font-medium text-gray-700">Alle aktiven Mitarbeiter nutzen das neue Portal</span>
                <span class="block text-xs text-gray-500">Neu angelegte und wieder aktive Mitarbeiter starten sofort im neuen Portal. Achtung: Wer heute noch im alten Portal ist, wird nach dem Einschalten innerhalb von zehn Minuten ebenfalls umgestellt. Alte Links führen danach automatisch ins neue Portal. Das Umstellen selbst verschickt nichts; alles, was bisher nur für die Pilotgruppe galt (Themen-Auswahl in WhatsApp, Einchecken, Vorschuss), gilt danach für alle. Ausschalten stellt niemanden zurück.</span>
            </span>
        </label>
        <p class="text-xs text-gray-500">Noch im alten Portal: {{ $nochAlt }} aktive {{ $nochAlt === 1 ? 'Anstellung' : 'Anstellungen' }}.</p>
        @if ($zeitGesperrt)
            <p class="text-xs text-gray-500">Nur ein Freigeber kann das ändern.</p>
        @else
            <p class="text-xs text-gray-500">Wird mit „Speichern“ übernommen.</p>
        @endif
    </div>

    {{-- Kurze Tour im Portal für alle (Sebastian 17.12.2026). --}}
    <div class="rounded-lg border border-gray-200 bg-white p-4 space-y-3">
        <h2 class="text-base font-semibold">Kurze Tour im Portal</h2>
        <label class="flex items-start gap-2 text-sm">
            <input type="checkbox" wire:model="portalTourFuerAlle" class="mt-0.5 rounded border-gray-300" {{ $zeitGesperrt ? 'disabled' : '' }}>
            <span>
                <span class="block font-medium text-gray-700">Tour allen zeigen, die sie noch nicht gesehen haben</span>
                <span class="block text-xs text-gray-500">Wer das neue Portal öffnet und die Tour noch nie gesehen hat, bekommt sie einmal von selbst – auch neu Eingeladene. Sie lässt sich jederzeit überspringen. Wer sie schon gesehen hat, findet sie im Profil unter „Kurze Tour ansehen“.</span>
            </span>
        </label>
        @if ($zeitGesperrt)
            <p class="text-xs text-gray-500">Nur ein Freigeber kann das ändern.</p>
        @else
            <p class="text-xs text-gray-500">Wird mit „Speichern“ übernommen.</p>
        @endif
    </div>

    {{-- Portal als App am Handy (Check-in-Nachbesserungen 12/2026, Baustein D). Übersicht nur lesend. --}}
    @php
        $appUebersicht = $this->portalAppUebersicht();
        $appGrundNamen = array_map(static fn ($g) => $g['kurz'], \Platform\Recruiting\Support\PortalAppRegel::GRUENDE);
    @endphp
    <div class="rounded-lg border border-gray-200 bg-white p-4 space-y-3">
        <h2 class="text-base font-semibold">Portal als App am Handy</h2>
        <label class="flex items-start gap-2 text-sm">
            <input type="checkbox" wire:model="portalAppPflicht" class="mt-0.5 rounded border-gray-300" {{ $zeitGesperrt ? 'disabled' : '' }}>
            <span>
                <span class="block font-medium text-gray-700">Am Handy zur App auffordern</span>
                <span class="block text-xs text-gray-500">Wer das neue Portal am Handy im Browser öffnet, sieht zuerst eine Seite mit der Anleitung, wie er es als App ablegt. Über „Geht bei mir nicht“ kommt jeder trotzdem ins Portal; nach dem dritten Mal oder bei „kein eigenes Handy“ erscheint die Seite bei dieser Person nicht mehr. Am Rechner erscheint sie nie. Erst einschalten, wenn Ablage und Benachrichtigung auf einem echten iPhone und einem echten Android-Handy ausprobiert sind.</span>
            </span>
        </label>
        @if ($zeitGesperrt)
            <p class="text-xs text-gray-500">Nur ein Freigeber kann das ändern.</p>
        @else
            <p class="text-xs text-gray-500">Wird mit „Speichern“ übernommen.</p>
        @endif

        <div class="grid grid-cols-2 gap-2 text-sm md:grid-cols-4">
            <div class="rounded border border-gray-200 p-2"><div class="text-lg font-semibold">{{ $appUebersicht['als_app'] }}</div><div class="text-xs text-gray-500">Haben die App</div></div>
            <div class="rounded border border-gray-200 p-2"><div class="text-lg font-semibold">{{ $appUebersicht['push_an'] }}</div><div class="text-xs text-gray-500">Benachrichtigungen an</div></div>
            <div class="rounded border border-gray-200 p-2"><div class="text-lg font-semibold">{{ $appUebersicht['push_abgelehnt'] }}</div><div class="text-xs text-gray-500">Benachrichtigungen abgelehnt</div></div>
            <div class="rounded border border-gray-200 p-2"><div class="text-lg font-semibold">{{ $appUebersicht['befreit'] }}</div><div class="text-xs text-gray-500">In Ruhe gelassen</div></div>
        </div>
        <p class="text-xs text-gray-500">Gezählt wird je Person, gemeldet von der App selbst. „In Ruhe gelassen“ heißt: dreimal „Geht bei mir nicht“ oder kein eigenes Handy.</p>

        <div class="text-sm">
            <div class="mb-1 font-medium text-gray-700">„Geht bei mir nicht“ nach Grund</div>
            <div class="flex flex-wrap gap-x-4 gap-y-1 text-xs text-gray-600">
                @foreach ($appUebersicht['gruende'] as $appGrund => $appAnzahl)
                    <span>{{ $appGrundNamen[$appGrund] ?? $appGrund }}: <strong>{{ $appAnzahl }}</strong></span>
                @endforeach
            </div>
        </div>

        @if ($appUebersicht['meldungen'] === 0)
            <p class="text-xs text-gray-500">Noch keine Meldungen.</p>
        @else
            <p class="text-xs text-gray-500">
                {{ $appUebersicht['meldungen'] }} {{ $appUebersicht['meldungen'] === 1 ? 'Meldung' : 'Meldungen' }}.
                Wer was gemeldet hat, steht im
                <a href="{{ route('recruiting.dashboard.hr-desk', ['tab' => 'mitarbeiter', 'liste' => 'app']) }}" class="text-blue-700 hover:underline">HR-Schreibtisch unter Mitarbeiter → App-Meldungen</a>.
            </p>
        @endif
    </div>
    @endif

    @if (in_array($bereich, ['alle', 'zugriffe'], true))
    <div class="rounded-lg border border-gray-200 bg-white p-4 space-y-3">
        <h2 class="text-base font-semibold">Erledigte Zeiten wieder öffnen</h2>
        <label class="block text-sm">
            <span class="mb-1 block font-medium text-gray-700">Erledigte Zeiten wieder öffnen: auf diese Adressen einschränken</span>
            <textarea wire:model="zeitEntsperrenEmails" rows="3" placeholder="chef@rheingedeck.de" {{ $zeitGesperrt ? 'disabled' : '' }}
                      class="w-full rounded-lg border border-gray-300 px-3 py-2 font-mono text-sm focus:border-blue-500 focus:ring-blue-500 disabled:bg-gray-100 disabled:text-gray-500"></textarea>
            <span class="mt-1 block text-xs text-gray-500">Eine Adresse pro Zeile. Leer heißt: jeder mit eigener Anmeldung. Der Eventzugang darf es nie.</span>
        </label>
        @if ($zeitGesperrt)
            <p class="text-xs text-gray-500">Nur ein Freigeber kann das ändern.</p>
        @endif
    </div>
    @endif

    @if (in_array($bereich, ['alle', 'zugriffe'], true))
    <div class="rounded-lg border border-gray-200 bg-white p-4 space-y-2">
        <h2 class="text-base font-semibold">Zugriff „Schulungsbewertung"</h2>
        <p class="text-sm text-gray-600">
            Konten auf dieser Liste sehen die schlanke Schulungs-Nachbereitung: Anwesenheit setzen,
            bewerten, Klärung an HR schicken. <span class="font-medium">Kein Lohn, kein Vertragsversand,
            keine Bewerber- oder Mitarbeiter-Akten.</span> Bewusst getrennt von der Liste „Nur Veranstaltungen“ — ein Konto
            darf auf beiden stehen und sieht dann beides.
        </p>
        <label class="block text-sm">
            <span class="mb-1 block font-medium text-gray-700">E-Mail-Adressen (eine pro Zeile)</span>
            <textarea wire:model="trainingLeaderEmails" rows="3" placeholder="event@rheingedeck.de"
                      class="w-full rounded-lg border border-gray-300 px-3 py-2 font-mono text-sm focus:border-blue-500 focus:ring-blue-500"></textarea>
        </label>
        <p class="text-xs text-gray-500">Wird mit „Speichern“ übernommen. Gilt ab dem nächsten Seitenaufruf des Kontos.</p>
    </div>
    @endif

    @if (in_array($bereich, ['alle', 'disposition'], true))
    @php
        $linkReport = $this->contactLinkReport;
        $linkSkips = collect($linkReport['rows'])->where('state', 'skip')->count();
        // Der Zähler zählt nur die (ggf. gekappten) angezeigten Zeilen — bei Kappung
        // koennen weitere Skips ausserhalb der Anzeige liegen, daher "mindestens".
        $linkSkipsCapped = $linkReport['total'] > count($linkReport['rows']);
        $linkSkipsLabel = $linkSkipsCapped ? ('mindestens ' . $linkSkips) : (string) $linkSkips;
        // Bei "mindestens n" ist die Zahl eine Untergrenze, also immer Plural —
        // ausser sie steht fuer sich und ist genau 1.
        $linkSkipsSentence = (!$linkSkipsCapped && $linkSkips === 1)
            ? ($linkSkipsLabel . ' Fall braucht')
            : ($linkSkipsLabel . ' Fälle brauchen');
    @endphp
    <div class="rounded-lg border border-gray-200 bg-white p-4 space-y-3">
        <div class="flex items-center justify-between">
            <h2 class="text-base font-semibold">CRM-Zuordnung offen ({{ $linkReport['total'] }})</h2>
            <span class="text-xs text-gray-500">Der Abgleich läuft stündlich automatisch.</span>
        </div>
        <label class="flex items-center gap-2 text-sm">
            <input type="checkbox" wire:model="contactBackfillEnabled" class="rounded border-gray-300">
            <span class="text-gray-700">Automatischer CRM-Abgleich (stündlich) — legt fehlende Kontakte automatisch an</span>
        </label>
        <p class="text-xs text-gray-400 -mt-2">Wird mit dem Speichern-Button oben übernommen. Ausgeschaltet läuft der stündliche Lauf als No-op; ein Aufruf von Hand bleibt möglich.</p>
        <p class="text-sm text-gray-600">
            Mitarbeiter ohne verknüpften CRM-Kontakt erscheinen in der Kommunikation nur mit Telefonnummer und werden bei zwei Personalnummern nicht als eine Person erkannt.
            <strong>{{ $linkSkipsSentence }}</strong> eine manuelle Zuordnung in der MA-Akte.
        </p>
        @if ($linkReport['rows'] === [])
            <div class="rounded bg-green-50 p-3 text-sm text-green-800">Alle aktiven Mitarbeiter haben einen CRM-Kontakt.</div>
        @else
            <table class="w-full text-sm">
                <thead class="text-left text-gray-500">
                    <tr>
                        <th class="px-2 py-1 font-medium">Mitarbeiter</th>
                        <th class="px-2 py-1 font-medium">PNr</th>
                        <th class="px-2 py-1 font-medium">Status</th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-gray-100">
                    @foreach ($linkReport['rows'] as $row)
                        <tr>
                            <td class="px-2 py-1.5">
                                <a href="{{ route('recruiting.employees.show', $row['employee_id']) }}" class="text-blue-600 hover:underline">{{ $row['name'] !== '' ? $row['name'] : ('#' . $row['employee_id']) }}</a>
                            </td>
                            <td class="px-2 py-1.5 tabular-nums text-gray-600">{{ $row['personnel_number'] !== '' ? $row['personnel_number'] : '—' }}</td>
                            <td class="px-2 py-1.5">
                                @if ($row['state'] === 'skip')
                                    <span class="rounded bg-amber-50 px-1.5 py-0.5 text-xs text-amber-700">manuell zuordnen</span>
                                @else
                                    <span class="rounded bg-blue-50 px-1.5 py-0.5 text-xs text-blue-700">automatisch</span>
                                @endif
                                <span class="ml-1 text-xs text-gray-500">{{ $row['reason'] }}</span>
                            </td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
            @if ($linkReport['total'] > count($linkReport['rows']))
                <div class="text-xs text-gray-500">Zeigt die ersten {{ count($linkReport['rows']) }} von {{ $linkReport['total'] }}.</div>
            @endif
        @endif
    </div>
    @endif

    @if (in_array($bereich, ['mitarbeiter', 'zugriffe', 'disposition'], true))
    <div class="flex items-center gap-3">
        <button wire:click="save" class="rounded bg-blue-600 px-4 py-2 text-sm font-medium text-white hover:bg-blue-700">Speichern</button>
        @if ($saved)
            <span class="text-sm text-green-600">✓ Gespeichert</span>
        @elseif ($errors->any())
            <span class="text-sm text-red-600">Nicht gespeichert: {{ $errors->first() }}</span>
        @endif
    </div>
    @endif
</div>
