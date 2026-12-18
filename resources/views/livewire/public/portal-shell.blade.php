{{--
    Das neue Mitarbeiterportal. Markup folgt dem abgenommenen Entwurf
    (resources/mockups/crew-portal.html) — gleiche Klassen, gleiche Struktur,
    nur ohne den Telefonrahmen drumherum.

    Bewusst KEINE x-ui-Komponenten: das Portal bringt seine eigene CSS mit
    (siehe layouts/portal.blade.php). Blade-Direktiven immer in Blockform,
    nie an Wortzeichen geklebt — sonst kompilieren sie still nicht.
--}}
<div>
@php
    // Die Anmeldeseite hat keine Seitenleiste. Ohne diese Kennzeichnung landet
    // sie am Rechner in der 240px-Spalte des Zweispalters und wird gequetscht.
    // Vorberechnet statt @if im Attribut — Hausregel.
    $schirm = $state === 'verified' ? 'screen' : 'screen anmeldung';
@endphp

{{-- ?tab= (Spec 2026-11-13 §6.5, Push-Tipp): nur ein Name aus PortalShell::REITER, serverseitig geprueft. --}}
{{-- rg-tour-reiter: die kurze Tour (_portal-tour) wechselt den Reiter, den sie gerade erklaert. --}}
<div class="{{ $schirm }}" x-data="{ tab: @js($startReiter) }" @rg-tour-reiter.window="tab = $event.detail">

    @if ($state !== 'verified')

        <div class="appbar">
            <div class="wordmark">Rhein<span>Gedeck</span></div>
        </div>

        <div class="scroll">
            @if ($state === 'gesperrt')
                <div class="greet">
                    <h2>{{ $duzen ? 'Dein Zugang ist gesperrt' : 'Ihr Zugang ist gesperrt' }}</h2>
                    <p>{{ $duzen ? 'Bitte melde dich bei deiner Ansprechperson bei RheinGedeck.' : 'Bitte melden Sie sich bei Ihrer Ansprechperson bei RheinGedeck.' }}</p>
                </div>
            @elseif ($state === 'weg')
                <div class="greet">
                    <h2>{{ $duzen ? 'Bitte lade die Seite neu' : 'Bitte laden Sie die Seite neu' }}</h2>
                    <p>{{ $duzen ? 'An deinem Zugang hat sich gerade etwas geändert.' : 'An Ihrem Zugang hat sich gerade etwas geändert.' }}</p>
                </div>
            @elseif ($state === 'rateLimited')
                <div class="greet">
                    <h2>Zu viele Versuche</h2>
                    <p>{{ $duzen ? 'Bitte versuche es in 15 Minuten noch einmal.' : 'Bitte versuchen Sie es in 15 Minuten noch einmal.' }}</p>
                </div>
            @else
                @php
                    $begruessung = $duzen
                        ? 'Damit niemand anders deine Daten sieht, brauchen wir zwei Angaben von dir.'
                        : 'Damit niemand anders Ihre Daten sieht, brauchen wir zwei Angaben von Ihnen.';
                    $labelGeburt  = $duzen ? 'Dein Geburtsdatum' : 'Ihr Geburtsdatum';
                    // „Stellen", nicht „Ziffern": deutsche Ausweisnummern
                    // enthalten Buchstaben (L01X00T47 → 0T47). Genau deshalb
                    // vergleicht verifyPortalAccess mit strcasecmp.
                    $labelAusweis = $duzen
                        ? 'Die letzten 4 Stellen deiner Ausweisnummer'
                        : 'Die letzten 4 Stellen Ihrer Ausweisnummer';
                @endphp
                <div class="greet">
                    <h2>Anmelden</h2>
                    <p>{{ $begruessung }}</p>
                </div>

                <form class="card login" wire:submit="verify">
                    <label class="feld">
                        <span class="n">{{ $labelGeburt }}</span>
                        <input type="date" wire:model="birthDate" required autocomplete="bday">
                    </label>
                    <label class="feld">
                        <span class="n">{{ $labelAusweis }}</span>
                        {{--
                            Bewusst KEIN Attribut, das am Handy die reine
                            Zahlentastatur erzwingt. Das war schon einmal ein
                            Login-Blocker (behoben am 06.08.2026 in 9baafe9):
                            auf der iOS-Zahlentastatur liessen sich die
                            Buchstaben der Ausweisnummer nicht eingeben. Der
                            Waechter-Test (E3, PortalShellProfilBladeTest)
                            haelt dieses Blade komplett frei von jenem
                            Attributnamen -- deshalb steht er absichtlich
                            nicht einmal hier in Prosa.
                        --}}
                        <input type="text" wire:model="idLast4" required maxlength="4"
                               autocomplete="off" autocapitalize="characters"
                               autocorrect="off" spellcheck="false" placeholder="z.B. 0T47">
                    </label>

                    @if ($fehler !== '')
                        <div class="alert crit">
                            <span class="dot crit" style="margin-top:6px"></span>
                            <div class="txt">{{ $fehler }}</div>
                        </div>
                    @endif

                    <button type="submit" class="btn primary" wire:loading.attr="disabled">Anmelden</button>
                </form>
            @endif
        </div>

    @else

        @php
            // Schlussfix F1 (26.09.2026): "alles vollstaendig" haengt jetzt an
            // DERSELBEN Quelle wie der Ring im Profil. Vorher sagte dieser
            // Bildschirm "Wir haben alles, was wir von dir brauchen", waehrend
            // der Ring daneben "92 % — es fehlt die Staatsangehoerigkeit"
            // meldete: derselbe Satz, dieselbe Seite, entgegengesetzte
            // Aussage. $offen zaehlt die Pflichtangaben seit F1 mit; die
            // zweite Haelfte der Bedingung steht trotzdem ausdruecklich da,
            // damit eine kuenftige Aenderung am Zaehler diesen Satz nicht
            // still wieder von der Pflicht entlasten kann.
            $allesDa = $offen === 0 && $pflichtAufgaben === [];
            // Pilot-Review 28.10.2026: die Lohnangaben (wie in der WhatsApp-
            // Lohn-Liste) stehen unter "Das fehlt noch" — Abzeichen und
            // "N Punkte offen" zaehlen sie mit, sonst sagt die Seite zweierlei.
            // $allesDa bleibt bewusst ohne sie: dafuer gibt es den Kasten
            // "Personalakte noch unvollstaendig".
            $lohnAufgaben = \Platform\Recruiting\Livewire\Public\PortalShell::lohnAufgaben($lohnFehlt ?? [], $pflichtAufgaben, $duzen);
            $offenGesamt = $offen + count($lohnAufgaben);
            // Sebastian 22.10.2026: "alles vollstaendig" nur, wenn auch das
            // Profil ganz ausgefuellt ist. Sonst sind die Nachweise
            // vollstaendig, aber die Personalakte nicht — Wortlaut wie Markus'
            // Vorlage "Personalakte unvollstaendig", Knopf ins Profil
            // (dieselbe Liste wie der Ring).
            // 26.10.2026: nur LOHNRELEVANTE Luecken (LohnrelevanteFelder) —
            // Religion & Co. sind freiwillig, der Ring im Profil zeigt sie weiter.
            $profilFehlt = array_values($lohnFehlt ?? []);
            $profilLuecke = $allesDa && $profilFehlt !== [];
            $profilNamen = implode(', ', array_slice($profilFehlt, 0, 3)) . (count($profilFehlt) > 3 ? ' und weitere' : '');
            $untertitel = $allesDa
                ? ($profilLuecke
                    ? ($duzen ? 'Deine Personalakte ist noch unvollständig.' : 'Ihre Personalakte ist noch unvollständig.')
                    : ($duzen ? 'Bei dir ist alles vollständig. Danke!' : 'Bei Ihnen ist alles vollständig. Danke!'))
                : ($duzen ? 'Es fehlt noch etwas von dir.' : 'Es fehlt noch etwas von Ihnen.');
            $offeneAufgaben = array_values(array_filter($aufgaben, fn ($a) => $a['offen']));
            $erledigt       = array_values(array_filter($aufgaben, fn ($a) => ! $a['offen']));
            // Eine Pflichtangabe ist wichtiger als jeder Nachweis -- sie
            // gewinnt die "ganz oben"-Zeile der Zusammenfassung, solange sie
            // offen ist.
            $ersteAufgabe   = $pflichtAufgaben[0] ?? ($offeneAufgaben[0] ?? null);
        @endphp

        <div class="appbar">
            <div class="wordmark">Rhein<span>Gedeck</span></div>
            <div class="avatar">{{ $initialen }}</div>
        </div>


        {{--
            Desktop: Seitenleiste statt Reiterleiste. Das ist keine Erfindung —
            der Entwurf bringt sie mit (.brail/.rnav/.bmain im Stilblock), ich
            hatte sie zuerst fuer Deko der Praesentationsseite gehalten.
            Dieselben Bereiche, derselbe Alpine-Zustand, nur anderes Gestell.
        --}}
        <aside class="brail" data-tour="nav">
            <div class="logo">Rhein<span>Gedeck</span></div>
            <button type="button" class="rnav" data-tour="nav-start" @click="tab = 'start'" :class="tab === 'start' && 'on'">
                <svg viewBox="0 0 24 24"><path d="M3 10.5 12 3l9 7.5"/><path d="M5 9.5V20h14V9.5"/></svg> Start
                @if ($offenGesamt > 0)
                    <span class="n">{{ $offenGesamt }}</span>
                @endif
            </button>
            <button type="button" class="rnav" data-tour="nav-jobs" @click="tab = 'jobs'" :class="tab === 'jobs' && 'on'">
                <svg viewBox="0 0 24 24"><rect x="3" y="5" width="18" height="16" rx="2"/><path d="M8 3v4M16 3v4M3 11h18"/></svg> Einsätze
            </button>
            <button type="button" class="rnav" data-tour="nav-docs" @click="tab = 'docs'" :class="tab === 'docs' && 'on'">
                <svg viewBox="0 0 24 24"><path d="M14 3H7a2 2 0 0 0-2 2v14a2 2 0 0 0 2 2h10a2 2 0 0 0 2-2V8z"/><path d="M14 3v5h5"/></svg> Dokumente <span class="amp">&amp;</span> Infos
            </button>
            <button type="button" class="rnav" data-tour="nav-me" @click="tab = 'me'" :class="tab === 'me' && 'on'">
                <svg viewBox="0 0 24 24"><circle cx="12" cy="8" r="3.5"/><path d="M5 20c0-3.6 3.1-6 7-6s7 2.4 7 6"/></svg> Profil
            </button>
            <div class="who">
                <div class="avatar">{{ $initialen }}</div>
                <div>
                    <div class="nm">{{ $displayName }}</div>
                    @php
                        $ersteNummer = optional($anstellungen->first())->personnel_number;
                    @endphp
                    @if ($ersteNummer)
                        <div class="sb">Personalnr. {{ $ersteNummer }}</div>
                    @endif
                </div>
            </div>
        </aside>

        <div class="scroll">

            {{-- ---------------- START ---------------- --}}
            <div class="pane" :class="tab === 'start' && 'on'">
                <div class="greet">
                    <h2>{{ $duzen ? 'Hey' : 'Guten Tag,' }} {{ $displayName }} 👋</h2>
                    <p>{{ $untertitel }}</p>
                </div>

                {{-- Dieselbe Dokument-Meldung wie im Dokumente-Reiter: das Blatt oeffnet sich auch von hier (offene Punkte). --}}
                @if ($dokumentMeldung !== '')
                    @php
                        // Zurueckgezogen ist kein Erfolg: gelb statt gruen (Hausregel: Klasse vorberechnen).
                        $dokStartMeldungArt = $dokumentMeldung === \Platform\Recruiting\Livewire\Public\PortalShell::MELDUNG_ZURUECKGEZOGEN ? 'warn' : 'ok';
                    @endphp
                    <div class="alert {{ $dokStartMeldungArt }}">
                        <span class="dot {{ $dokStartMeldungArt }}" style="margin-top:6px"></span>
                        <div class="txt">{{ $dokumentMeldung }}</div>
                    </div>
                @endif
                @if ($nachweisMeldung !== '')
                    <div class="alert ok">
                        <span class="dot ok" style="margin-top:6px"></span>
                        <div class="txt">{{ $nachweisMeldung }}</div>
                    </div>
                @endif

                {{--
                    Der dunkle Block ist im Entwurf „Dein naechster Einsatz".
                    Den gibt es noch nicht (Schritt 4). Statt ihn leer zu lassen
                    oder einen Termin zu erfinden, steht hier der Stand der
                    Unterlagen — die Frage, die der Start-Bildschirm heute
                    beantwortet. Wenn die Einsaetze kommen, nehmen sie diesen
                    Platz und der Stand rutscht darunter.
                --}}
                <div class="next">
                    <div class="kicker">{{ $duzen ? 'Deine Unterlagen' : 'Ihre Unterlagen' }}</div>
                    @if ($profilLuecke)
                        <h3>Personalakte noch unvollständig</h3>
                        <div class="when">
                            {{ $duzen
                                ? 'Deine Nachweise sind vollständig. Bitte ergänze zeitnah noch deine Angaben im Profil (' . $profilNamen . '), damit wir deinen Lohn ordnungsgemäß abrechnen dürfen.'
                                : 'Ihre Nachweise sind vollständig. Bitte ergänzen Sie zeitnah noch Ihre Angaben im Profil (' . $profilNamen . '), damit wir Ihren Lohn ordnungsgemäß abrechnen dürfen.' }}
                        </div>
                        <button type="button" class="btn primary" @click="tab = 'me'">Zum Profil</button>
                    @elseif ($allesDa)
                        <h3>Alles vollständig</h3>
                        <div class="when">
                            {{ $duzen
                                ? 'Wir haben alles, was wir von dir brauchen. Läuft etwas ab, melden wir uns rechtzeitig.'
                                : 'Wir haben alles, was wir von Ihnen brauchen. Läuft etwas ab, melden wir uns rechtzeitig.' }}
                        </div>
                        {{-- Die Nachweisliste lebt unter "Dokumente & Infos" (29.10.2026), hier nur der Sprung. --}}
                        <button type="button" class="btn" @click="tab = 'docs'">{{ $duzen ? 'Zu deinen Unterlagen' : 'Zu Ihren Unterlagen' }}</button>
                    @else
                        <h3>{{ $offenGesamt === 1 ? 'Ein Punkt offen' : $offenGesamt . ' Punkte offen' }}</h3>
                        @if ($ersteAufgabe !== null)
                            <div class="when">{{ $ersteAufgabe['label'] }} — {{ $ersteAufgabe['text'] }}</div>
                        @endif
                    @endif
                </div>

                {{-- Stempel-Kachel (Spec 2026-11-16 §3): gibt ohne Zeilen nichts aus. --}}
                @include('recruiting::livewire.public._stempel-kachel', ['stempelZeilen' => $stempelZeilen, 'stempelMeldung' => $stempelMeldung, 'duzen' => $duzen])

                {{-- Vorschuss (Markus/Clara 20.11.2026) — seit 08.12.2026 auf der Startseite statt unten im
                     Reiter "Einsaetze" (Sebastian: nicht so versteckt). Nichts bei ausgeschaltetem Vorschuss. --}}
                @include('recruiting::livewire.public._vorschuss', ['vorschuss' => $vorschuss, 'vorschussMeldung' => $vorschussMeldung, 'duzen' => $duzen])

                {{--
                    Naechster Einsatz (29.10.2026): kurz — wann, Zeit, wo, Status.
                    Details und Bestaetigen im Reiter "Einsaetze" (dieselbe Abfrage,
                    EmployeeAssignments::sichtbareEinsaetze).
                --}}
                {{--
                    Freie Einsaetze (Spec 2026-11-13 §6.5): nur mit zusagbaren
                    Angeboten. Dieselbe Zahl wie die Zeilen mit Zusage-Knopf im
                    Reiter (JobOffersLaden). Tipp fuehrt dorthin, der Bereich
                    steht dort oben.
                --}}
                @if ($neueAngebote > 0)
                    @php
                        $angeboteText = $neueAngebote === 1
                            ? ($duzen ? '1 neuer Einsatz für dich' : '1 neuer Einsatz für Sie')
                            : ($duzen ? $neueAngebote . ' neue Einsätze für dich' : $neueAngebote . ' neue Einsätze für Sie');
                    @endphp
                    <div class="sec-label">Freie Einsätze</div>
                    <div class="card" style="margin-top:11px">
                        <button type="button" class="task tap" @click="tab = 'jobs'">
                            <span class="dot ok"></span>
                            <div>
                                <div class="t">{{ $angeboteText }}</div>
                                <div class="s">Jetzt ansehen und zusagen</div>
                            </div>
                            <span class="chev">›</span>
                        </button>
                    </div>
                @endif

                <div class="sec-label">{{ $duzen ? 'Dein nächster Einsatz' : 'Ihr nächster Einsatz' }}</div>
                <div class="card" style="margin-top:11px">
                    @if ($naechsterEinsatz !== null)
                        @php
                            // Review 29.10.: kein gruenes „Bestätigt“, solange spaetere Tage offen sind.
                            [$einsatzPunkt, $einsatzStatus] = match ($naechsterEinsatz['status']) {
                                'bestaetigt' => ['ok', 'Bestätigt'],
                                'teilweise'  => ['warn', 'Bestätigt · ' . $naechsterEinsatz['unbestaetigt'] . ' ' . ($naechsterEinsatz['unbestaetigt'] === 1 ? 'Tag' : 'Tage') . ' noch offen'],
                                'geaendert'  => ['crit', 'Zeit geändert — bitte neu bestätigen'],
                                default      => ['warn', $duzen ? 'Wartet auf deine Zusage' : 'Wartet auf Ihre Zusage'],
                            };
                            // „weitere“ = weitere Einsaetze (Veranstaltungen), nicht Tage.
                            $einsatzWeitere = $naechsterEinsatz['weitere'] > 0
                                ? ' · und ' . $naechsterEinsatz['weitere'] . ' ' . ($naechsterEinsatz['weitere'] === 1 ? 'weiterer Einsatz' : 'weitere Einsätze')
                                : '';
                        @endphp
                        <button type="button" class="task tap" @click="tab = 'jobs'">
                            <span class="dot {{ $einsatzPunkt }}"></span>
                            <div>
                                <div class="t">{{ $naechsterEinsatz['tag'] }} · {{ $naechsterEinsatz['zeit'] }}</div>
                                <div class="s">{{ $naechsterEinsatz['name'] }}</div>
                                <div class="s">{{ $einsatzStatus }}{{ $einsatzWeitere }}</div>
                            </div>
                            <span class="chev">›</span>
                        </button>
                    @else
                        <div class="leer">{{ $duzen
                            ? 'Aktuell steht kein Einsatz an. Neue Einsätze erscheinen hier, sobald die Dispo dich einplant.'
                            : 'Aktuell steht kein Einsatz an. Neue Einsätze erscheinen hier, sobald die Dispo Sie einplant.' }}</div>
                    @endif
                </div>

                {{--
                    Infos (Spec 2026-10-16 §5.1): ungesehene Infos stehen VOR
                    "Noch zu erledigen", aelteste zuerst. Das Anzeigen selbst
                    gilt als gesehen -- gestempelt beim Seitenaufbau
                    (PortalShell::infoKastenAufnehmen), kein Klick noetig.
                    "Schliessen" klappt den Kasten nur fuer diese Sitzung zu.
                --}}
                @if ($neueInfos !== [])
                    <div class="info-kasten">
                        <div class="info-kopf">
                            <div class="aufgaben-titel">{{ $duzen ? 'Neu für dich' : 'Neu für Sie' }} <span class="count">{{ count($neueInfos) }}</span></div>
                            <button type="button" class="mini" wire:click="infosSchliessen">Schließen</button>
                        </div>
                        @foreach ($neueInfos as $neueInfo)
                            <article class="info-text" data-info="{{ $neueInfo['recipient_id'] }}">
                                <h2 class="info-titel">{{ $neueInfo['title'] }}</h2>
                                {{-- Ungeescaped nur, weil InfoText::html() die Element-Weissliste erzwingt. --}}
                                {!! $neueInfo['content_html'] !!}
                            </article>
                        @endforeach
                    </div>
                @endif

                {{--
                    Aufgabe 11 (erste Fassung): dieselben offenen Punkte wie
                    unten, damals MIT dem naechsten Einsatz als Bezug -- "Ausweis
                    fehlt -- gebraucht fuer deinen Einsatz am 12.10.2026" (ET-25:
                    volles Jahr). OffenePunkte::fuer() (Aufgabe 8) liefert
                    'einsatz' REGELMAESSIG als null (stornierter/aus der
                    ZAS-Lieferung verschwundener Einsatz); der Kasten trug
                    deshalb schon immer auch ohne Bezug-Satz.

                    Kundenentscheidung Markus 14.10.2026 (Folie 7): der Kasten
                    heisst jetzt "Noch zu erledigen" und nennt KEINEN Einsatz,
                    kein Datum, keine Veranstaltung mehr. Wortlaut: "Es darf
                    nicht an den Einsatz gekoppelt sein ... Dispo ist frei von
                    HR, sonst folgern sie nachher, meine Unterlagen fehlen, ich
                    bekomme kein Geld, dann komme ich nicht zum Einsatz." Die
                    Bezug-Zeile (aufgaben-bezug) ist deshalb ersatzlos raus.
                    OffenePunkte::fuer() liefert 'einsatz' weiter -- HR-Faelle
                    und der Einsatz-Trigger brauchen es --, nur diese Anzeige
                    nutzt es nicht mehr.

                    Wer gar keinen offenen Punkt hat, soll keinen leeren Kasten
                    sehen, deshalb das aeussere Block-If. Blockform +
                    vorberechnete Werte (Hausregel) statt eines Ifs im
                    Attribut oder einer an ein Wortzeichen geklebten Direktive.
                --}}
                @if ($offenePunkte['punkte'] !== [])
                    <div class="aufgaben-kasten">
                        {{--
                            Ueberschrift (Markus 14.10.2026: "Es sollte eine
                            Kachel to do's oder noch zu erledigen sein").
                            Der Satz ist in Du- und Sie-Form gleich, deshalb
                            kein Ternary.
                        --}}
                        <div class="aufgaben-titel">Noch zu erledigen</div>

                        {{--
                            Nachbesserung (Koordinator): das Arbeitsverbot
                            braucht ein eigenes Signal auf KASTEN-Ebene, nicht
                            nur die Farbnuance an der einzelnen Zeile
                            (aufgabe-ko) weiter unten. "Dir fehlt noch was"
                            ist etwas anderes als "du darfst mit diesem Stand
                            nicht arbeiten" -- deshalb zuerst im Kasten.
                            Markus 14.10.2026: der Satz nennt keinen Einsatz
                            mehr (frueher: "... darfst du nicht zum Einsatz.").
                        --}}
                        @if ($offenePunkte['gesperrt'])
                            <div class="aufgaben-sperre">
                                <span class="dot crit"></span>
                                <div class="txt">{{ $duzen
                                    ? 'Mit diesem Stand darfst du aktuell nicht arbeiten.'
                                    : 'Mit diesem Stand dürfen Sie aktuell nicht arbeiten.' }}</div>
                            </div>
                        @endif

                        @foreach ($offenePunkte['punkte'] as $offenerPunkt)
                            @php
                                // Ein K.-o.-Punkt (Arbeitsverbot) darf nicht
                                // aussehen wie ein fehlendes Passfoto -- eigene
                                // Klasse, kein zusaetzliches Zeichen.
                                $offenerPunktKlasse = $offenerPunkt['ko'] ? 'aufgabe aufgabe-ko' : 'aufgabe';
                                // Dokument-Punkte oeffnen das Dokument-Blatt, Vertrags-Punkte die Signierseite,
                                // Nachweise das Upload-Blatt.
                                // Vorberechnet, kein @if im Attribut (Hausregel). Ungeescaped ausgegeben:
                                // nur Katalog-Codes bzw. eine Ganzzahl, kein Nutzertext.
                                if (str_starts_with($offenerPunkt['code'], 'dokument:')) {
                                    $offenerPunktKlick = 'oeffneDokument(' . (int) substr($offenerPunkt['code'], 9) . ')';
                                } elseif (str_starts_with($offenerPunkt['code'], 'vertrag:')) {
                                    $offenerPunktKlick = 'oeffneVertrag(' . (int) substr($offenerPunkt['code'], 8) . ')';
                                } else {
                                    $offenerPunktKlick = "oeffneUpload('" . $offenerPunkt['code'] . "')";
                                }
                            @endphp
                            {{--
                                Der Klick oeffnet das Formular fuer genau diese
                                Nachweisart (oeffneUpload). NICHT der einzige
                                Upload-Weg -- nachgezaehlt am 05.10.2026: es gibt
                                ihn auch unter "Liegt vor" (Z. 306), im
                                Dokumente-Reiter (Z. 418) und an den
                                Profil-Kacheln (Z. 525). Eine fruehere Fassung
                                dieses Kommentars behauptete das Gegenteil.
                                Farbe ($offenerPunkt['punkt']) und Satz
                                ($offenerPunkt['text']) kommen fertig aus
                                PortalShell::dekoriert() -- hier wird nichts
                                uebersetzt.
                            --}}
                            <div class="{{ $offenerPunktKlasse }}" wire:click="{!! $offenerPunktKlick !!}">
                                <span class="dot {{ $offenerPunkt['punkt'] }}"></span>
                                <div>
                                    <div class="t">{{ $offenerPunkt['label'] }}</div>
                                    <div class="s">{{ $offenerPunkt['text'] }}</div>
                                </div>
                                <span class="chev">›</span>
                            </div>
                        @endforeach
                    </div>
                @endif

                <div class="bcols">
                @php
                    $fehltNochZahl = count($pflichtAufgaben) + count($lohnAufgaben);
                @endphp
                @if ($fehltNochZahl > 0)
                    <div>
                        <div class="sec-label">Das fehlt noch <span class="count">{{ $fehltNochZahl }}</span></div>
                        <div class="card" style="margin-top:11px">
                            {{--
                                Ganz oben, noch vor jedem Nachweis: die
                                Pflichtangaben. An der Arbeitgeber-Frage
                                haengt die Steuerklasse, an der
                                Staatsangehoerigkeit der ZAS-Export, an der
                                Ersthelfer-Kopplung der Arbeitsschutz. Ein
                                Klick oeffnet DIREKT das Fenster der Gruppe,
                                in der die Angabe steht (oeffneAngabe, seit
                                13.10.2026) -- der Mensch bleibt auf Start,
                                das Blatt steht ausserhalb der Reiter. Haengt
                                die Angabe an einem Nachweis, geht stattdessen
                                das Nachweis-Blatt auf.
                            --}}
                            @foreach ($pflichtAufgaben as $aufgabe)
                                <button type="button" class="task tap" wire:click="oeffneAngabe('{{ $aufgabe['feld'] }}')">
                                    <span class="dot {{ $aufgabe['punkt'] }}"></span>
                                    <div>
                                        <div class="t">{{ $aufgabe['label'] }}</div>
                                        <div class="s">{{ $aufgabe['text'] }}</div>
                                    </div>
                                    <span class="chev">›</span>
                                </button>
                            @endforeach
                            {{-- Lohnrelevante Angaben: dieselben Punkte wie die WhatsApp-Lohn-Liste (Pilot-Review 28.10.2026). --}}
                            @foreach ($lohnAufgaben as $aufgabe)
                                <button type="button" class="task tap" wire:click="oeffneAngabe('{{ $aufgabe['feld'] }}')">
                                    <span class="dot warn"></span>
                                    <div>
                                        <div class="t">{{ $aufgabe['label'] }}</div>
                                        <div class="s">{{ $aufgabe['text'] }}</div>
                                    </div>
                                    <span class="chev">›</span>
                                </button>
                            @endforeach
                        </div>
                    </div>
                @endif

                {{-- Ende "Das fehlt noch". Die Nachweisliste ("Liegt vor") lebt seit 29.10.2026 nur unter "Dokumente & Infos". --}}
                </div>

                {{--
                    Profil unter 100 % (Sebastian 29.10.2026): derselbe Ring wie im
                    Profil, auch fuer freiwillige Angaben (Kleidergroessen ...), damit
                    man immer sieht, dass noch etwas fehlt. Tipp oeffnet das Profil.
                --}}
                @if ($profilStand['prozent'] < 100)
                    @php
                        $startRingProzent = $profilStand['prozent'];
                        $startRingStil = 'background: conic-gradient(var(--brand) 0 ' . $startRingProzent
                            . '%, var(--surface-3) ' . $startRingProzent . '% 100%)';
                        $startRingNamen = array_values($profilStand['fehlend']);
                        $startRingText = 'Es fehlen noch: ' . implode(', ', array_slice($startRingNamen, 0, 3))
                            . (count($startRingNamen) > 3 ? ' und weitere' : '') . '.';
                    @endphp
                    <button type="button" class="ring-row tap" @click="tab = 'me'">
                        <div class="ring" style="{{ $startRingStil }}"><b>{{ $startRingProzent }}%</b></div>
                        <div class="txt">
                            <div class="t">{{ $duzen ? 'Dein Profil ergänzen' : 'Ihr Profil ergänzen' }}</div>
                            <div class="s">{{ $startRingText }}</div>
                        </div>
                        <span class="chev">›</span>
                    </button>
                @endif

                {{-- Lohn & Abrechnung (29.10.2026): die haeufigste Frage, bevor sie im Chat landet. --}}
                <div class="sec-label" style="margin-top:18px">Lohn &amp; Abrechnung</div>
                <div class="card kachel" style="margin-top:11px">
                    <p>{{ $duzen
                        ? 'Deine Abrechnungen findest du im Agenda-Lohnportal. Ausgezahlt wird in der Regel zum 15. des Folgemonats.'
                        : 'Ihre Abrechnungen finden Sie im Agenda-Lohnportal. Ausgezahlt wird in der Regel zum 15. des Folgemonats.' }}</p>
                    @if ($lohnAnleitungUrl !== null)
                        <a href="{{ $lohnAnleitungUrl }}" target="_blank" rel="noopener" class="btn">{{ $duzen ? 'So kommst du rein' : 'So kommen Sie rein' }}</a>
                    @endif
                    {{--
                        Kein (bekannter) Agenda-Zugang (29.10.2026): WhatsApp an HR mit
                        vorgefuelltem Text. Danach kommt die Themen-Frage; „Lohn &
                        Gehalt“ fuehrt in den Agenda-Weg, „HR allgemein“ direkt zu HR.
                    --}}
                    @if ($agendaZugang !== true && $schreibUnsUrl !== null)
                        @php
                            $agendaText = 'Hallo, ich habe noch keinen Zugang zum Agenda-Lohnportal. Könnt ihr mir bitte die Zugangsdaten schicken?';
                            $agendaUrl = $schreibUnsUrl . '?text=' . rawurlencode($agendaText);
                        @endphp
                        <p class="klein">Noch keinen Zugang?</p>
                        <a href="{{ $agendaUrl }}" target="_blank" rel="noopener" class="btn">Zugang anfordern</a>
                    @endif
                </div>

                @if ($schreibUnsUrl !== null)
                    <div class="card kachel" style="margin-top:11px">
                        <p>{{ $duzen ? 'Fragen? Schreib uns — für die Dispo wählst du dort einfach „Disposition“.' : 'Fragen? Schreiben Sie uns — für die Dispo wählen Sie dort einfach „Disposition“.' }}</p>
                        <a href="{{ $schreibUnsUrl }}" target="_blank" rel="noopener" class="btn primary">{{ $duzen ? 'Schreib uns auf WhatsApp' : 'Schreiben Sie uns auf WhatsApp' }}</a>
                    </div>
                @endif

                {{--
                    Karte „Portal als App nutzen“ (Spec 2026-11-13 §6.6/6.7): Startbildschirm
                    und Benachrichtigungen. Ersetzt den einmaligen Tipp vom 29.10.2026.
                --}}
                @include('recruiting::livewire.public._portal-app-karte')

                {{-- Jobangebote im bisherigen Portal (18.12.2026, Übergang) — bewusst ganz unten. --}}
                @include('recruiting::livewire.public._portal-jobangebote')
            </div>

            {{-- ---------------- EINSAETZE ---------------- --}}
            <div class="pane" :class="tab === 'jobs' && 'on'">
                <div class="greet">
                    <h2>{{ $duzen ? 'Deine Einsätze' : 'Ihre Einsätze' }}</h2>
                    <p>Alles, was ansteht — und was schon gelaufen ist.</p>
                </div>
                {{--
                    Pilot-Review 28.10.2026: dieselbe Einsatz-Seite wie hinter dem
                    WhatsApp-Link (/einsaetze/{token}), eingebettet ohne eigenen
                    Kopf. Bestaetigen, Anhaenge, Vergangenes — alles von dort.
                    lazy: laedt erst nach dem ersten Bild, Start bleibt schnell.
                --}}
                {{--
                    Freie Einsaetze (Spec 2026-11-13 §6.5): dieselbe Angebotsseite
                    wie hinter dem WhatsApp-Link (/jobs/{token}), ohne Anfrage-
                    Filter, eingebettet ohne eigenen Kopf. Oben im Reiter statt
                    eigenem Navigationspunkt (Entscheidung Plan). lazy wie unten.
                --}}
                {{-- Ein-/Auschecken steht hier seit 10.12.2026 direkt IN der Einsatz-Karte (employee-assignments,
                     _einsatz-stempel) — neben Ort, Anfahrt, Kleidung und Dokumenten. Die Kachel der Startseite
                     springt dorthin. Die Aktionen bleiben die des Portals (stempelKommen/stempelGehen). --}}

                <div class="sec-label">Freie Einsätze</div>
                <livewire:recruiting.public.job-offers :token="$token" :eingebettet="true" lazy wire:key="angebote-im-portal" />

                <livewire:recruiting.public.employee-assignments :token="$token" :eingebettet="true" lazy wire:key="einsaetze-im-portal" />

                {{-- Meine Zeiten (Spec 2026-11-16 §3): gibt ohne Zeilen nichts aus. --}}
                @include('recruiting::livewire.public._meine-zeiten', ['meineZeiten' => $meineZeiten, 'duzen' => $duzen])

            </div>

            {{-- ---------------- DOKUMENTE ---------------- --}}
            <div class="pane" :class="tab === 'docs' && 'on'">
                <div class="greet">
                    <h2>Dokumente <span class="amp">&amp;</span> Infos</h2>
                    <p>Was von {{ $duzen ? 'dir' : 'Ihnen' }} gebraucht wird — und was {{ $duzen ? 'dir' : 'Ihnen' }} gehört.</p>
                </div>

                {{--
                    Vertraege und Zertifikate -- der Weg zur Unterschrift. Ohne
                    dieses Blatt war das alte Portal (EmployeePortal) der
                    einzige Ort, an dem ein umgestellter Mensch seinen
                    Arbeitsvertrag ueberhaupt unterschreiben konnte.

                    Markup aus dem Entwurf (crew-portal.html, "pane-docs"):
                    .doc/.docicon/.title/.sub/.row mit .mini/.mini.primary,
                    CSS liegt schon in portal-styles.blade.php.

                    Die Statuszweige sind woertlich aus
                    employee-portal.blade.php:131-162 uebernommen -- der
                    issued-Zweig steht bewusst VOR der Bedingung
                    "completed || signed_at": die Zertifikat-Zeile traegt das
                    Ausstellungsdatum in signed_at und wuerde sonst die
                    Unterschrieben-Bedingung gewinnen und "Unterschrieben am
                    ..." ueber ein Dokument behaupten, das niemand
                    unterschrieben hat (E17, gemessen in
                    PortalCertificateBadgeTest).
                --}}
                @if ($dokumentMeldung !== '')
                    @php
                        // Zurueckgezogen ist kein Erfolg: gelb statt gruen (Hausregel: Klasse vorberechnen).
                        $dokMeldungArt = $dokumentMeldung === \Platform\Recruiting\Livewire\Public\PortalShell::MELDUNG_ZURUECKGEZOGEN ? 'warn' : 'ok';
                    @endphp
                    <div class="alert {{ $dokMeldungArt }}">
                        <span class="dot {{ $dokMeldungArt }}" style="margin-top:6px"></span>
                        <div class="txt">{{ $dokumentMeldung }}</div>
                    </div>
                @endif

                {{--
                    Infos (Spec 2026-10-16 §5.2): eigener Block ueber den
                    Dokumenten, neueste zuerst, Abzeichen "Neu" solange
                    first_viewed_at leer ist. Der Klick klappt den Text inline
                    auf (infoAufklappen) und setzt "gesehen" -- kein Download,
                    keine neue Seite.
                --}}
                @if ($infos !== [])
                    <div>
                        <div class="sec-label">Infos <span class="count">{{ count($infos) }}</span></div>
                        <div class="card" style="margin-top:11px">
                            @foreach ($infos as $info)
                                @php
                                    // Vorberechnet statt Bedingung im Attribut -- Hausregel.
                                    $infoChip = $info['gesehen'] ? 'chip info' : 'chip crit';
                                    $infoChipText = $info['gesehen'] ? 'Gesehen' : 'Neu';
                                    $infoIstOffen = $infoOffen === $info['recipient_id'];
                                    $infoKnopf = $infoIstOffen ? 'Zuklappen' : 'Lesen';
                                    $infoDatum = $info['provided_at'] !== '' ? \Carbon\Carbon::parse($info['provided_at'])->format('d.m.Y') : '';
                                @endphp
                                <div class="doc" data-info="{{ $info['recipient_id'] }}">
                                    <div class="docicon"><span>INFO</span></div>
                                    <div class="body">
                                        <div class="title">{{ $info['title'] }}</div>
                                        <div class="sub">{{ $infoDatum }}</div>
                                        <div class="row">
                                            <span class="{{ $infoChip }}">{{ $infoChipText }}</span>
                                            <button type="button" class="mini" wire:click="infoAufklappen({{ $info['recipient_id'] }})">{{ $infoKnopf }}</button>
                                        </div>
                                        @if ($infoIstOffen)
                                            <div class="info-text">
                                                {{-- Ungeescaped nur, weil InfoText::html() die Element-Weissliste erzwingt. --}}
                                                {!! $info['content_html'] !!}
                                            </div>
                                        @endif
                                    </div>
                                </div>
                            @endforeach
                        </div>
                    </div>
                @endif

                <div>
                    <div class="sec-label">{{ $duzen ? 'Deine Dokumente' : 'Ihre Dokumente' }} <span class="count">{{ count($mitarbeiterDokumente) }}</span></div>
                    <div class="card" style="margin-top:11px">
                        @forelse ($mitarbeiterDokumente as $mdok)
                            @php
                                // Vorberechnet statt @if im Attribut -- Hausregel.
                                if ($mdok['status'] === 'unterschrieben') {
                                    $mdokChip = 'chip ok';
                                } elseif ($mdok['status'] === 'bestaetigt' || $mdok['status'] === 'abgelegt') {
                                    $mdokChip = 'chip info';
                                } elseif ($mdok['offen']) {
                                    $mdokChip = 'chip crit';
                                } else {
                                    $mdokChip = 'chip info';
                                }
                                $mdokDatum = $mdok['signed_at'] ?? $mdok['acknowledged_at'] ?? null;
                                $mdokSub = $mdokDatum
                                    ? $mdok['status_label'] . ' am ' . \Carbon\Carbon::parse($mdokDatum)->format('d.m.Y')
                                    : $mdok['category_label'];
                                $mdokKnopf = $mdok['offen']
                                    ? ($mdok['action'] === 'sign' ? 'Lesen und unterschreiben' : 'Lesen und bestätigen')
                                    : 'Öffnen';
                            @endphp
                            <div class="doc">
                                <div class="docicon"><span>PDF</span></div>
                                <div class="body">
                                    <div class="title">{{ $mdok['title'] }}</div>
                                    <div class="sub">{{ $mdokSub }}</div>
                                    <div class="row">
                                        <span class="{{ $mdokChip }}">{{ $mdok['status_label'] }}</span>
                                        <button type="button" class="mini {{ $mdok['offen'] ? 'primary' : '' }}" wire:click="oeffneDokument({{ $mdok['recipient_id'] }})">{{ $mdokKnopf }}</button>
                                    </div>
                                </div>
                            </div>
                        @empty
                            <div class="leer">Hier liegen noch keine Dokumente.</div>
                        @endforelse
                    </div>
                </div>

                @php
                    // Einklappen (Portal-Feinschliff 29.10.2026): zu, wenn nichts zu tun ist;
                    // offen, sobald ein Vertrag auf Unterschrift wartet. Vorberechnet (Hausregel).
                    $vertraegeOffen = collect($dokumente)->contains(fn ($d) => !empty($d['sign_url']) || ($d['status'] ?? '') === 'in_progress');
                    $vertraegeAttr = $vertraegeOffen ? 'open' : '';
                    $vertraegeKurz = $vertraegeOffen
                        ? ($duzen ? 'wartet auf dich' : 'wartet auf Sie')
                        : (count($dokumente) > 0 ? 'alles erledigt' : '');
                @endphp
                <details class="klapp" wire:ignore.self {!! $vertraegeAttr !!}>
                    <summary class="sec-label">{{ $duzen ? 'Deine Verträge' : 'Ihre Verträge' }} <span class="count">{{ count($dokumente) }}</span>
                        @if ($vertraegeKurz !== '')
                            <span class="klapp-kurz">{{ $vertraegeKurz }}</span>
                        @endif
                    </summary>
                    <div class="card" style="margin-top:11px">
                        @forelse ($dokumente as $dok)
                            @php
                                // Vorberechnet statt @if im Attribut -- Hausregel.
                                if ($dok['status'] === 'issued') {
                                    $dokChip = 'chip info';
                                    $dokText = 'Ausgestellt';
                                    $dokDatum = $dok['signed_at'];
                                } elseif ($dok['status'] === 'completed' || $dok['signed_at']) {
                                    $dokChip = 'chip ok';
                                    $dokText = 'Unterschrieben';
                                    $dokDatum = $dok['signed_at'];
                                } elseif ($dok['status'] === 'sent') {
                                    $dokChip = 'chip crit';
                                    $dokText = $duzen ? 'Wartet auf deine Unterschrift' : 'Wartet auf Ihre Unterschrift';
                                    $dokDatum = null;
                                } elseif ($dok['status'] === 'in_progress') {
                                    $dokChip = 'chip warn';
                                    $dokText = 'Begonnen, aber noch nicht abgeschlossen';
                                    $dokDatum = null;
                                } else {
                                    // Kein roher Status (z. B. „pending“) beim Mitarbeiter (Pilot-Review 28.10.).
                                    $dokChip = 'chip info';
                                    $dokText = 'In Vorbereitung';
                                    $dokDatum = null;
                                }
                                $dokSub = $dokDatum ? $dokText . ' am ' . \Carbon\Carbon::parse($dokDatum)->format('d.m.Y') : $dokText;
                                // Laufzeit vorn (Portal-Feinschliff 29.10.): fuenfmal „Arbeitsvertrag“ allein half niemandem.
                                $dokZeitraum = $dok['zeitraum'] ?? null;
                                $dokSub = $dokZeitraum !== null ? $dokZeitraum . ' · ' . $dokSub : $dokSub;
                                $dokZeigtUnterschreiben = !$dok['signed_at'] && !empty($dok['sign_url']);
                            @endphp
                            <div class="doc">
                                <div class="docicon"><span>PDF</span></div>
                                <div class="body">
                                    <div class="title">{{ $dok['display_name'] }}</div>
                                    <div class="sub">{{ $dokSub }}</div>
                                    <div class="row">
                                        <span class="{{ $dokChip }}">{{ $dokText }}</span>
                                        @if ($dokZeigtUnterschreiben)
                                            <a href="{{ $dok['sign_url'] }}" class="mini primary">Jetzt unterschreiben</a>
                                        @endif
                                        @if (!empty($dok['pdf_url']))
                                            <a href="{{ $dok['pdf_url'] }}" target="_blank" class="mini">PDF laden</a>
                                        @endif
                                    </div>
                                </div>
                            </div>
                        @empty
                            <div class="leer">Hier liegen noch keine Verträge vor.</div>
                        @endforelse
                    </div>
                </details>

                @php
                    // Offen, sobald ein Nachweis fehlt, abgelaufen ist oder bald ablaeuft.
                    $nachweiseOffen = collect($aufgaben)->contains(fn ($a) => $a['offen'] || $a['punkt'] !== 'ok');
                    $nachweiseAttr = $nachweiseOffen ? 'open' : '';
                    $nachweiseKurz = $nachweiseOffen ? '' : (count($aufgaben) > 0 ? 'alles da' : '');
                @endphp
                <details class="klapp" wire:ignore.self {!! $nachweiseAttr !!}>
                    <summary class="sec-label">{{ $duzen ? 'Deine Nachweise' : 'Ihre Nachweise' }} <span class="count">{{ count($aufgaben) }}</span>
                        @if ($nachweiseKurz !== '')
                            <span class="klapp-kurz">{{ $nachweiseKurz }}</span>
                        @endif
                    </summary>
                    <div class="card" style="margin-top:11px">
                        @forelse ($aufgaben as $aufgabe)
                            <div class="task tap" wire:click="oeffneUpload('{{ $aufgabe['code'] }}')">
                                <span class="dot {{ $aufgabe['punkt'] }}"></span>
                                <div>
                                    <div class="t">{{ $aufgabe['label'] }}</div>
                                    <div class="s">{{ $aufgabe['text'] }}</div>
                                </div>
                                <span class="chev">›</span>
                            </div>
                        @empty
                            <div class="leer">Hier ist noch nichts hinterlegt.</div>
                        @endforelse
                    </div>
                </details>
            </div>

            {{-- ---------------- PROFIL ---------------- --}}
            <div class="pane" :class="tab === 'me' && 'on'">
                <div class="greet">
                    <h2>Meine Daten</h2>
                    <p>{{ $duzen ? 'Hier siehst du, was über dich hinterlegt ist.' : 'Hier sehen Sie, was über Sie hinterlegt ist.' }}</p>
                </div>

                {{--
                    Rueckmeldung nach dem Speichern (Schlussfix F5). Sie steht
                    HIER und nicht im Gruppen-Blatt: bei Erfolg schliesst das
                    Blatt, der Mensch steht wieder auf dieser Seite. Vorher
                    landete die Meldung in $profilMeldung und kam in keiner
                    einzigen Blade-Datei vor — das Blatt schloss kommentarlos,
                    und "Gespeichert." war von "Keine Änderungen." nicht zu
                    unterscheiden. Genau das darf nicht sein: "Keine
                    Änderungen." ist keine harmlose Meldung, sie kann einen
                    echten Verlust bedeuten (Aufgabe 4).
                --}}
                @if ($profilMeldung !== '')
                    <div class="alert ok">
                        <span class="dot ok" style="margin-top:6px"></span>
                        <div class="txt">{{ $profilMeldung }}</div>
                    </div>
                @endif
                @if ($nachweisMeldung !== '')
                    <div class="alert ok">
                        <span class="dot ok" style="margin-top:6px"></span>
                        <div class="txt">{{ $nachweisMeldung }}</div>
                    </div>
                @endif

                {{--
                    Vollstaendigkeitsring -- seit dem Deadlock-Fix (Aufgabe 6,
                    C1) blockt kein Waechter mehr gruppenuebergreifend. Ring
                    und Offen-Zaehler sind damit der EINZIGE verbliebene Druck
                    auf die drei echten Pflichtangaben (Staatsangehoerigkeit,
                    Ersthelfer-Kopplung, Hauptarbeitgeber) -- der Satz darunter
                    muss die fehlenden Dinge deshalb wirklich NENNEN, nicht nur
                    zaehlen.
                --}}
                @php
                    $prozent = $profilStand['prozent'];
                    $ringStil = 'background: conic-gradient(var(--brand) 0 ' . $prozent
                        . '%, var(--surface-3) ' . $prozent . '% 100%)';

                    // Schlussfix F1 (26.09.2026): die Pflichtangaben stehen
                    // IMMER im Satz, auch wenn gekuerzt wird. Vorher nannte
                    // der Ring hoechstens drei Dinge in Katalogreihenfolge
                    // und mischte Pflicht mit Kosmetik -- die
                    // Staatsangehoerigkeit ist das LETZTE Feld der Gruppe
                    // Adresse, drei fruehere Luecken (Geburtsname,
                    // Konfession, Fuehrerschein) genuegten, und die einzige
                    // Angabe, die wirklich blockt, stand nicht mehr im Satz.
                    // Jetzt: Pflicht zuerst und vom Kuerzen ausgenommen, der
                    // Rest fuellt auf.
                    $pflichtFelder = array_column($pflicht, 'feld');
                    $pflichtNamen  = array_column($pflicht, 'label');
                    $restNamen = [];
                    foreach ($profilStand['fehlend'] as $feldSchluessel => $feldLabel) {
                        if (!in_array($feldSchluessel, $pflichtFelder, true)) {
                            $restNamen[] = $feldLabel;
                        }
                    }
                    $platzFuerRest = max(0, 3 - count($pflichtNamen));
                    $genannt = array_merge($pflichtNamen, array_slice($restNamen, 0, $platzFuerRest));
                    $weitere = count($restNamen) - $platzFuerRest;

                    $ringTitel = $pflicht !== []
                        ? 'Bitte noch ergänzen'
                        : ($prozent === 100
                            ? 'Alles vollständig'
                            : ($prozent >= 80 ? 'Fast vollständig' : 'Da fehlt noch einiges'));
                    $ringText = $genannt === []
                        ? ($duzen ? 'Wir haben alles, was wir von dir brauchen.' : 'Wir haben alles, was wir von Ihnen brauchen.')
                        : 'Es fehlen noch: ' . implode(', ', $genannt)
                            . ($weitere > 0 ? ' und weitere' : '') . '.';
                @endphp
                <div class="ring-row">
                    <div class="ring" style="{{ $ringStil }}"><b>{{ $prozent }}%</b></div>
                    <div class="txt">
                        <div class="t">{{ $ringTitel }}</div>
                        <div class="s">{{ $ringText }}</div>
                    </div>
                </div>

                {{-- Nachweis-Kacheln -- gruen (.filled), sobald mindestens
                     eine der zugehoerigen Altspalten belegt ist (ProofTypes
                     ist die einzige Zuordnungsstelle, E7). Antippen oeffnet
                     dasselbe Nachweis-Blatt wie Start/Dokumente -- kein
                     zweiter Upload-Weg (R20/E8). --}}
                <div>
                    <div class="sec-label">Ausweis &amp; Nachweise</div>
                    <div class="uploads" style="margin-top:11px">
                        @foreach ($kacheln as $kachel)
                            @php
                                $kachelKlasse = $kachel['da'] ? 'up tap filled' : 'up tap';
                                $kachelStatus = $kachel['da'] ? '✓ hochgeladen' : '+ Foto aufnehmen';
                            @endphp
                            <button type="button" class="{{ $kachelKlasse }}" wire:click="oeffneUpload('{{ $kachel['code'] }}')">
                                <div class="n">{{ $kachel['label'] }}</div>
                                <div class="s">{{ $kachelStatus }}</div>
                            </button>
                        @endforeach
                    </div>
                </div>

                {{-- Gruppenzeilen -- antippbar, mit Zusammenfassung und
                     rotem Punkt, solange ein Pflichtfeld DIESER Gruppe noch
                     offen ist (derselbe Druck wie am Ring, nur je Gruppe). --}}
                <div>
                    <div class="sec-label">{{ $duzen ? 'Deine Angaben' : 'Ihre Angaben' }}</div>
                    <div class="card" style="margin-top:11px">
                        @foreach ($profilGruppen as $name => $gruppe)
                            <button type="button" class="grouprow tap" wire:click="oeffneGruppe('{{ $name }}')">
                                @if ($gruppe['offen'] > 0)
                                    {{-- crit = hier haengt ein Waechter (das
                                         Speichern dieser Gruppe blockt),
                                         warn = fehlt noch, ohne Folge (F1). --}}
                                    <span class="dot {{ $gruppe['punkt'] }}" style="margin-top:0"></span>
                                @endif
                                <div>
                                    <div class="n">{{ \Platform\Recruiting\Livewire\Public\PortalShell::gruppenTitel($name) }}</div>
                                    <div class="v">{{ $gruppe['zeile'] }}</div>
                                </div>
                                <span class="chev">›</span>
                            </button>
                        @endforeach
                    </div>
                </div>

                {{-- Nur-Lese-Felder aus der Bewerbung -- kein Blatt, keine
                     Aenderung, nur Anzeige mit Abzeichen. --}}
                @if ($nurLesen !== [])
                    <div>
                        <div class="sec-label">Einträge bei Bewerbung</div>
                        <div class="card" style="margin-top:11px">
                            @foreach ($nurLesen as $eintrag)
                                <div class="grouprow">
                                    <div>
                                        <div class="n">{{ $eintrag['label'] }}</div>
                                        <div class="v">{{ $eintrag['value'] }}</div>
                                    </div>
                                    <span class="chip info">nicht änderbar</span>
                                </div>
                            @endforeach
                        </div>
                    </div>
                @endif

                <div>
                    @php
                        // Wie viele UNTERSCHIEDLICHE Gesellschaften es sind —
                        // zwei Datensaetze derselben Firma sind eine Dublette,
                        // keine zweite Anstellung.
                        $gesellschaften = $anstellungen
                            ->map(fn ($a) => trim((string) ($a->company ?? '')) ?: 'RheinGedeck')
                            ->unique()->count();
                        $titel = $anstellungen->count() > 1
                            ? ($duzen ? 'Deine Anstellungen' : 'Ihre Anstellungen')
                            : ($duzen ? 'Deine Anstellung' : 'Ihre Anstellung');
                    @endphp
                    <div class="sec-label">
                        {{ $titel }}
                        <span class="count">{{ $anstellungen->count() }}</span>
                    </div>
                    <div class="card" style="margin-top:11px">
                        {{-- Markus 12.10.2026 (E7/E8): Steuerklasse und
                             Hauptarbeitgeber gelten je Anstellung. Damit die
                             zweite Anstellung ueberhaupt beantwortbar ist, fuehrt
                             jede andere Zeile in deren Portal (eigener Token
                             derselben Person, die Konto-Anmeldung gilt fuer
                             alle). Die Zeile, auf der man steht, ist markiert. --}}
                        @foreach ($anstellungen as $anstellung)
                            @php
                                $firma = trim((string) ($anstellung->company ?? '')) ?: 'RheinGedeck';
                                $nummer = trim((string) ($anstellung->personnel_number ?? '')) ?: 'noch keine Nummer';
                                $istHier = (int) $anstellung->id === (int) $employeeId;
                                $wechselUrl = (!$istHier && $anstellungen->count() > 1 && trim((string) ($anstellung->portal_token ?? '')) !== '' && $anstellung->portal_v2_since !== null)
                                    ? route('recruiting.public.portal-shell', ['token' => $anstellung->portal_token])
                                    : null;
                                $hierText = $duzen ? 'hier bist du gerade' : 'hier sind Sie gerade';
                            @endphp
                            @if ($wechselUrl !== null)
                                <a href="{{ $wechselUrl }}" class="grouprow tap" style="text-decoration:none">
                                    <div>
                                        <div class="n">{{ $firma }}</div>
                                        <div class="v">Personalnummer {{ $nummer }}</div>
                                    </div>
                                    <span class="chev">›</span>
                                </a>
                            @else
                                <div class="grouprow">
                                    <div>
                                        <div class="n">{{ $firma }}</div>
                                        <div class="v">Personalnummer {{ $nummer }}</div>
                                        @if ($istHier && $anstellungen->count() > 1)
                                            <div class="v">{{ $hierText }}</div>
                                        @endif
                                    </div>
                                </div>
                            @endif
                        @endforeach
                    </div>
                    @if ($gesellschaften > 1)
                        <p class="fuss">
                            {{ $duzen ? 'Du arbeitest' : 'Sie arbeiten' }} für {{ $gesellschaften }} Gesellschaften.
                            {{ $duzen ? 'Deine' : 'Ihre' }} Nachweise gelten für alle —
                            {{ $duzen ? 'du musst' : 'Sie müssen' }} nichts doppelt hochladen.
                            Steuerklasse und Hauptarbeitgeber {{ $duzen ? 'gibst du' : 'geben Sie' }} dagegen je Anstellung an:
                            nur eine kann {{ $duzen ? 'dein' : 'Ihr' }} Hauptarbeitgeber sein.
                        </p>
                    @endif
                </div>

                {{-- Kurze Tour (11.12.2026): nur fuer Freigeschaltete (recruiting:portal-tour). --}}
                @if ($tourFreigegeben)
                    <button type="button" class="btn" @click="$dispatch('rg-tour-start')">Kurze Tour ansehen</button>
                @endif

                <button type="button" class="btn" wire:click="logout">Abmelden</button>
            </div>

        </div>

            {{-- ---------------- REITER ---------------- --}}
            <nav class="tabbar" role="tablist" aria-label="Portalbereiche" data-tour="nav">
                <button class="tab" role="tab" type="button" data-tour="nav-start" @click="tab = 'start'"
                        :aria-selected="tab === 'start'" :class="tab === 'start' && 'on'">
                    <span class="ico">
                        <svg viewBox="0 0 24 24"><path d="M3 10.5 12 3l9 7.5"/><path d="M5 9.5V20h14V9.5"/></svg>
                        @if ($offenGesamt > 0)
                            <span class="badge">{{ $offenGesamt }}</span>
                        @endif
                    </span>Start
                </button>
                <button class="tab" role="tab" type="button" data-tour="nav-jobs" @click="tab = 'jobs'"
                        :aria-selected="tab === 'jobs'" :class="tab === 'jobs' && 'on'">
                    <span class="ico">
                        <svg viewBox="0 0 24 24"><rect x="3" y="5" width="18" height="16" rx="2"/><path d="M8 3v4M16 3v4M3 11h18"/></svg>
                    </span>Einsätze
                </button>
                {{-- Unten kurz „Dokumente“: „Dokumente & Infos“ brach am Handy in drei Zeilen um (29.10.2026). --}}
                <button class="tab" role="tab" type="button" data-tour="nav-docs" @click="tab = 'docs'" aria-label="Dokumente & Infos"
                        :aria-selected="tab === 'docs'" :class="tab === 'docs' && 'on'">
                    <span class="ico">
                        <svg viewBox="0 0 24 24"><path d="M14 3H7a2 2 0 0 0-2 2v14a2 2 0 0 0 2 2h10a2 2 0 0 0 2-2V8z"/><path d="M14 3v5h5"/></svg>
                    </span>Dokumente
                </button>
                <button class="tab" role="tab" type="button" data-tour="nav-me" @click="tab = 'me'"
                        :aria-selected="tab === 'me'" :class="tab === 'me' && 'on'">
                    <span class="ico">
                        <svg viewBox="0 0 24 24"><circle cx="12" cy="8" r="3.5"/><path d="M5 20c0-3.6 3.1-6 7-6s7 2.4 7 6"/></svg>
                    </span>Profil
                </button>
            </nav>

            @if ($tourFreigegeben)
                @include('recruiting::livewire.public._portal-tour')
            @endif

            {{-- Portal als App am Handy (12/2026, Baustein D): Pflicht-Seite nur bei Schalter an. Der Melder
                 („läuft als App“) steht am Ende der App-Karte und ist damit immer dabei. --}}
            @if ($appPflicht !== 'aus')
                @include('recruiting::livewire.public._portal-app-pflicht')
            @endif

            {{--
                Upload-Formular — Ueberlagerung ueber dem ganzen Bildschirm,
                unabhaengig vom offenen Reiter. $uploadCode ist Server-Zustand
                (gesetzt von oeffneUpload/speichereNachweis), deshalb bleibt
                das Zeigen/Verstecken serverseitig statt in Alpine.
            --}}
            @if ($uploadCode !== null)
                @php
                    $uploadEinleitung = $duzen
                        ? 'Fotografiere den Nachweis oder wähle eine Datei aus.'
                        : 'Fotografieren Sie den Nachweis oder wählen Sie eine Datei aus.';
                @endphp
                <div class="upload-overlay nachweis-overlay" wire:click.self="schliesseUpload">
                    <form class="upload-sheet" wire:submit="speichereNachweis">
                        <div class="upload-head">
                            <h3>{{ $uploadLabel }}</h3>
                            <button type="button" class="upload-close" wire:click="schliesseUpload" aria-label="Schließen">&times;</button>
                        </div>
                        <p class="upload-sub">{{ $uploadEinleitung }}</p>

                        {{-- Was schon da ist (Portal-Feinschliff 29.10.2026); ein neues Hochladen ersetzt es. --}}
                        @if ($uploadHinterlegt !== null)
                            @php
                                $hinterlegtText = ($uploadHinterlegt['altakte'] ?? false)
                                    ? 'Liegt uns aus ' . ($duzen ? 'deiner' : 'Ihrer') . ' Personalakte vor'
                                    : 'Hinterlegt: hochgeladen am ' . $uploadHinterlegt['am'];
                                $hinterlegtText = $hinterlegtText
                                    . ($uploadHinterlegt['bis'] !== null ? ' · gültig bis ' . $uploadHinterlegt['bis'] : '')
                                    . '. ' . ($duzen ? 'Lädst du neu hoch, ersetzt das den alten Nachweis.' : 'Laden Sie neu hoch, ersetzt das den alten Nachweis.');
                            @endphp
                            <div class="alert ok">
                                <span class="dot ok" style="margin-top:6px"></span>
                                <div class="txt">{{ $hinterlegtText }}</div>
                            </div>
                        @endif

                        @if ($uploadHatAblauf)
                            <label class="feld">
                                <span class="n">Gültig bis</span>
                                <input type="date" wire:model="uploadGueltigBis" required>
                            </label>
                        @endif

                        <label class="feld">
                            <span class="n">{{ $uploadHatRueckseite ? 'Vorderseite' : 'Foto oder Scan' }}</span>
                            {{--
                                Bewusst KEIN capture="environment" hier: das
                                Attribut zwingt auf dem Handy die Kamera auf
                                und nimmt die Auswahl "aus der Galerie" oder
                                "aus den Dateien" weg. Wer den Nachweis schon
                                fotografiert hat oder ihn als PDF im
                                Mailanhang bekommen hat, kaeme damit nicht
                                weiter (Kundenfeedback). Ohne das Attribut
                                bietet das Handy von sich aus Kamera UND
                                Galerie UND Dateien an — bitte NICHT wieder
                                einbauen.
                            --}}
                            <input type="file" wire:model="uploadDatei" accept="{{ $uploadAccept }}" required>
                        </label>

                        {{--
                            Zweiseitige Nachweise (Ausweis, Aufenthaltstitel,
                            Arbeitsgenehmigung, Fiktionsbescheinigung) bekommen
                            ein zweites, freiwilliges Feld. Bewusst OHNE
                            required: viele Ausweise haben nur eine bedruckte
                            Seite, und wer keine Rueckseite schickt, soll die
                            bereits hinterlegte nicht verlieren.
                        --}}
                        @if ($uploadHatRueckseite)
                            <label class="feld">
                                <span class="n">Rückseite (falls vorhanden)</span>
                                {{-- Kein capture="environment" — siehe Kommentar am Feld oben. --}}
                                <input type="file" wire:model="uploadDateiRueckseite" accept="{{ $uploadAccept }}">
                            </label>
                        @endif

                        <div wire:loading wire:target="uploadDatei,uploadDateiRueckseite" class="upload-status">Wird hochgeladen …</div>

                        @if ($uploadFehler !== '')
                            <div class="alert crit">
                                <span class="dot crit" style="margin-top:6px"></span>
                                <div class="txt">{{ $uploadFehler }}</div>
                            </div>
                        @endif

                        <button type="submit" class="btn primary" wire:loading.attr="disabled" wire:target="speichereNachweis,uploadDatei,uploadDateiRueckseite">
                            Speichern
                        </button>
                        <button type="button" class="btn" wire:click="schliesseUpload">Abbrechen</button>
                    </form>
                </div>
            @endif

            {{--
                Gruppen-Blatt -- dasselbe Gestell wie das Nachweis-Blatt
                (.upload-overlay/.upload-sheet) direkt darueber, damit es
                keine zweite Sprache gibt. Steht wie jenes AUSSERHALB der
                Reiter-Panes (Geschwister von .scroll, nicht Kind von
                .pane#me): .pane bekommt display:none, sobald ein anderer
                Alpine-Reiter aktiv ist -- ein Kind waere dann mitversteckt,
                obwohl $profilGruppe (Livewire, serverseitig) noch offen ist.
                Livewire zeigt/versteckt dieses Blatt rein serverseitig,
                unabhaengig vom Alpine-Reiterzustand.
            --}}
            @if ($profilGruppe !== null)
                <div class="upload-overlay" wire:click.self="schliesseGruppe">
                    <form class="upload-sheet" wire:submit="speichereGruppe">
                        <div class="upload-head">
                            <h3>{{ \Platform\Recruiting\Livewire\Public\PortalShell::gruppenTitel($profilGruppe) }}</h3>
                            <button type="button" class="upload-close" wire:click="schliesseGruppe" aria-label="Schließen">&times;</button>
                        </div>
                        @if ($profilHinweis !== null)
                            <p class="upload-sub">{{ $profilHinweis }}</p>
                        @endif

                        @foreach ($profilFelder as $schluessel => $feld)
                            @php
                                // Vorberechnen statt @if im Attribut — Hausregel.
                                $randKlasse = $feld['fehlt'] ? 'feld fehlt' : 'feld';
                                $optionen   = $feld['type'] === 'lookup' ? $this->lookupOptionen($feld['lookup'] ?? '') : [];
                                // Kam der Klick aus "Das fehlt noch" (oeffneAngabe),
                                // rollt das Blatt zu genau diesem Feld und setzt den
                                // Fokus hinein. Fertiger Attribut-String, kein
                                // Nutzertext darin.
                                $fokusAttribut = ($profilFokus ?? null) === $schluessel
                                    ? 'x-init="$nextTick(() => { $el.scrollIntoView({ block: \'center\' }); $el.querySelector(\'input, select, textarea\')?.focus() })"'
                                    : '';
                            @endphp
                            <label class="{{ $randKlasse }}" {!! $fokusAttribut !!}>
                                <span class="n">{{ $feld['label'] }}</span>

                                @if (!empty($feld['fest']))
                                    {{-- F4: Ablaufdatum einer Nachweisart. Es
                                         wird hier NUR gezeigt -- geaendert
                                         wird es ueber den Nachweis, weil ein
                                         neues Ablaufdatum ein neues Dokument
                                         heisst und die Nachweistabelle genau
                                         einen Schreiber behaelt. --}}
                                    <span class="fest">{{ $feld['wert'] !== '' ? $feld['wert'] : '—' }}</span>
                                    <span class="fest-hinweis">{{ $duzen
                                        ? 'Dieses Datum kommt vom Nachweis. Lade den Nachweis neu hoch, um es zu ändern.'
                                        : 'Dieses Datum kommt vom Nachweis. Laden Sie den Nachweis neu hoch, um es zu ändern.' }}</span>

                                @elseif (!empty($feld['pauschal']))
                                    <span class="fest">pauschal versteuert</span>

                                @elseif ($feld['type'] === 'lookup')
                                    <select wire:model.defer="profilWerte.{{ $schluessel }}">
                                        <option value="">— bitte wählen —</option>
                                        @foreach ($optionen as $wert => $text)
                                            <option value="{{ $wert }}">{{ $text }}</option>
                                        @endforeach
                                    </select>

                                @elseif ($feld['type'] === 'bool')
                                    {{-- 'live' nur dort, wo ein anderes Feld an der Auswahl
                                         haengt (Hauptarbeitgeber, E16). Alle anderen
                                         Ja/Nein-Felder bleiben bei der gesammelten
                                         Uebertragung — kein zusaetzlicher Serverweg. --}}
                                    @if (!empty($feld['live']))
                                        <select wire:model.live="profilWerte.{{ $schluessel }}">
                                            <option value="">— bitte wählen —</option>
                                            <option value="1">Ja</option>
                                            <option value="0">Nein</option>
                                        </select>
                                    @else
                                        <select wire:model.defer="profilWerte.{{ $schluessel }}">
                                            <option value="">— bitte wählen —</option>
                                            <option value="1">Ja</option>
                                            <option value="0">Nein</option>
                                        </select>
                                    @endif

                                @elseif ($feld['type'] === 'date')
                                    {{-- Kein style="color-scheme: light" am Feld: das macht
                                         die Regel :root { color-scheme: light } im Layout
                                         fuer die ganze Seite (E4). --}}
                                    <input type="date" wire:model.defer="profilWerte.{{ $schluessel }}">

                                @elseif ($feld['type'] === 'inline_select')
                                    {{-- Fuenfter Typ, den der Docblock nicht kennt (§1.4
                                         Punkt 1): Wert und Beschriftung sind derselbe
                                         String — tax_class 1..6, shirt_size S..XL. --}}
                                    <select wire:model.defer="profilWerte.{{ $schluessel }}">
                                        <option value="">— bitte wählen —</option>
                                        @foreach (($feld['options'] ?? []) as $option)
                                            <option value="{{ $option }}">{{ $option }}</option>
                                        @endforeach
                                    </select>

                                @else
                                    {{-- maxlength aus der Feld-Definition, wo eine steht
                                         (E14). Der harte Schutz sitzt im Waechter. KEIN
                                         erzwingendes Zahlentastatur-Attribut (E3). --}}
                                    @if (!empty($feld['maxlength']))
                                        <input type="text" wire:model.defer="profilWerte.{{ $schluessel }}"
                                               maxlength="{{ $feld['maxlength'] }}" autocomplete="off">
                                    @else
                                        <input type="text" wire:model.defer="profilWerte.{{ $schluessel }}"
                                               autocomplete="off">
                                    @endif
                                @endif
                            </label>
                        @endforeach

                        {{-- Nachweis-Kacheln im Blatt (13.10.2026): z. B. die
                             Erstbescheinigung, solange oben "Ja" gewaehlt ist
                             (upload_if im Feldkatalog, live). Dieselbe Kachel
                             wie im Profil, derselbe Klick ins Nachweis-Blatt
                             -- kein zweiter Upload-Weg (R20/E8). Freiwillig:
                             Speichern verlangt keinen Upload. --}}
                        @if (!empty($profilNachweise))
                            @php
                                $blattNachweisHinweis = $duzen
                                    ? 'Den Nachweis kannst du gleich hier hochladen.'
                                    : 'Den Nachweis können Sie gleich hier hochladen.';
                            @endphp
                            {{-- Bewusst NICHT in .feld: dessen .n-Regel
                                 ist spezifischer und wuerde die
                                 Kachelbeschriftung umfaerben. --}}
                            <div style="display:flex; flex-direction:column; gap:8px">
                                <p class="upload-sub" style="margin:0">{{ $blattNachweisHinweis }}</p>
                                <div class="uploads">
                                    @foreach ($profilNachweise as $nachweis)
                                        @php
                                            $nachweisKlasse = $nachweis['da'] ? 'up tap filled' : 'up tap';
                                            $nachweisStatus = $nachweis['da'] ? '✓ hochgeladen' : '+ Foto aufnehmen';
                                        @endphp
                                        <button type="button" class="{{ $nachweisKlasse }}" wire:click="oeffneUpload('{{ $nachweis['code'] }}')">
                                            <div class="n">{{ $nachweis['label'] }}</div>
                                            <div class="s">{{ $nachweisStatus }}</div>
                                        </button>
                                    @endforeach
                                </div>
                            </div>
                        @endif

                        @php
                            // Vorberechnen statt @if im Attribut — Hausregel.
                            $zeigeIbanPasswort = $this->ibanPasswortFeld();
                            $ibanPasswortHinweis = $duzen
                                ? 'Nur nötig, wenn du deine IBAN änderst. Mit dem Passwort bestätigst du, dass du es selbst bist.'
                                : 'Nur nötig, wenn Sie Ihre IBAN ändern. Mit dem Passwort bestätigen Sie, dass Sie es selbst sind.';
                        @endphp
                        @if ($zeigeIbanPasswort)
                            <label class="feld">
                                <span class="n">Portal-Passwort</span>
                                <input type="password" wire:model.defer="profilPasswort" autocomplete="new-password">
                                <span class="fest-hinweis">{{ $ibanPasswortHinweis }}</span>
                            </label>
                        @endif

                        @if ($profilFehler !== '')
                            <div class="alert crit">
                                <span class="dot crit" style="margin-top:6px"></span>
                                <div class="txt">{{ $profilFehler }}</div>
                            </div>
                        @endif

                        <button type="submit" class="btn primary" wire:loading.attr="disabled" wire:target="speichereGruppe">Speichern</button>
                        <button type="button" class="btn" wire:click="schliesseGruppe">Abbrechen</button>
                    </form>
                </div>
            @endif

            {{--
                Dokument-Blatt (Spec Dokumente §5.3): oeffnen setzt "gesehen",
                der PDF-Knopf ist die Download-Route, Bestaetigen/Unterschreiben
                laufen ueber DokumentUnterschrift. Zweige vorberechnet.
            --}}
            @if ($dokumentBlatt !== null)
                @php
                    $blattIstUnterschrift = $dokumentBlatt['action'] === 'sign';
                    $blattEinleitung = $dokumentBlatt['erledigt']
                        ? ($duzen ? 'Dieses Dokument ist erledigt. Du kannst es jederzeit erneut öffnen.' : 'Dieses Dokument ist erledigt. Sie können es jederzeit erneut öffnen.')
                        : ($blattIstUnterschrift
                            ? ($duzen ? 'Bitte lies das Dokument und unterschreibe unten.' : 'Bitte lesen Sie das Dokument und unterschreiben Sie unten.')
                            : ($duzen ? 'Bitte lies das Dokument und bestätige unten.' : 'Bitte lesen Sie das Dokument und bestätigen Sie unten.'));
                    $blattHaken = $duzen ? 'Ich habe das Dokument gelesen und verstanden.' : 'Ich habe das Dokument gelesen und verstanden.';
                    $blattKnopf = $blattIstUnterschrift ? 'Unterschreiben' : 'Bestätigen';
                    $blattAktion = $blattIstUnterschrift ? 'unterschreibeDokument' : 'bestaetigeDokument';
                    $blattSignaturLabel = $duzen ? 'Deine Unterschrift' : 'Ihre Unterschrift';
                @endphp
                <div class="upload-overlay" wire:click.self="schliesseDokument">
                    <form class="upload-sheet" wire:submit="{{ $blattAktion }}">
                        <div class="upload-head">
                            <h3>{{ $dokumentBlatt['title'] }}</h3>
                            <button type="button" class="upload-close" wire:click="schliesseDokument" aria-label="Schließen">&times;</button>
                        </div>
                        <p class="upload-sub">{{ $blattEinleitung }}</p>

                        <a href="{{ $dokumentBlatt['download_url'] }}" target="_blank" rel="noopener" class="btn" data-datei-titel="{{ $dokumentBlatt['title'] }}">PDF öffnen</a>

                        @if (!$dokumentBlatt['erledigt'])
                            <label class="haken-zeile">
                                <input type="checkbox" wire:model="dokumentGelesen"> <span class="n">{{ $blattHaken }}</span>
                            </label>

                            @if ($blattIstUnterschrift)
                                <x-ui-input-signature
                                    name="dokumentUnterschrift"
                                    :label="$blattSignaturLabel"
                                    wire:model="dokumentUnterschrift"
                                    :required="true"
                                    :height="200"
                                />
                            @endif

                            @if ($dokumentFehler !== '')
                                <div class="alert crit">
                                    <span class="dot crit" style="margin-top:6px"></span>
                                    <div class="txt">{{ $dokumentFehler }}</div>
                                </div>
                            @endif

                            <button type="submit" class="btn primary" wire:loading.attr="disabled" wire:target="{{ $blattAktion }}">
                                {{ $blattKnopf }}
                            </button>
                        @endif
                        <button type="button" class="btn" wire:click="schliesseDokument">Schließen</button>
                    </form>
                </div>
            @endif

    @endif
</div>
</div>
