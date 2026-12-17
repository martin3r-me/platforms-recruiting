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
