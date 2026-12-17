<?php

namespace Platform\Recruiting\Services\Zeit;

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Log;
use Platform\Recruiting\Jobs\SendPortalPush;
use Platform\Recruiting\Models\RecApplicantSettings;
use Platform\Recruiting\Models\RecDispoAssignment;
use Platform\Recruiting\Services\Push\PortalPushHinweis;
use Platform\Recruiting\Zeit\ZeitEintrag;
use Platform\Recruiting\Zeit\ZeitRegeln;

/**
 * Erinnerung ans Auschecken (Markus 16.12.2026).
 *
 * Anlass: beim ersten Check-in-Test (RG20660, 15.12.2026) hatte eine Mitarbeiterin das Auschecken
 * vergessen und konnte es am naechsten Morgen nicht mehr nachholen. Wer nach Schichtende noch
 * eingecheckt ist, bekommt deshalb eine Benachrichtigung — nur als Push, nie als WhatsApp
 * (Markus: „Keine WhatsApp kostet unser Geld“). Wer keine Benachrichtigungen erlaubt hat, bekommt nichts.
 *
 * Wann welche Stufe faellig ist, entscheidet AuscheckErinnerungRegel. Das Schichtende kommt aus der
 * AKTUELLEN Einbuchung: `soll_bis_at` am Stempel wird nur beim Schreiben aufgefrischt, eine in ZAS
 * verschobene Schicht stuende sonst falsch. Gehoert die Einbuchung nicht mehr dieser Person (geloescht,
 * umgehaengt), gilt der Wert am Stempel.
 *
 * Nicht erinnert wird bei Veranstaltungen, deren Zeiten nur der Teamleiter erfasst. Ein gesperrtes
 * Portal filtert SendPortalPush selbst.
 *
 * Eigener Schalter (`zeit_auscheck_erinnerung`), zusaetzlich zum Schalter der Zeiterfassung.
 */
class AuscheckErinnerung
{
    public const SETTING_AKTIV = 'zeit_auscheck_erinnerung';

    /** So weit zurueck werden offene Stempel angesehen; danach ist jedes Fenster laengst zu. */
    private const TAGE_ZURUECK = 3;

    private const ART = [1 => SendPortalPush::ART_NOCH_EINGECHECKT, 2 => SendPortalPush::ART_AUSCHECK_FRIST];

    public function __construct(private ZeitSchalter $schalter, private ZeitRegeln $regeln)
    {
    }

    /** Beide Schalter an und die Marker-Spalten da; jeder Fehler heisst „aus“. */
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
                && (new ZeitEintrag())->getConnection()->getSchemaBuilder()->hasColumns('rec_zeit_eintraege', ['erinnert_1_at', 'erinnert_2_at']);
        } catch (\Throwable) {
            return false;
        }
    }

    /**
     * Ein Durchgang. Wirft nie.
     *
     * @return array{stufe1:int, stufe2:int}
     */
    public function lauf(\DateTimeInterface $jetzt): array
    {
        $aus = ['stufe1' => 0, 'stufe2' => 0];
        if (!$this->aktiv()) {
            return $aus;
        }
        $jetzt = CarbonImmutable::instance($jetzt);

        try {
            $offene = ZeitEintrag::query()
                ->where('person_typ', DispoZeitBezug::PERSON_TYP)
                ->where('bezug_typ', DispoZeitBezug::BEZUG_TYP)
                ->whereNotNull('kommen_at')
                ->whereNull('gehen_at')
                ->whereNull('gesperrt_at')
                ->whereNull('erinnert_2_at')
                ->where('tag', '>=', ZeitAnzeige::ortszeit($jetzt)->subDays(self::TAGE_ZURUECK)->format('Y-m-d'))
                ->orderBy('id')
                ->get();
        } catch (\Throwable $e) {
            self::warnung('recruiting.auscheck_erinnerung.abfrage', ['fehler' => $e->getMessage()]);

            return $aus;
        }

        foreach ($offene as $e) {
            try {
                $stufe = $this->stufe($e, $jetzt);
                if ($stufe === null || !$this->beanspruchen($e, $stufe, $jetzt)) {
                    continue;
                }
                $aus['stufe' . $stufe]++;
                // Wirft nie; ein gescheiterter Versand wird nicht wiederholt (der Marker steht).
                PortalPushHinweis::fuer((int) $e->person_id, self::ART[$stufe]);
            } catch (\Throwable $x) {
                self::warnung('recruiting.auscheck_erinnerung.zeile', ['zeit_eintrag_id' => $e->id, 'fehler' => $x->getMessage()]);
            }
        }

        return $aus;
    }

    private function stufe(ZeitEintrag $e, CarbonImmutable $jetzt): ?int
    {
        $a = RecDispoAssignment::query()->with('event')->find((int) $e->bezug_id);
        if ($a?->event?->zeit_nur_teamleiter) {
            return null;
        }
        $bezug = null;
        if ($a !== null && (int) $a->rec_employee_id === (int) $e->person_id) {
            $bezug = DispoZeitBezug::fuer($a, $e->team_id === null ? null : (int) $e->team_id);
        }
        $bezug ??= DispoZeitBezug::ausEintrag($e);

        return AuscheckErinnerungRegel::faellig(
            $bezug->sollBis,
            $this->regeln->spaetestesStempeln($bezug),
            $e->getAttribute('erinnert_1_at') !== null,
            $e->getAttribute('erinnert_2_at') !== null,
            $jetzt,
        );
    }

    /** Setzt den Marker nur, wenn er noch leer ist und die Zeit noch offen: zwei Laeufe zugleich senden einmal. */
    private function beanspruchen(ZeitEintrag $e, int $stufe, CarbonImmutable $jetzt): bool
    {
        $spalte = 'erinnert_' . $stufe . '_at';

        return ZeitEintrag::query()
            ->whereKey($e->getKey())
            ->whereNull($spalte)
            ->whereNull('gehen_at')
            ->whereNull('gesperrt_at')
            ->update([$spalte => $jetzt->setTimezone(date_default_timezone_get())->format('Y-m-d H:i:s')]) === 1;
    }

    private static function warnung(string $ereignis, array $daten): void
    {
        try {
            Log::warning($ereignis, $daten);
        } catch (\Throwable) {
        }
    }
}
