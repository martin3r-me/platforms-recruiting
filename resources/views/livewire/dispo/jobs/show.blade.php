{{-- Jobs anbieten → Seite einer Anfrage (Spec 2026-10-12 §4.6–4.7). Du-Form; eine Zusage ist nie „gebucht“. --}}
@php
    $anfrage = $this->vorgang;
    $schichten = $this->schichten;
    $fortschritt = $this->fortschritt;
    $wellen = $this->wellen;
    $rueck = $this->rueckmeldungen;
    $letzteLieferung = $this->letzteLieferung;
    $filialLabel = \Platform\Recruiting\Support\Filialen::code($anfrage->filial_nr) ?? ('#' . $anfrage->filial_nr);
    $anlassLabel = ($anfrage->anlass ?? '') !== '' ? \Platform\Recruiting\Services\Zas\Dispo\Jobs\DispoJobAnlass::label((string) $anfrage->anlass) : '—';
    $modusLabel = $anfrage->modus === \Platform\Recruiting\Models\RecDispoJobRequest::MODUS_ZUERST ? 'Wer zuerst kommt' : 'Alle Zusagen sammeln';
    $statusLabel = match (true) {
        !$offen => 'abgeschlossen' . ($anfrage->closed_at ? ' am ' . $anfrage->closed_at->format('d.m.Y') : ''),
        $anfrage->status === \Platform\Recruiting\Models\RecDispoJobRequest::STATUS_LAEUFT => 'läuft',
        default => 'wartet auf den Start',
    };
    $statusKlasse = !$offen ? 'border-gray-200 bg-gray-50 text-gray-600' : 'border-green-200 bg-green-50 text-green-700';
    // Haengende Wellen pollen nicht im 3-s-Takt — da kommt so schnell nichts.
    $irgendwasLaeuft = collect($wellen)->contains(fn ($w) => $w['laeuft'] || ($w['faellig'] && !$w['haengt']));
    // Laufende/startende Welle: alle 3 s. Sonst (auch bei geplanten Wellen) leise alle 30 s, damit neue Zusagen erscheinen.
    $poll = !$offen ? '' : ($irgendwasLaeuft ? 'wire:poll.3s' : 'wire:poll.visible.30s');
    $schliessenText = 'Anfrage abschließen? Danach kann niemand mehr zusagen und geplante Wellen starten nicht mehr.';
    // Versandweg + Freigabe (Spec 2026-11-13 §6.4, Markus 13.11.2026).
    $istPortal = $anfrage->istPortal();
    $wegLabel = $istPortal ? 'Mitarbeiterportal' : 'WhatsApp';
    $darfSenden = $anfrage->darfSenden();
    $wartetFreigabe = $offen && $anfrage->wartetAufFreigabe();
    $freigabeAbgelehnt = $offen && $anfrage->freigabeAbgelehnt();
    if ($wartetFreigabe) {
        $statusLabel = 'wartet auf Freigabe';
        $statusKlasse = 'border-amber-200 bg-amber-50 text-amber-700';
    } elseif ($freigabeAbgelehnt) {
        $statusLabel = 'Freigabe abgelehnt';
        $statusKlasse = 'border-red-200 bg-red-50 text-red-700';
    }
    $freigabeNamen = $anfrage->freigabe_beantragt_at !== null ? $this->freigabeNamen : [];
    $freigabeWer = fn ($id) => $id !== null ? ($freigabeNamen[(int) $id] ?? ('Nutzer #' . (int) $id)) : 'unbekannt';
    $freigabeZeilen = [];
    if ($anfrage->freigabe_beantragt_at !== null) {
        $freigabeZeilen[] = 'Freigabe beantragt von ' . $freigabeWer($anfrage->freigabe_beantragt_by_user_id) . ' am ' . $anfrage->freigabe_beantragt_at->format('d.m.Y H:i') . ' Uhr';
    }
    if ($anfrage->freigegeben_at !== null) {
        $freigabeZeilen[] = 'Freigegeben von ' . $freigabeWer($anfrage->freigegeben_by_user_id) . ' am ' . $anfrage->freigegeben_at->format('d.m.Y H:i') . ' Uhr';
    }
    if ($anfrage->freigabe_abgelehnt_at !== null) {
        $freigabeZeilen[] = 'Abgelehnt von ' . $freigabeWer($anfrage->freigabe_abgelehnt_by_user_id) . ' am ' . $anfrage->freigabe_abgelehnt_at->format('d.m.Y H:i') . ' Uhr'
            . (($anfrage->freigabe_ablehnungsgrund ?? '') !== '' ? ' — Grund: ' . $anfrage->freigabe_ablehnungsgrund : '');
    }
    // Bestaetigung wörtlich aus Spec 6.4; N = Obergrenze je Welle, ohne Obergrenze alle passenden.
    $freigabeN = $anfrage->welle_max !== null ? 'bis zu ' . (int) $anfrage->welle_max . ' Personen' : 'alle passenden Personen';
    $freigabeText = 'Mit der Freigabe gehen alle Wellen dieser Anfrage per WhatsApp raus, auch die automatischen Folgewellen. Welle 1 startet sofort an ' . $freigabeN . '.';
    // Gesamtpruefung I3: geplanter Start in der Zukunft wird genannt statt „sofort“.
    $freigabeStart = $wartetFreigabe && $this->istFreigeber ? $this->startGeplant() : null;
    if ($freigabeStart !== null) {
        $freigabeText = 'Mit der Freigabe gehen alle Wellen dieser Anfrage per WhatsApp raus, auch die automatischen Folgewellen. Welle 1 startet am '
            . $freigabeStart->format('d.m.') . ' um ' . $freigabeStart->format('H:i') . ' Uhr an ' . $freigabeN . '.';
    }
    // Gesamtpruefung Minor 1: Weg nur bei Portal-Anfragen oder beantragter Freigabe — sonst Kopf wie vor dem Versandweg.
    $wegZeigen = $istPortal || $anfrage->freigabe_beantragt_at !== null;
    $portalText = 'Anfrage stattdessen im Mitarbeiterportal bereitstellen? Es geht nichts per WhatsApp raus, Welle 1 startet.';
    $standVerb = $istPortal ? 'im Portal bereitgestellt' : 'angeschrieben';
@endphp
<div class="p-6 space-y-6" {!! $poll !!}>
    {{-- ============================ Kopf ============================ --}}
    <div class="flex flex-wrap items-start justify-between gap-4">
        <div>
            <a href="{{ route('recruiting.dispo.jobs.index') }}" class="text-sm text-blue-700 hover:underline">← Jobs anbieten</a>
            <h1 class="mt-1 text-xl font-semibold">Anfrage {{ $filialLabel }} · {{ $anfrage->zeitraum_von->format('d.m.') }}–{{ $anfrage->zeitraum_bis->format('d.m.Y') }}</h1>
            <div class="mt-1 flex flex-wrap items-center gap-2 text-sm text-gray-600">
                <span class="rounded-full border px-2 py-0.5 text-xs {{ $statusKlasse }}">{{ $statusLabel }}</span>
                <span>{{ $modusLabel }}</span>
                <span>· Anlass: {{ $anlassLabel }}</span>
                @if ($wegZeigen)
                    <span>· Weg: {{ $wegLabel }}</span>
                @endif
            </div>
            <div class="mt-0.5 text-xs text-gray-400">Vorlage {{ $this->vorlageName }}</div>
        </div>
        @if ($offen)
            <div class="flex flex-wrap items-center gap-2">
                @if ($anfrage->welle_abstand_minuten !== null)
                    <button type="button" wire:click="automatikStoppen" wire:confirm="Keine weiteren automatischen Wellen? Eine wartende automatische Welle wird gelöscht."
                            class="rounded-lg border border-gray-300 px-3 py-1.5 text-sm text-gray-700 hover:bg-gray-50">Automatische Wellen stoppen</button>
                @else
                    <span class="text-xs text-gray-400">Automatische Wellen: aus</span>
                @endif
                <button type="button" wire:click="abschliessen" wire:confirm="{{ $schliessenText }}"
                        class="rounded-lg border border-gray-300 px-3 py-1.5 text-sm text-gray-700 hover:bg-gray-50">Anfrage abschließen</button>
            </div>
        @endif
    </div>

    @if ($fehler !== '')
        <div class="rounded-lg border border-red-200 bg-red-50 px-4 py-2 text-sm text-red-800">{{ $fehler }}</div>
    @endif
    @if ($hinweis !== '')
        <div class="rounded-lg border border-green-200 bg-green-50 px-4 py-2 text-sm text-green-800">{{ $hinweis }}</div>
    @endif

    {{-- ============================ Freigabe (Spec 6.4) ============================ --}}
    @if ($freigabeZeilen !== [])
        <div class="rounded-lg border p-4 space-y-2 text-sm {{ $wartetFreigabe ? 'border-amber-200 bg-amber-50/50' : ($freigabeAbgelehnt ? 'border-red-200 bg-red-50/50' : 'border-gray-200 bg-white') }}">
            <div class="font-medium text-gray-700">Freigabe</div>
            @foreach ($freigabeZeilen as $freigabeZeile)
                <div class="text-gray-600">{{ $freigabeZeile }}</div>
            @endforeach
            @if ($wartetFreigabe)
                @if ($this->istFreigeber)
                    <div class="flex flex-wrap items-center gap-2 pt-1">
                        <button type="button" wire:click="freigeben" wire:confirm="{{ $freigabeText }}" wire:loading.attr="disabled" wire:target="freigeben"
                                class="rounded-lg bg-blue-600 px-4 py-2 text-sm font-medium text-white hover:bg-blue-700">Freigeben</button>
                        <button type="button" wire:click="ablehnenUmschalten"
                                class="rounded-lg border border-gray-300 px-4 py-2 text-sm text-gray-700 hover:bg-gray-50">{{ $ablehnenOffen ? 'Doch nicht ablehnen' : 'Ablehnen' }}</button>
                    </div>
                    @if ($ablehnenOffen)
                        <div class="flex flex-wrap items-center gap-2">
                            <input type="text" maxlength="255" wire:model="ablehnGrund" placeholder="Kurzer Grund (optional)"
                                   class="w-full max-w-md rounded border border-gray-300 px-2 py-1 text-sm">
                            <button type="button" wire:click="ablehnen" wire:loading.attr="disabled" wire:target="ablehnen"
                                    class="rounded-lg border border-red-300 px-3 py-1.5 text-sm text-red-700 hover:bg-red-50">Ablehnen</button>
                        </div>
                    @endif
                @else
                    <div class="text-amber-800">Es geht noch nichts raus. Die Anfrage wartet auf die Freigabe durch den hinterlegten Freigeber.</div>
                @endif
            @elseif ($freigabeAbgelehnt)
                <div class="text-red-800">Es geht nichts raus. Du kannst die Angebote stattdessen im Mitarbeiterportal bereitstellen oder die Anfrage schließen.</div>
                <div class="flex flex-wrap items-center gap-2 pt-1">
                    <button type="button" wire:click="insPortal" wire:confirm="{{ $portalText }}" wire:loading.attr="disabled" wire:target="insPortal"
                            class="rounded-lg bg-blue-600 px-4 py-2 text-sm font-medium text-white hover:bg-blue-700">Stattdessen im Portal bereitstellen</button>
                    <button type="button" wire:click="abschliessen" wire:confirm="{{ $schliessenText }}"
                            class="rounded-lg border border-gray-300 px-4 py-2 text-sm text-gray-700 hover:bg-gray-50">Anfrage schließen</button>
                </div>
            @endif
        </div>
    @endif

    {{-- ============================ Wellen ============================ --}}
    <div class="rounded-lg border border-gray-200 bg-white p-4 space-y-3">
        <div class="flex items-center justify-between">
            <div class="font-medium text-gray-700">Wellen</div>
            @if ($offen && $darfSenden)
                <button type="button" wire:click="neueWelleUmschalten" class="text-sm text-blue-700 hover:underline">{{ $neueWelleOffen ? 'Schließen' : 'Neue Welle' }}</button>
            @endif
        </div>
        {{-- Spec 2026-11-20 Punkt 2: Wellenplan zu Ende, danach wurde jemand ausgetragen. --}}
        @php $wiederFrei = $this->wiederFrei; @endphp
        @if ($wiederFrei > 0 && !$neueWelleOffen)
            <div class="flex flex-wrap items-center gap-3 rounded-lg border border-amber-200 bg-amber-50 px-3 py-2 text-sm text-amber-800">
                <span>{{ $wiederFrei }} {{ $wiederFrei === 1 ? 'Platz' : 'Plätze' }} wieder frei</span>
                <button type="button" wire:click="neueWelleUmschalten" class="rounded-lg border border-amber-300 bg-white px-3 py-1 text-sm text-amber-800 hover:bg-amber-100">Neue Welle starten</button>
            </div>
        @endif
        @forelse ($wellen as $w)
            @php
                $stand = $w['stand'];
                // Fehlerzeilen der Welle (Vorlagen-Stopp, Abbruch, einzelne Empfaenger) — sonst nirgends sichtbar.
                $standFehler = array_values(array_filter(array_map('strval', (array) ($stand['errors'] ?? [])), fn ($z) => $z !== ''));
                $standFertig = (bool) ($stand['done'] ?? false);
                $standLeer = (int) ($stand['total'] ?? 0) === 0 && $standFertig;
                $welleGestoppt = $standLeer && $standFehler !== [];
                $standToepfe = [];
                foreach ((array) ($stand['skipped_toepfe'] ?? []) as $topfKey => $topfAnzahl) {
                    if ((int) $topfAnzahl > 0) {
                        $standToepfe[] = (int) $topfAnzahl . ' ' . ($toepfeLabels[$topfKey] ?? $topfKey);
                    }
                }
                if ($w['laeuft']) {
                    $wZeit = 'läuft seit ' . $w['gestartet']->format('H:i') . ' Uhr';
                } elseif ($w['fertig'] !== null && $w['gestartet'] !== null) {
                    $wZeit = 'gestartet ' . $w['gestartet']->format('d.m. H:i') . ' · fertig ' . $w['fertig']->format('H:i') . ' Uhr';
                } elseif ($w['fertig'] !== null) {
                    $wZeit = 'beendet ' . $w['fertig']->format('d.m. H:i') . ' Uhr';
                } elseif (!$offen && $w['wartet']) {
                    // Der Job beansprucht Wellen geschlossener Anfragen nicht mehr — kein Fall fuer den Hintergrunddienst.
                    $wZeit = 'Startet nicht mehr — die Anfrage ist abgeschlossen.';
                } elseif ($w['wartet'] && $w['vor_freigabe']) {
                    // Der Job laesst die Welle vor der Freigabe liegen (Spec 6.4).
                    $wZeit = $freigabeAbgelehnt ? 'Startet nicht — die Freigabe wurde abgelehnt.' : 'Startet nach der Freigabe.';
                } elseif ($w['geplant'] !== null && $w['geplant']->isFuture()) {
                    $wZeit = 'geplant für ' . $w['geplant']->format('d.m. H:i') . ' Uhr';
                } elseif ($w['haengt']) {
                    $wZeit = 'Die Welle wurde noch nicht gestartet — läuft der Hintergrunddienst?';
                } else {
                    $wZeit = 'startet gleich';
                }
                $wHaengtHinweis = $offen && $w['haengt'];
                $abbrechenText = 'Welle ' . $w['nr'] . ' abbrechen? Sie wird gelöscht, niemand wird angeschrieben.';
            @endphp
            <div wire:key="welle-{{ $w['id'] }}" class="rounded-lg border border-gray-100 p-3 text-sm">
                <div class="flex flex-wrap items-center justify-between gap-2">
                    <div>
                        <span class="font-semibold">Welle {{ $w['nr'] }}</span>
                        <span class="text-gray-600">· {{ implode(', ', $w['gruppen']) }}</span>
                        <span class="text-gray-500">· {{ implode(', ', $w['bloecke']) }}</span>
                        <span class="text-gray-500">· {{ $w['stati'] }}</span>
                        @if ($w['firmen'] !== '')
                            <span class="text-gray-500">· {{ $w['firmen'] }}</span>
                        @endif
                        @if ($w['nur_passend'])
                            <span class="text-gray-500">· nur passende Tätigkeit</span>
                        @endif
                        @if ($w['auto'])
                            <span class="text-gray-400">· automatisch</span>
                        @endif
                        @if ($w['gestoppt'] !== null)
                            <span class="rounded-full border border-green-200 bg-green-50 px-2 py-0.5 text-xs text-green-700">{{ $w['gestoppt'] }}</span>
                        @endif
                    </div>
                    <div class="flex items-center gap-3 text-xs text-gray-500">
                        <span @class(['font-medium text-amber-700' => $wHaengtHinweis])>{{ $wZeit }}</span>
                        @if ($w['wartet'] && $darfSenden)
                            <button type="button" wire:click="abbrechen({{ $w['id'] }})" wire:confirm="{{ $abbrechenText }}" class="text-red-600 hover:underline">Abbrechen</button>
                        @endif
                    </div>
                </div>
                @if ($stand !== null)
                    <div class="mt-1 text-xs text-gray-600">
                        @if ($welleGestoppt)
                            <div class="text-red-700">
                                <div class="font-medium">{{ $istPortal ? 'Diese Welle konnte nicht im Portal bereitgestellt werden:' : 'Diese Welle konnte nicht gesendet werden:' }}</div>
                                @foreach ($standFehler as $fehlerZeile)
                                    <div>{{ $fehlerZeile }}</div>
                                @endforeach
                            </div>
                        @elseif ($standLeer)
                            Niemand übrig — alle aus der Auswahl sind schon angeschrieben oder fallen heraus.
                        @else
                            <strong>{{ (int) ($stand['sent'] ?? 0) }}</strong> von {{ (int) ($stand['total'] ?? 0) }} {{ $standVerb }}
                            @if ((int) ($stand['failed'] ?? 0) > 0)
                                · <span class="text-red-700">{{ (int) $stand['failed'] }} nicht zugestellt</span>
                            @endif
                            @if (!$standFertig)
                                · läuft …
                            @endif
                            @if ($standFehler !== [])
                                <div class="text-red-700">
                                    @foreach ($standFehler as $fehlerZeile)
                                        <div>{{ $fehlerZeile }}</div>
                                    @endforeach
                                </div>
                            @endif
                        @endif
                        @if ($standToepfe !== [])
                            <div class="text-gray-500">Nicht angeschrieben: {{ implode(' · ', $standToepfe) }}</div>
                        @endif
                    </div>
                @elseif ($w['laeuft'])
                    <div class="mt-1 text-xs text-gray-500">läuft …</div>
                @endif
            </div>
        @empty
            <p class="text-sm text-gray-500">Noch keine Welle.</p>
        @endforelse

        {{-- Neue Welle: gleiche Auswahl wie Schritt 3; wer in dieser Anfrage schon angeschrieben ist, fällt heraus. --}}
        @if ($neueWelleOffen && $offen)
            @php
                $bloecke = $this->blockOptionen;
                $baender = \Platform\Recruiting\Services\Zas\Dispo\Jobs\DispoEinsatzZaehler::BAENDER;
                $wz = $wZahlen ?? ['empfaenger' => 0, 'namen' => [], 'toepfe' => [], 'mit_passend' => 0, 'ohne_vertrag' => 0, 'rest' => 0];
                $wPersonen = $wz['empfaenger'] === 1 ? 'Person' : 'Personen';
                $wRest = (int) ($wz['rest'] ?? 0);
                $wStartText = $wStartModus === 'spaeter' ? 'in ' . (ctype_digit(trim($wMinuten)) ? (int) trim($wMinuten) : '?') . ' Minuten' : 'jetzt';
                $wBestaetigung = 'Neue Welle ' . $wStartText . ' starten? Laut Vorschau werden ' . $wz['empfaenger'] . ' ' . $wPersonen . ' angeschrieben — die genaue Zahl wird beim Start neu berechnet.';
            @endphp
            <div class="rounded-lg border border-blue-100 bg-blue-50/40 p-3 space-y-3">
                <div class="grid grid-cols-1 gap-4 lg:grid-cols-3 text-sm">
                    <div class="space-y-1">
                        <div class="font-medium text-gray-700">Mitarbeiterfiliale</div>
                        @foreach ($bloecke as $b)
                            @php $blockWert = $b['block'] === null ? \Platform\Recruiting\Services\Zas\Dispo\Jobs\DispoJobZahlen::OHNE : (string) $b['block']; @endphp
                            <label wire:key="wblock-{{ $blockWert }}" class="flex cursor-pointer items-center gap-2">
                                <input type="checkbox" value="{{ $blockWert }}" wire:model.live="wBloecke" class="rounded border-gray-300">
                                <span>{{ $b['label'] }}
                                    @foreach ($b['firmen'] as $firma => $fz)
                                        <span class="text-gray-500">· {{ $firma }} {{ $fz['aktiv'] }}</span>
                                    @endforeach
                                    @if ($b['inaktiv'] > 0)
                                        <span class="text-gray-400">· {{ number_format($b['inaktiv'], 0, ',', '.') }} inaktiv (werden nicht angeschrieben)</span>
                                    @endif
                                </span>
                            </label>
                        @endforeach
                        <div class="pt-2 font-medium text-gray-700">Gesellschaft</div>
                        @foreach (\Platform\Recruiting\Services\Zas\Dispo\Jobs\DispoGesellschaft::ALLE as $firmaKey => $firmaLabel)
                            <label wire:key="wfirma-{{ $firmaKey }}" class="flex cursor-pointer items-center gap-2">
                                <input type="checkbox" value="{{ $firmaKey }}" wire:model.live="wFirmen" class="rounded border-gray-300">
                                <span>{{ $firmaLabel }}</span>
                            </label>
                        @endforeach
                        <div class="pt-2 font-medium text-gray-700">Status in ZAS</div>
                        @foreach (\Platform\Recruiting\Services\Zas\Dispo\Jobs\DispoJobRecipientPlanner::STATI as $statusKey => $statusLabel)
                            @php $statusAnzahl = (int) ($wz['je_status'][$statusKey] ?? 0); @endphp
                            <label wire:key="wstatus-{{ $statusKey }}" class="flex cursor-pointer items-center gap-2">
                                <input type="checkbox" value="{{ $statusKey }}" wire:model.live="wStati" class="rounded border-gray-300">
                                <span>{{ $statusLabel }} <span class="text-gray-500">· {{ $statusAnzahl }}</span></span>
                            </label>
                        @endforeach
                    </div>
                    <div class="space-y-1">
                        <div class="font-medium text-gray-700">Gruppen nach Einsätzen in diesem Monat</div>
                        @foreach ($baender as $bandKey => $bandLabel)
                            <label wire:key="wband-{{ $bandKey }}" class="flex cursor-pointer items-center gap-2">
                                <input type="checkbox" value="{{ $bandKey }}" wire:model.live="wGruppen" class="rounded border-gray-300">
                                <span>{{ $bandLabel }}</span>
                            </label>
                        @endforeach
                        <label class="mt-2 flex cursor-pointer items-start gap-2">
                            <input type="checkbox" wire:model.live="wNurPassend" class="mt-0.5 rounded border-gray-300">
                            <span>nur mit passender Tätigkeit <span class="text-gray-500">· {{ $wz['mit_passend'] }}</span></span>
                        </label>
                    </div>
                    <div class="space-y-2">
                        <label class="flex flex-wrap items-center gap-2">
                            <span>Pro Welle höchstens</span>
                            <input type="number" min="1" max="9999" inputmode="numeric" placeholder="alle" wire:model.live.debounce.500ms="wMax" class="w-20 rounded border border-gray-300 px-2 py-1 text-sm">
                            <span>Personen</span>
                        </label>
                        <div>Sendet an <strong>{{ $wz['empfaenger'] }}</strong> {{ $wPersonen }}
                            @if ($wRest > 0)
                                <span class="text-xs text-gray-500">· {{ $wRest }} weitere in späteren Wellen</span>
                            @endif
                        </div>
                        @if ($wz['ohne_vertrag'] > 0)
                            <div class="text-xs text-gray-500">davon {{ $wz['ohne_vertrag'] }} mit Status MA (brauchen neuen Vertrag)</div>
                        @endif
                        @if ($wz['namen'] !== [])
                            <details class="text-xs text-gray-600">
                                <summary class="cursor-pointer">Namen zeigen</summary>
                                <div class="mt-1">{{ implode(', ', $wz['namen']) }}</div>
                            </details>
                        @endif
                        @foreach ($wz['toepfe'] as $topf)
                            <details wire:key="wtopf-{{ $topf['key'] }}" class="text-xs text-gray-600">
                                <summary class="cursor-pointer">{{ $topf['anzahl'] }} {{ $topf['label'] }}</summary>
                                <div class="mt-1">{{ implode(', ', $topf['namen']) }}</div>
                            </details>
                        @endforeach
                        <div class="space-y-1 border-t border-gray-200 pt-2">
                            <label class="flex cursor-pointer items-center gap-2">
                                <input type="radio" value="jetzt" wire:model.live="wStartModus" class="border-gray-300">
                                <span>Jetzt senden</span>
                            </label>
                            <label class="flex cursor-pointer items-center gap-2">
                                <input type="radio" value="spaeter" wire:model.live="wStartModus" class="border-gray-300">
                                <span>In</span>
                                <input type="number" min="1" max="1440" inputmode="numeric" wire:model.live.debounce.500ms="wMinuten" class="w-20 rounded border border-gray-300 px-2 py-1 text-sm">
                                <span>Minuten senden</span>
                            </label>
                        </div>
                    </div>
                </div>
                <div class="flex justify-end">
                    <button type="button" wire:click="neueWelle" wire:confirm="{{ $wBestaetigung }}" wire:loading.attr="disabled" wire:target="neueWelle"
                            class="rounded-lg bg-blue-600 px-4 py-2 text-sm font-medium text-white hover:bg-blue-700">Welle starten</button>
                </div>
            </div>
        @endif
    </div>

    {{-- ============================ Schichten + Rückmeldungen ============================ --}}
    <div class="space-y-4">
        <div class="font-medium text-gray-700">Schichten und Rückmeldungen</div>
        @php
            $plaetze = $fortschritt['gesucht'] === 1 ? 'Platz' : 'Plätzen';
            $balkenKlasse = $fortschritt['prozent'] >= 100 ? 'bg-green-500' : 'bg-blue-500';
        @endphp
        <div class="rounded-lg border border-gray-200 bg-white p-4 space-y-2">
            <div class="text-sm text-gray-800">
                <strong>{{ $fortschritt['besetzt'] }}</strong> von {{ $fortschritt['gesucht'] }} {{ $plaetze }} besetzt
                @if ($fortschritt['zugesagt'] > $fortschritt['besetzt'])
                    · {{ $fortschritt['zugesagt'] }} Zusagen insgesamt
                @endif
                · {{ $fortschritt['eingetragen'] }} in ZAS eingetragen
                · {{ $fortschritt['angekommen'] }} angekommen
            </div>
            <div class="h-2 w-full overflow-hidden rounded-full bg-gray-100">
                <div class="h-2 rounded-full {{ $balkenKlasse }}" style="width: {{ $fortschritt['prozent'] }}%"></div>
            </div>
        </div>
        @foreach (array_merge($fortschritt['offen'], $fortschritt['voll']) as $s)
            @php
                $zeilen = \Platform\Recruiting\Services\Zas\Dispo\Jobs\DispoJobZusagenSortierung::sortiere(
                    $rueck['zeilen'][$s->id] ?? [], $rueck['info'], $this->zusageSort, $this->zusageRichtung, (string) $s->taetigkeit
                );
                $schichtTitel = implode(' · ', array_filter([
                    $s->event?->name,
                    $s->datum->locale('de')->isoFormat('dd DD.MM.YYYY'),
                    $s->von !== '' ? \Platform\Recruiting\Services\Zas\Dispo\Jobs\DispoJobZeit::spanne($s->von, $s->bis) . ' Uhr' : null,
                    $s->taetigkeit,
                ]));
                $gedecktVonHand = $s->gedeckt_manuell_at !== null;
                $voll = \Platform\Recruiting\Services\Zas\Dispo\Jobs\DispoJobGedeckt::istGedeckt($s, (int) $s->zugesagt, (string) $anfrage->modus);
                // Modus „sammeln“ (Spec 2026-11-20 Punkt 4): genug Zusagen deckt nicht von selbst — nur Hinweis neben dem Knopf.
                $genugSammeln = !$voll && \Platform\Recruiting\Services\Zas\Dispo\Jobs\DispoJobGedeckt::genugZusagen($s, (int) $s->zugesagt);
                $kopfKlasse = $voll ? '-mx-4 -mt-4 rounded-t-lg bg-green-50 px-4 pt-4 pb-2' : '';
                $offeneHaken = count(array_filter($zeilen, fn ($z) => $z->zas_entered_at === null));
                $listeText = \Platform\Recruiting\Services\Zas\Dispo\Jobs\DispoJobZasListe::text(array_map(
                    fn ($z) => $rueck['info'][(int) ($z->offer?->rec_employee_id ?? 0)] ?? ['name' => '#' . (int) ($z->offer?->rec_employee_id ?? 0), 'personnel_number' => '', 'phone' => ''],
                    $zeilen
                ));
                $alleText = $offeneHaken . ' ' . ($offeneHaken === 1 ? 'Zusage' : 'Zusagen') . ' als in ZAS eingetragen markieren?';
            @endphp
            <div wire:key="schicht-{{ $s->id }}" class="rounded-lg border bg-white p-4 space-y-2 {{ $voll ? 'border-green-200' : 'border-gray-200' }}">
                <div class="flex flex-wrap items-center justify-between gap-2 {{ $kopfKlasse }}">
                    <div class="font-medium {{ $voll ? 'text-green-800' : 'text-gray-800' }}">{{ $schichtTitel }}</div>
                    <div class="flex flex-wrap gap-1.5 text-xs">
                        <span class="rounded-full border border-gray-200 px-2 py-0.5 text-gray-700">gesucht {{ $s->gesucht }}</span>
                        <span class="rounded-full border px-2 py-0.5 {{ $voll ? 'border-green-200 bg-green-50 text-green-700' : 'border-gray-200 text-gray-700' }}">zugesagt {{ $s->zugesagt }}</span>
                        <span class="rounded-full border border-gray-200 px-2 py-0.5 text-gray-700">in ZAS eingetragen {{ $s->eingetragen }}</span>
                        <span class="rounded-full border border-gray-200 px-2 py-0.5 text-gray-700">angekommen {{ $s->angekommen }}</span>
                        @if ($voll)
                            <span class="rounded-full border border-green-200 bg-green-50 px-2 py-0.5 text-green-700">{{ $gedecktVonHand ? 'gedeckt (von Hand)' : 'gedeckt' }}</span>
                        @endif
                        @if ($offen)
                            @if ($gedecktVonHand)
                                <button type="button" wire:click="gedecktOeffnen({{ (int) $s->id }})" class="rounded-full border border-gray-300 px-2 py-0.5 text-gray-700 hover:bg-gray-50">wieder öffnen</button>
                            @elseif (!$voll)
                                @if ($genugSammeln)
                                    <span class="rounded-full border border-amber-200 bg-amber-50 px-2 py-0.5 text-amber-700" title="Bei „Alle Zusagen sammeln“ laufen die Wellen weiter, bis du die Schicht als gedeckt markierst.">genug Zusagen – Wellen laufen weiter</span>
                                @endif
                                <button type="button" wire:click="gedecktMarkieren({{ (int) $s->id }})" wire:confirm="Schicht als gedeckt markieren? Sie wird nicht mehr angeboten, bis du sie wieder öffnest."
                                        class="rounded-full border border-gray-300 px-2 py-0.5 text-gray-700 hover:bg-gray-50">als gedeckt markieren</button>
                            @endif
                        @endif
                    </div>
                    @if ($offen && $zeilen !== [])
                        <div class="flex items-center gap-2" x-data="{ ok: false, zeigen: false, kopieren() {
                                const text = $refs.liste.value;
                                if (navigator.clipboard && window.isSecureContext) {
                                    navigator.clipboard.writeText(text).then(() => { this.ok = true; setTimeout(() => this.ok = false, 2000); });
                                } else {
                                    this.zeigen = !this.zeigen;
                                }
                            } }">
                            <button type="button" x-on:click="kopieren()" class="rounded-lg border border-gray-300 px-2 py-1 text-xs text-gray-700 hover:bg-gray-50">
                                <span x-show="!ok">Liste kopieren</span><span x-show="ok" x-cloak>kopiert</span>
                            </button>
                            <textarea x-ref="liste" x-show="zeigen" x-cloak readonly rows="3" class="w-72 rounded border border-gray-300 px-2 py-1 text-xs">{{ $listeText }}</textarea>
                            @if ($offeneHaken > 0)
                                <button type="button" wire:click="alleEintragen({{ (int) $s->id }})" wire:confirm="{{ $alleText }}"
                                        class="rounded-lg border border-gray-300 px-2 py-1 text-xs text-gray-700 hover:bg-gray-50">Alle als in ZAS eingetragen markieren</button>
                            @endif
                        </div>
                    @endif
                </div>
                @php $absagenSchicht = $rueck['absagen'][$s->id] ?? []; @endphp
                @if ($absagenSchicht !== [])
                    <details class="text-xs text-gray-600">
                        @php
                            $nAusgetragen = count(array_filter($absagenSchicht, fn ($ab) => $ab['ausgetragen']));
                            $nKannNicht = count($absagenSchicht) - $nAusgetragen;
                            $absageTitel = implode(' · ', array_filter([
                                $nKannNicht > 0 ? $nKannNicht . ' ' . ($nKannNicht === 1 ? 'Absage' : 'Absagen') . ' („Kann nicht“)' : null,
                                $nAusgetragen > 0 ? $nAusgetragen . ' ausgetragen' : null,
                            ]));
                        @endphp
                        <summary class="cursor-pointer text-amber-700">{{ $absageTitel }}</summary>
                        <ul class="mt-1 space-y-0.5">
                            @foreach ($absagenSchicht as $ab)
                                <li wire:key="absage-{{ $s->id }}-{{ $loop->index }}">
                                    @if ($ab['employee_id'] > 0)
                                        <a href="{{ route('recruiting.employees.show', ['employee' => $ab['employee_id']]) }}" class="text-blue-700 hover:underline">{{ $ab['name'] }}</a>
                                    @else
                                        {{ $ab['name'] }}
                                    @endif
                                    @php $abGrund = $ab['grund'] . ($ab['von'] !== '' ? ' (' . $ab['von'] . ')' : ''); @endphp
                                    · {{ $abGrund }}
                                    @if ($ab['notiz'] !== '')
                                        · „{{ $ab['notiz'] }}“
                                    @endif
                                    · {{ $ab['am'] }}
                                    @if ($ab['ausgetragen'] && $offen && $ab['request_id'] === (int) $anfrage->id)
                                        · <button type="button" wire:click="austragenRueckgaengig({{ (int) $ab['offer_shift_id'] }})" class="text-blue-700 hover:underline">rückgängig</button>
                                    @endif
                                </li>
                            @endforeach
                        </ul>
                    </details>
                @endif
                {{-- „Wer ist an dem Tag frei?“ (Markus 12.11.2026): zum persoenlichen Ansprechen ausserhalb der Wellen. --}}
                @php
                    // Gedeckte Schichten suchen niemanden mehr — dort kein Link (Review 12.11.2026).
                    $freiMoeglich = $offen && !$voll && $s->datum->format('Y-m-d') >= now()->toDateString();
                    $freiHier = $freiMoeglich && $freiOffen === (int) $s->id;
                    $frei = $freiHier ? $this->freieListe : null;
                @endphp
                @if ($freiMoeglich)
                    <div class="text-xs">
                        <button type="button" wire:click="freiUmschalten({{ (int) $s->id }})" class="text-blue-700 hover:underline">
                            {{ $freiHier ? 'Liste schließen' : 'Wer ist an dem Tag frei?' }}
                        </button>
                        <span wire:loading wire:target="freiUmschalten({{ (int) $s->id }})" class="ml-2 text-gray-400">lädt …</span>
                    </div>
                @endif
                @if ($frei !== null)
                    @php
                        $freiAnzahl = count($frei['zeilen']);
                        $freiOhne = [];
                        foreach (\Platform\Recruiting\Services\Zas\Dispo\Jobs\DispoJobFreieListe::OHNE as $ohneKey => $ohneLabel) {
                            if (($frei['ohne'][$ohneKey] ?? 0) > 0) {
                                $freiOhne[] = $frei['ohne'][$ohneKey] . ' ' . $ohneLabel;
                            }
                        }
                        $freiFilialen = $frei['filialen'] === [] ? 'alle Filialen' : 'Filialen dieser Anfrage: ' . implode(', ', $frei['filialen']);
                    @endphp
                    {{-- Suche und Filter laufen im Browser (kein Server-Aufruf je Tastendruck): jede Zeile traegt ihren Suchtext. --}}
                    <div wire:key="frei-{{ $s->id }}" class="rounded-lg border border-blue-100 bg-blue-50/40 p-3 space-y-2"
                         x-data="{
                            q: '',
                            stand: '',
                            passt(el) {
                                if (this.stand !== '' && el.dataset.stand !== this.stand) { return false; }
                                const q = this.q.trim().toLowerCase();
                                if (q === '') { return true; }
                                return el.dataset.suche.includes(q) || el.dataset.suche.includes(q.replace(/\s+/g, ''));
                            },
                            treffer() {
                                return Array.from(this.$refs.zeilen.querySelectorAll('tr')).filter((tr) => this.passt(tr)).length;
                            },
                         }">
                        <div class="text-xs text-gray-700">
                            <strong>{{ $freiAnzahl }}</strong> {{ $freiAnzahl === 1 ? 'Person' : 'Personen' }} mit Tätigkeit „{{ $s->taetigkeit }}“,
                            die am {{ $s->datum->locale('de')->isoFormat('dd DD.MM.') }} weder gebucht sind noch zugesagt haben
                            · {{ $freiFilialen }} · Stand {{ $frei['um'] }} Uhr
                        </div>
                        @if ($freiAnzahl > 0)
                            <div class="flex flex-wrap items-center gap-2 text-xs">
                                <input type="search" x-model="q" placeholder="Name, Telefon oder Filiale suchen"
                                       class="w-64 max-w-full rounded-lg border border-gray-300 bg-white px-2 py-1 text-sm text-gray-900 placeholder-gray-400">
                                <select x-model="stand" class="rounded-lg border border-gray-300 bg-white px-2 py-1 text-sm text-gray-900">
                                    <option value="">alle</option>
                                    <option value="neu">noch nicht angeschrieben</option>
                                    <option value="angeschrieben">angeschrieben, keine Antwort</option>
                                </select>
                                <span class="text-gray-500 tabular-nums"><span x-text="treffer()">{{ $freiAnzahl }}</span> von {{ $freiAnzahl }}</span>
                                <button type="button" x-show="q !== '' || stand !== ''" x-cloak x-on:click="q = ''; stand = ''" class="text-blue-700 hover:underline">zurücksetzen</button>
                            </div>
                            <div class="max-h-96 overflow-y-auto rounded border border-gray-200 bg-white">
                                <table class="w-full text-sm">
                                    <thead class="sticky top-0 bg-white text-left text-xs text-gray-500">
                                        <tr>
                                            <th class="px-3 py-1.5 font-medium">Name</th>
                                            <th class="px-3 py-1.5 font-medium">Telefon</th>
                                            <th class="px-3 py-1.5 font-medium">Filiale</th>
                                            <th class="px-3 py-1.5 font-medium">Status</th>
                                            <th class="px-3 py-1.5 font-medium text-right" title="Einsätze der letzten 30 Tage bis zum Tag der Schicht — wie bei der Reihenfolge der Wellen">Einsätze</th>
                                            <th class="px-3 py-1.5 font-medium">In dieser Anfrage</th>
                                        </tr>
                                    </thead>
                                    <tbody class="divide-y divide-gray-100" x-ref="zeilen">
                                        @foreach ($frei['zeilen'] as $fz)
                                            @php
                                                // Nummer auch in der Schreibweise mit 0 — getippt wird „0176“, gespeichert ist „+49176“.
                                                $fzSuche = mb_strtolower(implode(' ', [$fz['name'], $fz['phone'], preg_replace('/^\+49/', '0', $fz['phone']), $fz['filiale'], $fz['status']]));
                                                $fzStand = $fz['angeschrieben'] ? 'angeschrieben' : 'neu';
                                            @endphp
                                            <tr wire:key="frei-{{ $s->id }}-{{ $fz['anchor'] }}" data-suche="{{ $fzSuche }}" data-stand="{{ $fzStand }}" x-show="passt($el)">
                                                <td class="px-3 py-1.5">
                                                    <a href="{{ route('recruiting.employees.show', ['employee' => $fz['employee_id']]) }}" class="text-blue-700 hover:underline">{{ $fz['name'] }}</a>
                                                </td>
                                                <td class="px-3 py-1.5 whitespace-nowrap tabular-nums">
                                                    @if ($fz['phone'] !== '')
                                                        <a href="tel:{{ $fz['phone'] }}" class="text-gray-800 hover:underline">{{ $fz['phone'] }}</a>
                                                    @else
                                                        <span class="text-gray-400">keine Nummer</span>
                                                    @endif
                                                </td>
                                                <td class="px-3 py-1.5">{{ $fz['filiale'] }}</td>
                                                <td class="px-3 py-1.5">{{ $fz['status'] }}</td>
                                                <td class="px-3 py-1.5 text-right tabular-nums">{{ $fz['einsaetze'] }}</td>
                                                <td class="px-3 py-1.5 text-xs">
                                                    @if ($fz['angeschrieben'])
                                                        <span class="rounded bg-amber-50 px-1.5 py-0.5 text-amber-700">angeschrieben, keine Antwort</span>
                                                    @else
                                                        <span class="text-gray-500">noch nicht angeschrieben</span>
                                                    @endif
                                                </td>
                                            </tr>
                                        @endforeach
                                    </tbody>
                                </table>
                            </div>
                            <div x-show="treffer() === 0" x-cloak class="text-xs text-gray-500">Kein Treffer für diese Suche.</div>
                        @endif
                        @if ($freiOhne !== [])
                            <div class="text-xs text-gray-500">Nicht in der Liste: {{ implode(' · ', $freiOhne) }}</div>
                        @endif
                    </div>
                @endif
                @if ($zeilen === [])
                    <p class="text-xs text-gray-400">Noch keine Zusage.</p>
                @else
                    <table class="w-full text-sm">
                        <thead>
                            <tr class="text-left text-xs text-gray-500">
                                {{-- Sheran 07.12.2026: Standard Nachname; Klick sortiert (auf → ab → zurück auf Name), wie auf der VA-Seite. --}}
                                @php $zusageKopf = fn (string $c, string $label, string $titel = 'Sortieren') => '<button type="button" wire:click="zusagenSortieren(\'' . $c . '\')" class="hover:text-gray-800" title="' . e($titel) . '">' . e($label) . ($this->zusageSort === $c ? ($this->zusageRichtung === 'desc' ? ' ▼' : ' ▲') : '') . '</button>'; @endphp
                                <th class="py-1 pr-3 font-medium whitespace-nowrap">{!! $zusageKopf('name', 'Name', 'Nach Nachname sortieren') !!}</th>
                                <th class="py-1 pr-3 font-medium whitespace-nowrap">{!! $zusageKopf('zusage', 'Zusage', 'Nach Zeitpunkt der Zusage sortieren') !!}</th>
                                <th class="py-1 pr-3 font-medium">Handynummer</th>
                                <th class="py-1 pr-3 font-medium whitespace-nowrap" title="Auftrags-Einsatztage im laufenden Monat">{!! $zusageKopf('einsaetze', 'Einsätze', 'Auftrags-Einsatztage im laufenden Monat — sortieren') !!}</th>
                                <th class="py-1 pr-3 font-medium whitespace-nowrap">{!! $zusageKopf('taetigkeit', 'Tätigkeit', '„passt“ zuerst — sortieren') !!}</th>
                                <th class="py-1 pr-3 font-medium whitespace-nowrap">{!! $zusageKopf('bewertung', 'Bewertung', 'Nach Durchschnitt sortieren') !!}</th>
                                <th class="py-1 pr-3 font-medium whitespace-nowrap" title="„Kann nicht“ auf Jobanfragen in den letzten 60 Tagen">{!! $zusageKopf('absagen', 'Absagen (60 T.)', '„Kann nicht“ auf Jobanfragen in den letzten 60 Tagen — sortieren') !!}</th>
                                <th class="py-1 font-medium">ZAS</th>
                            </tr>
                        </thead>
                        <tbody>
                            @foreach ($zeilen as $z)
                                @php
                                    $maId = (int) ($z->offer?->rec_employee_id ?? 0);
                                    $info = $rueck['info'][$maId] ?? null;
                                    $maName = $info['name'] ?? ('#' . $maId);
                                    $maListenname = $info['listenname'] ?? $maName;
                                    $taetPasst = $info !== null && \Platform\Recruiting\Services\Zas\Dispo\Jobs\DispoJobZusagenInfo::passt((string) $s->taetigkeit, $info['taetigkeiten']);
                                    $taetListe = $info !== null && $info['taetigkeiten'] !== [] ? implode(', ', $info['taetigkeiten']) : 'keine Tätigkeiten aus ZAS';
                                    $bewertung = \Platform\Recruiting\Services\Zas\Dispo\Jobs\DispoJobZusagenInfo::bewertung($info['ratings'] ?? []);
                                @endphp
                                <tr wire:key="zusage-{{ $z->id }}" class="border-t border-gray-100">
                                    <td class="py-1 pr-3">
                                        @if ($maId > 0)
                                            <a href="{{ route('recruiting.employees.show', ['employee' => $maId]) }}" class="text-blue-700 hover:underline">{{ $maListenname }}</a>
                                        @else
                                            {{ $maListenname }}
                                        @endif
                                        @if ($info !== null && $info['ohne_vertrag'])
                                            <span class="ml-1 rounded-full border border-amber-200 bg-amber-50 px-2 py-0.5 text-xs text-amber-700">Status MA – braucht neuen Vertrag</span>
                                        @endif
                                    </td>
                                    <td class="py-1 pr-3 tabular-nums text-gray-600">{{ $z->accepted_at->format('d.m. H:i') }}</td>
                                    <td class="py-1 pr-3 tabular-nums text-gray-600">{{ ($info['phone'] ?? '') !== '' ? $info['phone'] : '–' }}</td>
                                    <td class="py-1 pr-3 tabular-nums text-gray-700">{{ $info['einsaetze'] ?? 0 }}</td>
                                    <td class="py-1 pr-3">
                                        @if ($info === null || $info['taetigkeiten'] === [])
                                            <span class="rounded-full border border-gray-200 px-2 py-0.5 text-xs text-gray-400">keine aus ZAS</span>
                                        @elseif ($taetPasst)
                                            <span class="rounded-full border border-green-200 bg-green-50 px-2 py-0.5 text-xs text-green-700" title="{{ $taetListe }}">passt</span>
                                        @else
                                            <span class="rounded-full border border-gray-200 px-2 py-0.5 text-xs text-gray-600" title="{{ $taetListe }}">andere</span>
                                        @endif
                                    </td>
                                    <td class="py-1 pr-3 tabular-nums text-gray-700" title="{{ $bewertung['title'] }}">{{ $bewertung['text'] }}</td>
                                    <td class="py-1 pr-3 tabular-nums {{ ($info['absagen_60'] ?? 0) > 0 ? 'text-amber-700' : 'text-gray-400' }}">{{ $info['absagen_60'] ?? 0 }}</td>
                                    <td class="py-1">
                                        @php
                                            $zasHinweis = \Platform\Recruiting\Services\Zas\Dispo\Jobs\DispoJobZasUebergabe::hinweis(
                                                $z->zas_assignment_id !== null, $z->zas_exported_at, $z->zas_entered_at,
                                                $s->dispoposten_id, $info['personnel_number'] ?? '', $letzteLieferung,
                                                $this->zasAndereSchicht[$z->id] ?? null
                                            );
                                            $zasHinweisKlasse = match ($zasHinweis['art'] ?? '') {
                                                'angekommen' => 'rounded-full border border-green-200 bg-green-50 px-2 py-0.5 text-xs text-green-700',
                                                'ausstehend' => 'rounded-full border border-amber-200 bg-amber-50 px-2 py-0.5 text-xs text-amber-700',
                                                'anders'     => 'rounded-full border border-amber-200 bg-amber-50 px-2 py-0.5 text-xs text-amber-700',
                                                'uebergeben' => 'rounded-full border border-gray-200 px-2 py-0.5 text-xs text-gray-600',
                                                default      => 'text-xs text-gray-400',
                                            };
                                            // Verschieben (Markus 06.11.): nur solange die Zusage nicht in ZAS ist, nur auf Schichten desselben Tages.
                                            $verschiebeZiele = \Platform\Recruiting\Services\Zas\Dispo\Jobs\DispoJobZusageVerschieben::erlaubt($z)
                                                ? ($this->verschiebeZiele[$s->id] ?? [])
                                                : [];
                                        @endphp
                                        <div class="flex flex-wrap items-center gap-3">
                                            <label class="flex cursor-pointer items-center gap-1.5 text-xs">
                                                <input type="checkbox" wire:click="zasHaken({{ $z->id }})" @checked($z->zas_entered_at !== null) class="rounded border-gray-300">
                                                <span>in ZAS eingetragen</span>
                                            </label>
                                            @if ($zasHinweis !== null)
                                                <span class="{{ $zasHinweisKlasse }}">{{ $zasHinweis['text'] }}</span>
                                            @endif
                                            @if ($verschiebeZiele !== [])
                                                {{-- Nach der Antwort zurueck auf den Platzhalter — sonst bleibt nach einer
                                                     Verweigerung das Ziel stehen und derselbe Klick feuert kein change mehr. --}}
                                                <select x-data x-on:change="$wire.verschieben({{ $z->id }}, parseInt($event.target.value, 10)).then(() => { $el.value = '0' })" wire:key="verschieben-{{ $z->id }}"
                                                        class="rounded border border-gray-300 px-1.5 py-0.5 text-xs text-gray-600" title="Zusage auf eine andere Schicht dieses Tages ziehen">
                                                    <option value="0">Verschieben nach …</option>
                                                    @foreach ($verschiebeZiele as $ziel)
                                                        <option value="{{ $ziel['id'] }}">{{ $ziel['label'] }}</option>
                                                    @endforeach
                                                </select>
                                            @endif
                                            @if ($offen)
                                            @php
                                                // Spec 2026-11-20 Punkt 2: Platz wird frei, die Person bekommt die Schicht nicht noch einmal.
                                                $zInZas = $z->zas_assignment_id !== null || $z->zas_exported_at !== null || $z->zas_entered_at !== null;
                                                // Schalter an und Tag nicht vorbei: geht in aller Regel automatisch (die genaue Regel prüft
                                                // ZasDispoBookingExport::austragenGehtRaus; die Meldung nach dem Klick sagt es genau).
                                                $zasAuto = ($austragenAutomatisch ?? false) && $s->datum !== null
                                                    && $s->datum->format('Y-m-d') >= now('Europe/Berlin')->toDateString();
                                                $austragenText = $maName . ' austragen? Der Platz ist dann wieder frei und die nächste Welle bietet ihn wieder an. '
                                                    . $maName . ' bekommt diese Schicht nicht noch einmal angeboten.'
                                                    . ($zInZas ? ($zasAuto
                                                        ? ' Die Zusage steht schon in ZAS — die Austragung geht mit dem nächsten Abruf automatisch an ZAS, bitte dort nicht von Hand austragen.'
                                                        : ' Die Zusage steht schon in ZAS — bitte dort auch austragen.') : '');
                                            @endphp
                                            <button type="button" wire:click="austragen({{ $z->id }})" wire:confirm="{{ $austragenText }}" wire:loading.attr="disabled"
                                                    class="rounded border border-red-200 px-1.5 py-0.5 text-xs text-red-700 hover:bg-red-50">Zusage austragen</button>
                                            @endif
                                        </div>
                                    </td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                @endif
            </div>
        @endforeach
    </div>
</div>
