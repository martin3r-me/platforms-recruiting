<?php

namespace Platform\Recruiting\Services\Zeit;

use Carbon\CarbonImmutable;
use Platform\Recruiting\Livewire\Public\EmployeeAssignments;
use Platform\Recruiting\Models\RecDispoAssignment;
use Platform\Recruiting\Models\RecEmployee;
use Platform\Recruiting\Services\Zas\Dispo\DispoIdentityResolver;
use Platform\Recruiting\Zeit\Stempeluhr;
use Platform\Recruiting\Zeit\ZeitAkteur;
use Platform\Recruiting\Zeit\ZeitBezug;
use Platform\Recruiting\Zeit\ZeitEintrag;
use Platform\Recruiting\Zeit\ZeitRechner;
use Platform\Recruiting\Zeit\ZeitRegeln;
use Platform\Recruiting\Zeit\ZeitVerlauf;

/**
 * Stempeln im Mitarbeiter-Portal (Spec 2026-11-16 §3). Die Sitzungspruefung
 * liegt NICHT hier, sondern in PortalShell::berechtigterMitarbeiter() — dieser
 * Dienst bekommt nur einen schon berechtigten Mitarbeiter. Er prueft aber
 * selbst: Schalter, Sperre der Identitaetsgruppe und dass die Einbuchung (bzw.
 * der offene Zeitdatensatz) zu dieser Gruppe gehoert.
 *
 * Zwei Wege zu einer Zeile:
 *  1. regulaer: sichtbare, bestaetigte Einbuchung der Gruppe mit offenem Fenster;
 *  2. offener Stempel: Kommen gestempelt, Gehen fehlt — unabhaengig vom Zustand
 *     der Einbuchung (verschoben, verschwunden, abgesagt, geloescht).
 */
class PortalStempeln
{
    /** Ein offener Stempel bleibt so viele Tage nach dem Einsatztag in der Kachel (danach sieht ihn die Disposition). */
    public const OFFEN_SICHTBAR_TAGE = 7;

    public function __construct(
        private Stempeluhr $uhr,
        private ZeitSchalter $schalter,
        private DispoIdentityResolver $identitaet,
        private ZeitRegeln $regeln,
        private ?ZeitNachmelden $nachmelden = null,
    ) {
    }

    /**
     * Ende nachmelden (ZeitNachmelden). Ohne uebergebenen Dienst (aeltere Aufrufer, Tests) aus dem
     * Container; scheitert das, gibt es die Funktion in diesem Aufruf nicht.
     */
    private function nachmeldenDienst(): ?ZeitNachmelden
    {
        if ($this->nachmelden === null) {
            try {
                $this->nachmelden = app(ZeitNachmelden::class);
            } catch (\Throwable) {
                return null;
            }
        }

        return $this->nachmelden;
    }

    /**
     * @return list<array{assignment_id:int,name:string,tag:string,soll:string,zustand:string,kommen:?string,gehen:?string,pause:?int,arbeitszeit:?string,kann_kommen:bool,kann_gehen:bool,fenster_vorbei:bool,heute:bool,nur_teamleiter:bool,ende_vorbei:bool,event_id:?int,kommen_echt:?string}>
     */
    public function zeilen(RecEmployee $angemeldet, \DateTimeInterface $jetzt): array
    {
        $zeilen = [];
        foreach ($this->kandidaten($angemeldet, $jetzt) as $k) {
            $zeilen[] = $k['zeile'];
        }

        return $zeilen;
    }

    /** Monate, die „Meine Zeiten“ zurueckreicht (am Ortstag gerechnet). */
    public const ZEITEN_MONATE = 3;

    /**
     * „Meine Zeiten“ (Spec 2026-11-16 §3): Zeitdatensaetze der Identitaetsgruppe
     * mit gesetztem Kommen, letzte drei Monate, neueste zuerst. Gelesen ueber den
     * Zeitdatensatz — auch Zeiten zu verschwundenen Einbuchungen bleiben (dann
     * ohne Veranstaltungsname). Leer bei Schalter aus oder gesperrter Gruppe.
     *
     * @return list<array{tag:string,name:?string,kommen:?string,gehen:?string,pause:?int,arbeitszeit:?string,zustand:string,vermerk:?string}>
     */
    public function meineZeiten(RecEmployee $angemeldet, \DateTimeInterface $jetzt): array
    {
        if (!$this->schalter->aktiv()) {
            return [];
        }
        $ids = $this->identitaet->groupFor((int) $angemeldet->id);
        if (RecEmployee::query()->whereIn('id', $ids)->whereNotNull('portal_locked_at')->exists()) {
            return [];
        }

        $grenze = ZeitAnzeige::ortszeit($this->alsCarbon($jetzt))->subMonthsNoOverflow(self::ZEITEN_MONATE)->format('Y-m-d');
        $eintraege = ZeitEintrag::query()
            ->where('person_typ', DispoZeitBezug::PERSON_TYP)
            ->whereIn('person_id', $ids)
            ->where('bezug_typ', DispoZeitBezug::BEZUG_TYP)
            ->whereNotNull('kommen_at')
            ->whereDate('tag', '>=', $grenze)
            ->orderByDesc('tag')->orderByDesc('id')
            ->get();
        if ($eintraege->isEmpty()) {
            return [];
        }

        // Gebuendelt: Veranstaltungsnamen und Verlaufs-Arten je eine Abfrage.
        $namen = [];
        foreach (RecDispoAssignment::query()->with('event')->whereIn('id', $eintraege->pluck('bezug_id')->unique()->all())->get() as $a) {
            $n = trim((string) $a->event?->name);
            $namen[(int) $a->id] = $n !== '' ? $n : null;
        }
        $arten = [];
        foreach (ZeitVerlauf::query()
            ->whereIn('rec_zeit_eintrag_id', $eintraege->pluck('id')->all())
            ->whereIn('art', [Stempeluhr::ART_KORREKTUR, Stempeluhr::ART_STELLVERTRETEND])
            ->distinct()->get(['rec_zeit_eintrag_id', 'art']) as $v) {
            $arten[(int) $v->rec_zeit_eintrag_id][(string) $v->art] = true;
        }

        // Wäsche je Einsatz (Markus/Clara 20.11.2026: der Mitarbeiter sieht, was er bekommen hat und was offen ist;
        // ändern kann er nichts). Nur die Posten der Person, die den Zeiteintrag hat.
        $waesche = [];
        foreach (\Platform\Recruiting\Models\RecZeitWaesche::query()
            ->whereIn('rec_dispo_assignment_id', $eintraege->pluck('bezug_id')->unique()->all())
            ->whereIn('rec_employee_id', $ids)
            ->orderBy('id')->get() as $w) {
            $waesche[(int) $w->rec_dispo_assignment_id . '|' . (int) $w->rec_employee_id][] = $w;
        }

        $liste = [];
        foreach ($eintraege as $e) {
            $anwesend = ZeitRechner::anwesendMinuten($e->kommen_at, $e->gehen_at);
            $pause = $anwesend === null ? null : ZeitRechner::pauseMinuten($e->pause_minuten === null ? null : (int) $e->pause_minuten, $anwesend, $this->regeln);
            $arbeit = $anwesend === null ? null : ZeitRechner::arbeitsMinuten($anwesend, (int) $pause);
            $a = $arten[(int) $e->id] ?? [];
            $liste[] = [
                'tag' => \Carbon\Carbon::parse($e->tag)->format('d.m.Y'),
                'name' => $namen[(int) $e->bezug_id] ?? null,
                'kommen' => ZeitAnzeige::uhrzeit($e->kommen_at),
                'gehen' => $e->gehen_at === null ? null : ZeitAnzeige::uhrzeit($e->gehen_at),
                'pause' => $pause,
                'arbeitszeit' => $arbeit === null ? null : ZeitRechner::alsStunden($arbeit),
                'zustand' => $e->zustand(),
                'vermerk' => isset($a[Stempeluhr::ART_KORREKTUR]) ? 'korrigiert'
                    : (isset($a[Stempeluhr::ART_STELLVERTRETEND]) ? 'von der Disposition erfasst' : null),
            ] + self::waescheFuerPortal($waesche[(int) $e->bezug_id . '|' . (int) $e->person_id] ?? []);
        }

        return $liste;
    }

    /**
     * @param list<\Platform\Recruiting\Models\RecZeitWaesche> $posten
     * @return array{waesche: list<array{text:string, offen:int}>, waesche_abzug: ?string}
     */
    private static function waescheFuerPortal(array $posten): array
    {
        if ($posten === []) {
            return ['waesche' => [], 'waesche_abzug' => null];
        }
        $zeilen = [];
        foreach ($posten as $w) {
            $offen = max(0, (int) $w->anzahl - (int) $w->zurueck);
            $zeilen[] = ['text' => (int) $w->anzahl . ' × ' . $w->bezeichnung, 'offen' => $offen];
        }
        $r = \Platform\Recruiting\Services\Zeit\Waesche\WaescheRechner::rechne(array_map(fn ($w) => $w->posten(), $posten));

        return ['waesche' => $zeilen, 'waesche_abzug' => \Platform\Recruiting\Services\Zeit\Waesche\WaescheRechner::euro($r['abzugCent'])];
    }

    /** ok | schon | zu_frueh | zu_spaet | gesperrt | aus | nicht_erlaubt */
    public function kommen(RecEmployee $angemeldet, int $assignmentId, \DateTimeInterface $jetzt): string
    {
        if (!$this->schalter->aktiv()) {
            return 'aus';
        }
        $k = $this->kandidaten($angemeldet, $jetzt)[$assignmentId] ?? null;
        if ($k === null || !$k['weg1'] || $k['zeile']['nur_teamleiter']) {
            return 'nicht_erlaubt';
        }

        $status = $this->uhr->kommen($k['bezug'], $k['akteur'], Stempeluhr::ART_SELBST, $this->alsCarbon($jetzt));
        if ($status === 'ok') {
            // Ueber dem Bedarf eingecheckt? Der Mitarbeiter merkt davon nichts; der Teamleiter sieht es
            // auf der Veranstaltungsseite und entscheidet dort. Wirft nie (DispoUeberhang::abgleichen).
            try {
                $a = RecDispoAssignment::query()->find($assignmentId);
                if ($a !== null && (int) $a->rec_employee_id === $k['bezug']->personId) {
                    app(DispoUeberhang::class)->abgleichen($a);
                }
            } catch (\Throwable) {
                // Stempel steht; die Vormerkung ist Beiwerk.
            }
        }

        return $status;
    }

    /** ok | kein_kommen | schon | zu_spaet | gesperrt | ungueltig | aus | nicht_erlaubt */
    public function gehen(RecEmployee $angemeldet, int $assignmentId, \DateTimeInterface $jetzt): string
    {
        if (!$this->schalter->aktiv()) {
            return 'aus';
        }
        $k = $this->kandidaten($angemeldet, $jetzt)[$assignmentId] ?? null;
        if ($k === null || $k['zeile']['nur_teamleiter']) {
            return 'nicht_erlaubt';
        }

        $status = $this->uhr->gehen($k['bezug'], $k['akteur'], Stempeluhr::ART_SELBST, $this->alsCarbon($jetzt));
        if ($status === 'ok') {
            // Regulaer ausgecheckt (z. B. weil die Schicht verlegt wurde und das Fenster wieder offen ist):
            // eine fruehere Nachmeldung ist damit erledigt. Wirft nie (ZeitNachmelden::ersetzen).
            try {
                $a = RecDispoAssignment::query()->find($assignmentId);
                if ($a !== null) {
                    $this->nachmeldenDienst()?->ersetzen($a, $k['akteur']);
                }
            } catch (\Throwable) {
                // Stempel steht; die Nachmeldung ist Beiwerk.
            }
        }

        return $status;
    }

    /**
     * Ende nachmelden (Markus 16.12.2026): Auschecken vergessen, das Zeitfenster ist zu. Der Mitarbeiter gibt
     * Tag und Uhrzeit an (Ortszeit); die Zeit selbst bleibt offen, bis der Projektleiter freigibt.
     * Ob es fuer diese Einbuchung geht, wird hier neu geprueft — nie aus dem Browser uebernommen.
     *
     * ok | vor_kommen | zukunft | zu_lang | ungueltig | schon_ausgecheckt | gesperrt | aus | nicht_erlaubt
     */
    public function nachmelden(RecEmployee $angemeldet, int $assignmentId, string $tag, string $uhrzeit, \DateTimeInterface $jetzt): string
    {
        if (!$this->schalter->aktiv()) {
            return 'aus';
        }
        $k = $this->kandidaten($angemeldet, $jetzt)[$assignmentId] ?? null;
        if ($k === null || !$k['zeile']['kann_nachmelden'] || $k['eintrag'] === null || $k['einbuchung'] === null) {
            return 'nicht_erlaubt';
        }
        $dienst = $this->nachmeldenDienst();
        if ($dienst === null) {
            return 'nicht_erlaubt';
        }
        $gemeldet = NachmeldungRegel::ausEingabe($tag, $uhrzeit);
        if ($gemeldet === null) {
            return 'ungueltig';
        }

        return $dienst->melden($k['eintrag'], $k['einbuchung'], $k['akteur'], $gemeldet, $this->alsCarbon($jetzt));
    }

    /** Fruehester Kommen-Zeitpunkt dieser Einbuchung (fuer „ab 13:00 moeglich“); null wenn nicht der Gruppe oder ohne Grenze. */
    public function fruehestes(RecEmployee $angemeldet, int $assignmentId): ?CarbonImmutable
    {
        try {
            $ids = $this->identitaet->groupFor((int) $angemeldet->id);
            $a = RecDispoAssignment::query()->find($assignmentId);
            if ($a === null || !in_array((int) $a->rec_employee_id, $ids, true)) {
                return null;
            }
            $bezug = DispoZeitBezug::fuer($a, $this->teamId());

            return $bezug === null ? null : $this->regeln->fruehestesKommen($bezug);
        } catch (\Throwable) {
            return null;
        }
    }

    /** null bei ok/schon (kein Text noetig). */
    public static function meldung(string $status, ?\DateTimeInterface $fruehestens, bool $duzen): ?string
    {
        return match ($status) {
            'ok', 'schon' => null,
            'zu_frueh' => $fruehestens === null
                ? 'zu früh'
                : 'zu früh – ab ' . ZeitAnzeige::uhrzeit($fruehestens) . ' möglich',
            'zu_spaet' => $duzen
                ? 'Zeitfenster vorbei – bitte bei der Disposition melden'
                : 'Zeitfenster vorbei – melden Sie sich bitte bei der Disposition',
            'gesperrt' => 'gesperrt',
            default => 'Das geht gerade nicht.',
        };
    }

    /** Text nach „Ende melden“ (Spec 2026-12-16 §6.1). Immer ein Text — der Mitarbeiter soll wissen, ob es ankam. */
    public static function meldungNachmelden(string $status, bool $duzen): string
    {
        $dispo = $duzen ? 'bitte melde dich bei der Disposition.' : 'bitte melden Sie sich bei der Disposition.';

        return match ($status) {
            'ok' => $duzen ? 'Danke, dein Ende ist gemeldet.' : 'Danke, Ihr Ende ist gemeldet.',
            'vor_kommen' => 'Das Ende muss nach dem Einchecken liegen.',
            'zukunft' => 'Das Ende darf nicht in der Zukunft liegen.',
            'zu_lang' => 'Das ist zu lange nach dem Einchecken – ' . $dispo,
            // Die Disposition hat die Zeit inzwischen eingetragen: niemand muss anrufen.
            'schon_ausgecheckt', 'gesperrt' => $duzen
                ? 'Deine Zeit ist inzwischen eingetragen. Du musst nichts mehr tun.'
                : 'Ihre Zeit ist inzwischen eingetragen. Sie müssen nichts mehr tun.',
            default => 'Das hat nicht geklappt – ' . $dispo,
        };
    }

    /**
     * Alle Zeilen, die der Mitarbeiter bedienen duerfte, nach Einbuchungs-ID.
     * Leer bei Schalter aus oder gesperrter Identitaetsgruppe.
     *
     * `eintrag` und `einbuchung` sind nur gesetzt, wo ein Ende nachgemeldet werden duerfte (siehe unten).
     *
     * @return array<int, array{zeile:array, bezug:ZeitBezug, akteur:ZeitAkteur, weg1:bool, eintrag:?ZeitEintrag, einbuchung:?RecDispoAssignment}>
     */
    private function kandidaten(RecEmployee $angemeldet, \DateTimeInterface $jetzt): array
    {
        if (!$this->schalter->aktiv()) {
            return [];
        }
        $ids = $this->identitaet->groupFor((int) $angemeldet->id);
        if (RecEmployee::query()->whereIn('id', $ids)->whereNotNull('portal_locked_at')->exists()) {
            return [];
        }

        $jetzt = $this->alsCarbon($jetzt);
        $team = $this->teamId();
        $name = trim($angemeldet->first_name . ' ' . $angemeldet->last_name);
        $aus = [];
        $nachmeldenAktiv = null;

        // Weg 1: regulaer.
        foreach (EmployeeAssignments::sichtbareEinsaetze($ids, $jetzt) as $a) {
            if ($a->confirmed_at === null) {
                continue;
            }
            $bezug = DispoZeitBezug::fuer($a, $team);
            if ($bezug === null) {
                continue;
            }
            $frueh = $this->regeln->fruehestesKommen($bezug);
            $spaet = $this->regeln->spaetestesStempeln($bezug);
            if ($frueh === null || $jetzt->lt($frueh) || ($spaet !== null && $jetzt->gt($spaet))) {
                continue;
            }
            $e = ZeitEintrag::finde($bezug->personTyp, $bezug->personId, $bezug->bezugTyp, $bezug->bezugId);
            $akteurId = $bezug->personId;
            if ($e === null) {
                // Dieselbe Person, andere Anstellung (RG -> MA) an derselben Einbuchung:
                // der Stempel der Schwester-Anstellung gilt weiter und verwaist nicht.
                $schwester = ZeitEintrag::query()
                    ->where('person_typ', DispoZeitBezug::PERSON_TYP)
                    ->whereIn('person_id', $ids)
                    ->where('bezug_typ', DispoZeitBezug::BEZUG_TYP)
                    ->where('bezug_id', (int) $a->id)
                    ->orderBy('id')->first();
                if ($schwester !== null) {
                    $e = $schwester;
                    $bezug = new ZeitBezug($bezug->personTyp, (int) $schwester->person_id, $bezug->bezugTyp, $bezug->bezugId, $bezug->tag, $bezug->sollVon, $bezug->sollBis, $bezug->teamId);
                    // Im Verlauf steht, wer gestempelt hat: der Angemeldete, nicht die alte Anstellung.
                    $akteurId = (int) $angemeldet->id;
                }
            }
            // Noch nicht eingecheckt und die Schicht ist vorbei: selbst einchecken geht nicht mehr,
            // die Zeile haette nichts zu zeigen und nichts zu tun.
            $spaetKommen = $this->regeln->spaetestesKommen($bezug);
            if (($e === null || $e->kommen_at === null) && $spaetKommen !== null && $jetzt->gt($spaetKommen)) {
                continue;
            }
            $aus[(int) $a->id] = [
                'zeile' => $this->zeile((int) $a->id, $a->event?->name, $bezug, $e, $spaet, $jetzt, true, (bool) $a->event?->zeit_nur_teamleiter)
                    + ['event_id' => $a->rec_dispo_event_id !== null ? (int) $a->rec_dispo_event_id : null],
                'bezug' => $bezug,
                'akteur' => new ZeitAkteur('rec_employee', $akteurId, $name),
                'weg1' => true,
                // Weg 1 endet mit dem Zeitfenster: hier gibt es nie etwas nachzumelden.
                'eintrag' => null,
                'einbuchung' => null,
            ];
        }

        // Weg 2: offener Stempel, unabhaengig vom Zustand der Einbuchung.
        $offene = ZeitEintrag::query()
            ->where('person_typ', DispoZeitBezug::PERSON_TYP)
            ->whereIn('person_id', $ids)
            ->where('bezug_typ', DispoZeitBezug::BEZUG_TYP)
            ->whereNotNull('kommen_at')
            ->whereNull('gehen_at')
            ->whereNull('gesperrt_at')
            ->orderBy('tag')->orderBy('id')
            ->get();
        foreach ($offene as $e) {
            $id = (int) $e->bezug_id;
            if (isset($aus[$id])) {
                continue;
            }
            $a = RecDispoAssignment::query()->with('event')->find($id);
            $bezug = null;
            if ($a !== null && (int) $a->rec_employee_id === (int) $e->person_id) {
                $bezug = DispoZeitBezug::fuer($a, $team);
            }
            $bezug ??= DispoZeitBezug::ausEintrag($e);
            $heute = ZeitAnzeige::ortszeit($jetzt)->format('Y-m-d');
            if ($heute > \Carbon\Carbon::parse($bezug->tag)->addDays(self::OFFEN_SICHTBAR_TAGE)->format('Y-m-d')) {
                continue;
            }
            $spaet = $this->regeln->spaetestesStempeln($bezug);
            $zeile = $this->zeile($id, $a?->event?->name, $bezug, $e, $spaet, $jetzt, false, (bool) $a?->event?->zeit_nur_teamleiter)
                + ['event_id' => $a?->rec_dispo_event_id !== null ? (int) $a->rec_dispo_event_id : null];
            // Ende nachmelden: nur, wenn die Einbuchung noch besteht und noch GENAU dieser Anstellung gehoert.
            // Nur dann sieht der Projektleiter den Stempel auf der Veranstaltungsseite (DispoZeiten::fuerEvent)
            // und kann freigeben; sonst bleibt der Satz „bitte melde dich bei der Disposition“.
            $gehoert = $a !== null && (int) $a->rec_employee_id === (int) $e->person_id;
            if ($gehoert && $zeile['fenster_vorbei']) {
                $nachmeldenAktiv ??= (bool) $this->nachmeldenDienst()?->aktiv();
                if ($nachmeldenAktiv) {
                    $zeile['kann_nachmelden'] = true;
                    $offen = $this->nachmeldenDienst()->offeneFuer((int) $e->id);
                    $zeile['nachgemeldet'] = $offen === null ? null : ZeitAnzeige::uhrzeit($offen->gemeldet_gehen_at);
                    $zeile['nachgemeldet_tag'] = $offen === null ? null : ZeitAnzeige::ortszeit($offen->gemeldet_gehen_at)->format('d.m.Y');
                }
            }
            $aus[$id] = [
                'zeile' => $zeile,
                'bezug' => $bezug,
                'akteur' => new ZeitAkteur('rec_employee', (int) $e->person_id, $name),
                'weg1' => false,
                'eintrag' => $zeile['kann_nachmelden'] ? $e : null,
                'einbuchung' => $zeile['kann_nachmelden'] ? $a : null,
            ];
        }

        return $aus;
    }

    /**
     * Die echte Uhrzeit des Eincheckens (Sebastian 10.12.2026: angezeigt wird die echte Zeit, gerundet wird im
     * Hintergrund). Gespeichert ist nur die gerundete Zeit; die echte ist der Zeitpunkt der Verlaufszeile des
     * Stempels (siehe Stempeluhr). Null, wenn das Kommen zuletzt von Hand gesetzt wurde oder die Verlaufszeile
     * nicht zur gespeicherten Zeit passt — dann zeigt das Portal die gespeicherte Zeit.
     *
     * `ab` (Markus 20.12.2026): der Tipp lag VOR der gespeicherten Zeit, weil ein Check-in vor Schichtbeginn ab
     * Schichtbeginn zaehlt — dann sagt das Portal dazu, ab wann die Zeit zaehlt. Sonst null.
     *
     * @return ?array{uhrzeit:string,ab:?string}
     */
    private function echtesKommen(?ZeitEintrag $e): ?array
    {
        if ($e === null || $e->kommen_at === null) {
            return null;
        }
        try {
            $v = ZeitVerlauf::query()
                ->where('rec_zeit_eintrag_id', $e->getKey())
                ->where('feld', 'kommen_at')
                ->orderByDesc('id')
                ->first();
            if ($v === null || $v->created_at === null
                || !in_array($v->art, [Stempeluhr::ART_SELBST, Stempeluhr::ART_STELLVERTRETEND], true)) {
                return null;
            }
            // Gegenprobe: der Tipp muss gerundet genau die gespeicherte Zeit ergeben (sonst z. B. nachgetragen).
            // Die Verlaufszeile entsteht einen Augenblick NACH dem Stempel-Zeitpunkt: liegt dazwischen genau die
            // Rundungsgrenze, passt die Sekunde davor.
            $soll = $e->kommen_at->getTimestamp();
            $tipp = \Carbon\CarbonImmutable::instance($v->created_at);
            $beginn = $e->soll_von_at;
            if ($this->regeln->kommenGespeichert($beginn, $tipp)->getTimestamp() !== $soll
                && $this->regeln->kommenGespeichert($beginn, $tipp->subSecond())->getTimestamp() !== $soll) {
                return null;
            }
            // Vor Schichtbeginn getippt und die Zeit steht auf dem Schichtbeginn: dann der Zusatz (auch wenn der
            // Tipp ohnehin dorthin gerundet haette — 16:55 bei 17:00).
            $gehoben = $beginn !== null && $beginn->getTimestamp() === $soll && $tipp->subSecond()->getTimestamp() < $soll;

            return ['uhrzeit' => ZeitAnzeige::uhrzeit($v->created_at), 'ab' => $gehoben ? ZeitAnzeige::uhrzeit($e->kommen_at) : null];
        } catch (\Throwable) {
            return null;
        }
    }

    /**
     * $nurTeamleiter (Haken an der Veranstaltung): der Mitarbeiter sieht nur die erfassten Zeiten, kein Knopf.
     * ende_vorbei: eingecheckt, die geplante Schicht ist vorbei, Auschecken geht noch — die Kachel erinnert daran.
     */
    private function zeile(int $id, ?string $veranstaltung, ZeitBezug $bezug, ?ZeitEintrag $e, ?CarbonImmutable $spaet, CarbonImmutable $jetzt, bool $imFenster, bool $nurTeamleiter = false): array
    {
        $zustand = $e?->zustand() ?? 'offen';
        $kommen = $e?->kommen_at;
        $gehen = $e?->gehen_at;
        $anwesend = ZeitRechner::anwesendMinuten($kommen, $gehen);
        $pause = $anwesend === null ? null : ZeitRechner::pauseMinuten($e->pause_minuten === null ? null : (int) $e->pause_minuten, $anwesend, $this->regeln);
        $arbeit = $anwesend === null ? null : ZeitRechner::arbeitsMinuten($anwesend, (int) $pause);
        $innerhalb = $spaet === null || $jetzt->lte($spaet);
        $von = ZeitAnzeige::uhrzeit($bezug->sollVon);
        $bis = ZeitAnzeige::uhrzeit($bezug->sollBis);
        $echt = $zustand === 'eingecheckt' ? $this->echtesKommen($e) : null;

        return [
            'assignment_id' => $id,
            'name' => trim((string) $veranstaltung) !== '' ? (string) $veranstaltung : 'Einsatz',
            'tag' => \Carbon\Carbon::parse($bezug->tag)->format('d.m.Y'),
            'soll' => $von === '' ? '' : $von . '–' . $bis,
            'zustand' => $zustand,
            'kommen' => $kommen === null ? null : ZeitAnzeige::uhrzeit($kommen),
            // Nur fuer „Eingecheckt um …“: die Uhrzeit des Tipps. Gerechnet wird weiter mit `kommen` (gerundet).
            'kommen_echt' => $echt['uhrzeit'] ?? null,
            // Vor Schichtbeginn eingecheckt: ab wann die Zeit zaehlt (der Schichtbeginn). Sonst null.
            'kommen_ab' => $echt['ab'] ?? null,
            'gehen' => $gehen === null ? null : ZeitAnzeige::uhrzeit($gehen),
            'pause' => $pause,
            'arbeitszeit' => $arbeit === null ? null : ZeitRechner::alsStunden($arbeit),
            'kann_kommen' => !$nurTeamleiter && $imFenster && $zustand === 'offen',
            'kann_gehen' => !$nurTeamleiter && $zustand === 'eingecheckt' && $innerhalb,
            'fenster_vorbei' => !$nurTeamleiter && $zustand === 'eingecheckt' && !$innerhalb,
            'heute' => $bezug->tag === ZeitAnzeige::ortszeit($jetzt)->format('Y-m-d'),
            'nur_teamleiter' => $nurTeamleiter,
            'ende_vorbei' => !$nurTeamleiter && $zustand === 'eingecheckt' && $innerhalb && $bezug->sollBis !== null && $jetzt->gt($bezug->sollBis),
            // Ende nachmelden (ZeitNachmelden): setzt kandidaten(), wo es erlaubt ist.
            'kann_nachmelden' => false,
            'nachgemeldet' => null,
            'nachgemeldet_tag' => null,
            // Vorbelegung des Formulars: der Tag, an dem die Schicht laut Plan endete (sonst der Einsatztag).
            'nachmelden_tag' => ($bezug->sollBis !== null ? ZeitAnzeige::ortszeit($bezug->sollBis)->format('Y-m-d') : $bezug->tag),
        ];
    }

    private function teamId(): ?int
    {
        $t = $this->schalter->teamId();

        return $t > 0 ? $t : null;
    }

    private function alsCarbon(\DateTimeInterface $t): CarbonImmutable
    {
        return CarbonImmutable::instance($t);
    }
}
