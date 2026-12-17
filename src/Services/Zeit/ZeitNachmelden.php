<?php

namespace Platform\Recruiting\Services\Zeit;

use Carbon\CarbonImmutable;
use Platform\Recruiting\Models\RecApplicantSettings;
use Platform\Recruiting\Models\RecDispoAssignment;
use Platform\Recruiting\Models\RecZeitNachmeldung;
use Platform\Recruiting\Zeit\ZeitAkteur;
use Platform\Recruiting\Zeit\ZeitEintrag;
use Platform\Recruiting\Zeit\ZeitVerlauf;

/**
 * Ende nachmelden (Markus 16.12.2026).
 *
 * Anlass: beim ersten Check-in-Test (RG20660, 15.12.2026) hatte eine Mitarbeiterin das Auschecken
 * vergessen; am naechsten Morgen war das Zeitfenster zu und das Portal bot nur „bitte melde dich bei
 * der Disposition“. Jetzt gibt sie im Portal an, wann sie aufgehoert hat.
 *
 * Die Angabe ist ein VORSCHLAG und steht neben der Zeit (rec_zeit_nachmeldungen). Der Zeiteintrag
 * selbst bleibt ohne „Gehen“ — damit bleibt ohne weiteren Code alles zu: „Erledigt“ verweigert,
 * keine Stunden fuer den Vorschuss, keine Zeile an ZAS. Erst der Projektleiter im HCM macht daraus
 * eine Zeit (Markus: „die Freigabe erfolgt dann durch den Projektleiter … im HCM nicht durch den
 * Teamleiter“).
 *
 * Eigener Schalter (`zeit_nachmelden`), zusaetzlich zum Schalter der Zeiterfassung.
 */
class ZeitNachmelden
{
    public const SETTING_AKTIV = 'zeit_nachmelden';

    /** Feld und Art der Verlaufszeilen in rec_zeit_verlauf. */
    public const FELD = 'nachmeldung';
    public const ART = 'nachmeldung';

    /** Fester Grund, wenn der Projektleiter die Angabe uebernimmt. */
    public const GRUND_UEBERNOMMEN = 'vom Mitarbeiter nachgemeldet';

    public function __construct(private ZeitSchalter $schalter)
    {
    }

    /** Beide Schalter an und die Tabelle da; jeder Fehler heisst „aus“. */
    public function aktiv(): bool
    {
        try {
            if (!$this->schalter->aktiv()) {
                return false;
            }
            $team = $this->schalter->teamId();
            if ($team === 0) {
                return false;
            }

            return (bool) RecApplicantSettings::query()->where('team_id', $team)->first()?->getSetting(self::SETTING_AKTIV)
                && self::tabelleDa();
        } catch (\Throwable) {
            return false;
        }
    }

    public static function tabelleDa(): bool
    {
        try {
            return (new RecZeitNachmeldung())->getConnection()->getSchemaBuilder()->hasTable('rec_zeit_nachmeldungen');
        } catch (\Throwable) {
            return false;
        }
    }

    /**
     * Der Mitarbeiter meldet sein Ende. Ob er das fuer DIESE Einbuchung darf, prueft der Aufrufer
     * (PortalStempeln::nachmelden); hier steht, was fuer die Zeit selbst gilt. Eine zweite Angabe
     * ersetzt die erste und wird in der Sammelmeldung neu genannt.
     *
     * ok | aus | schon_ausgecheckt | gesperrt | vor_kommen | zukunft | zu_lang
     */
    public function melden(ZeitEintrag $e, RecDispoAssignment $a, ZeitAkteur $akteur, CarbonImmutable $gemeldet, CarbonImmutable $jetzt): string
    {
        if (!$this->aktiv()) {
            return 'aus';
        }

        return $e->getConnection()->transaction(function () use ($e, $a, $akteur, $gemeldet, $jetzt) {
            // Am gesperrt gelesenen Stand: hat die Disposition inzwischen selbst ausgecheckt oder erledigt?
            $stand = ZeitEintrag::query()->whereKey($e->getKey())->lockForUpdate()->first();
            if ($stand === null || $stand->kommen_at === null) {
                return 'aus';
            }
            if ($stand->istGesperrt()) {
                return 'gesperrt';
            }
            if ($stand->gehen_at !== null) {
                return 'schon_ausgecheckt';
            }
            $fehler = NachmeldungRegel::fehler(CarbonImmutable::instance($stand->kommen_at), $gemeldet, $jetzt);
            if ($fehler !== null) {
                return $fehler;
            }

            $zone = date_default_timezone_get();
            $bisher = RecZeitNachmeldung::query()->where('zeit_eintrag_id', $stand->getKey())->first();
            $alt = $bisher !== null && $bisher->offen() ? self::text($bisher->gemeldet_gehen_at) : null;

            RecZeitNachmeldung::query()->updateOrCreate(
                ['zeit_eintrag_id' => $stand->getKey()],
                [
                    'team_id'                  => $stand->team_id ?? $this->teamId(),
                    'rec_dispo_assignment_id'  => (int) $a->id,
                    'rec_dispo_event_id'       => $a->rec_dispo_event_id === null ? null : (int) $a->rec_dispo_event_id,
                    'rec_employee_id'          => (int) $stand->person_id,
                    'gemeldet_gehen_at'        => $gemeldet->setTimezone($zone)->format('Y-m-d H:i:s'),
                    'gemeldet_at'              => $jetzt->setTimezone($zone)->format('Y-m-d H:i:s'),
                    'entscheidung'             => null,
                    'entschieden_von'          => null,
                    'entschieden_at'           => null,
                    'gemeldet_tagesmeldung_at' => null,
                    'erneut_gemeldet_at'       => null,
                ],
            );
            $this->verlauf($stand, $alt, self::text($gemeldet), $akteur);

            return 'ok';
        });
    }

    /** Die offene (noch nicht entschiedene) Nachmeldung dieser Zeit. Wirft nie. */
    public function offeneFuer(int $zeitEintragId): ?RecZeitNachmeldung
    {
        try {
            if (!self::tabelleDa()) {
                return null;
            }

            return RecZeitNachmeldung::query()->where('zeit_eintrag_id', $zeitEintragId)->whereNull('entscheidung')->first();
        } catch (\Throwable) {
            return null;
        }
    }

    /**
     * Die offene Nachmeldung zu dieser Einbuchung. Verknuepft wird ueber den ZEITEINTRAG der Person, die AKTUELL
     * an der Zeile haengt (wie DispoZeiten::fuerEvent) — nicht ueber die Anstellung, die an der Nachmeldung steht:
     * schreibt der ZAS-Import die Zeile auf die andere Anstellung derselben Person um, zieht der Zeiteintrag mit
     * und die Nachmeldung mit ihm (Pruef-Lauf 17.12.2026). Mit $nurOhneGehen zaehlt sie nur, solange die Zeit
     * noch kein Gehen hat — eine alte Angabe darf ein echtes Gehen nie ueberschreiben. Ohne Schalter-Pruefung;
     * wirft nie.
     */
    public function offeneZu(RecDispoAssignment $a, bool $nurOhneGehen = true): ?RecZeitNachmeldung
    {
        try {
            if (empty($a->rec_employee_id) || !self::tabelleDa()) {
                return null;
            }
            $e = ZeitEintrag::finde(DispoZeitBezug::PERSON_TYP, (int) $a->rec_employee_id, DispoZeitBezug::BEZUG_TYP, (int) $a->id);
            if ($e === null || ($nurOhneGehen && ($e->gehen_at !== null || $e->kommen_at === null))) {
                return null;
            }

            return RecZeitNachmeldung::query()->where('zeit_eintrag_id', $e->getKey())->whereNull('entscheidung')->first();
        } catch (\Throwable) {
            return null;
        }
    }

    /**
     * Fuer den Kasten im Fenster „Zeit“; null ohne offene Nachmeldung oder bei Schalter aus.
     *
     * @return array{gemeldet:string, gehen:string, uhrzeit:string}|null
     */
    public function fenster(RecDispoAssignment $a): ?array
    {
        if (!$this->aktiv()) {
            return null;
        }
        $n = $this->offeneZu($a);
        if ($n === null) {
            return null;
        }

        return [
            'gemeldet' => ZeitAnzeige::ortszeit($n->gemeldet_at)->format('d.m. \u\m H:i'),
            'gehen' => self::text($n->gemeldet_gehen_at),
            'uhrzeit' => ZeitAnzeige::uhrzeit($n->gemeldet_gehen_at),
        ];
    }

    /**
     * Offene Nachmeldungen der Veranstaltung nach Einbuchungs-ID (Uhrzeit H:i) — fuer das Zeichen in der
     * Stempel-Spalte und die Hinweiszeile. Nur Zeilen, an denen noch dieselbe Person haengt. Leer bei Schalter
     * aus; wirft nie.
     *
     * @return array<int, string>
     */
    public function fuerEvent(int $eventId): array
    {
        try {
            if (!$this->aktiv()) {
                return [];
            }
            $personen = [];
            foreach (RecDispoAssignment::query()
                ->where('rec_dispo_event_id', $eventId)
                ->whereNotNull('rec_employee_id')
                ->get(['id', 'rec_employee_id']) as $a) {
                $personen[(int) $a->id] = (int) $a->rec_employee_id;
            }
            if ($personen === []) {
                return [];
            }
            // Zeiteintraege der Personen, die aktuell an den Zeilen haengen, eingecheckt und noch ohne Gehen.
            $zeilen = [];
            foreach (ZeitEintrag::query()
                ->where('person_typ', DispoZeitBezug::PERSON_TYP)
                ->where('bezug_typ', DispoZeitBezug::BEZUG_TYP)
                ->whereIn('bezug_id', array_keys($personen))
                ->whereNotNull('kommen_at')
                ->whereNull('gehen_at')
                ->get(['id', 'person_id', 'bezug_id']) as $e) {
                if ($personen[(int) $e->bezug_id] === (int) $e->person_id) {
                    $zeilen[(int) $e->id] = (int) $e->bezug_id;
                }
            }
            if ($zeilen === []) {
                return [];
            }
            $aus = [];
            foreach (RecZeitNachmeldung::query()
                ->whereIn('zeit_eintrag_id', array_keys($zeilen))
                ->whereNull('entscheidung')
                ->orderBy('id')->get() as $n) {
                $aus[$zeilen[(int) $n->zeit_eintrag_id]] = ZeitAnzeige::uhrzeit($n->gemeldet_gehen_at);
            }
            ksort($aus);

            return $aus;
        } catch (\Throwable) {
            return [];
        }
    }

    /** Hinweiszeile ueber der Zeiten-Tabelle; null bei keiner. */
    public static function hinweis(int $anzahl): ?string
    {
        if ($anzahl <= 0) {
            return null;
        }

        return ($anzahl === 1 ? '1 nachgemeldete Zeit wartet' : $anzahl . ' nachgemeldete Zeiten warten')
            . ' auf Freigabe – die Veranstaltung ist noch nicht abgeschlossen.';
    }

    /** Der Projektleiter hat die Angabe uebernommen (das Gehen steht schon, mit eigenem Verlauf). */
    public function alsUebernommen(RecZeitNachmeldung $n, ZeitAkteur $akteur): void
    {
        // Nur, wenn die Angabe noch die ist, die eingetragen wurde (der Mitarbeiter koennte genau jetzt aendern).
        if ($this->entscheiden($n, RecZeitNachmeldung::UEBERNOMMEN, $akteur, true) === 0) {
            $this->entscheiden($n, RecZeitNachmeldung::ERSETZT, $akteur);
        }
    }

    /**
     * Der Projektleiter hat selbst ein Gehen eingetragen (oder die Zeit geleert): eine offene Nachmeldung ist
     * damit erledigt. Im Verlauf steht, wessen Eingabe sie abgeloest hat. Gilt auch bei Schalter aus — sonst
     * bliebe eine alte Angabe liegen und tauchte beim Wiedereinschalten auf. Wirft nie.
     */
    public function ersetzen(RecDispoAssignment $a, ZeitAkteur $akteur): void
    {
        try {
            $n = $this->offeneZu($a, false);
            if ($n === null) {
                return;
            }
            $this->entscheiden($n, RecZeitNachmeldung::ERSETZT, $akteur);
            $e = ZeitEintrag::query()->whereKey((int) $n->zeit_eintrag_id)->first();
            if ($e !== null) {
                $this->verlauf($e, self::text($n->gemeldet_gehen_at), null, $akteur, 'durch eigene Eingabe ersetzt');
            }
        } catch (\Throwable) {
            // Die Zeit steht; die Nachmeldung ist Beiwerk.
        }
    }

    private function entscheiden(RecZeitNachmeldung $n, string $entscheidung, ZeitAkteur $akteur, bool $nurUnveraendert = false): int
    {
        // Nur, solange sie noch offen ist: zwei gleichzeitige Klicks entscheiden einmal.
        return RecZeitNachmeldung::query()->whereKey($n->getKey())->whereNull('entscheidung')
            ->when($nurUnveraendert, fn ($q) => $q->where('gemeldet_gehen_at', $n->getRawOriginal('gemeldet_gehen_at')))
            ->update([
            'entscheidung'    => $entscheidung,
            'entschieden_von' => mb_substr($akteur->name, 0, 255),
            'entschieden_at'  => now()->setTimezone(date_default_timezone_get())->format('Y-m-d H:i:s'),
        ]);
    }

    /** Tag und Uhrzeit in Ortszeit, wie sie im Verlauf stehen. */
    public static function text(\DateTimeInterface $t): string
    {
        return ZeitAnzeige::ortszeit($t)->format('d.m.Y H:i');
    }

    private function verlauf(ZeitEintrag $e, ?string $alt, ?string $neu, ZeitAkteur $akteur, ?string $grund = null): void
    {
        ZeitVerlauf::create([
            'rec_zeit_eintrag_id' => $e->getKey(),
            'feld'                => self::FELD,
            'alt'                 => $alt,
            'neu'                 => $neu,
            'art'                 => self::ART,
            'akteur_typ'          => $akteur->typ,
            'akteur_id'           => $akteur->id,
            'akteur_name'         => mb_substr($akteur->name, 0, 255),
            'grund'               => $grund,
        ]);
    }

    private function teamId(): ?int
    {
        $t = $this->schalter->teamId();

        return $t > 0 ? $t : null;
    }
}
