<?php

namespace Platform\Recruiting\Services\Campaign;

use Illuminate\Support\Facades\DB;
use Platform\Recruiting\Models\RecApplicant;
use Platform\Recruiting\Models\RecInterview;
use Platform\Recruiting\Models\RecInterviewWaitlist;
use Platform\Recruiting\Models\RecPosition;
use Platform\Recruiting\Services\WaitlistEnrollmentPlanner;

/**
 * Was der Kampagnen-Filter ueber eine Bewerbung wissen muss (17.12.2026):
 * Wunschorte und Taetigkeiten aus dem Bewerbungsformular, offener
 * Wartelisten-Eintrag und ob die Terminauswahl gerade einen freien Termin
 * zeigt. Gebuendelte Queries, nicht eine je Person.
 *
 * Nicht final: der Job-Test haengt sich per anonymer Unterklasse dran.
 */
class CampaignMerkmale
{
    public const FELD_WUNSCHORT = 'beschaftigungsort';
    public const FELD_TAETIGKEIT = 'art_der_tatigkeit';

    /**
     * @param list<int> $applicantIds
     * @return array<int, array{wunschorte:list<string>, taetigkeiten:list<string>, auf_warteliste:bool, freier_termin:bool}>
     */
    public function load(int $teamId, array $applicantIds): array
    {
        $applicants = $this->applicants($teamId, $applicantIds);
        if ($applicants->isEmpty()) {
            return [];
        }
        $ids = $applicants->modelKeys();
        $felder = $this->feldwerte($ids);

        // Ort-Warteliste UND Termin-Abo: beides hat die Person selbst gesetzt.
        $warteliste = array_flip(RecInterviewWaitlist::query()
            ->whereIn('rec_applicant_id', $ids)
            ->open()
            ->pluck('rec_applicant_id')
            ->all());

        $stellen = RecPosition::forTeam($teamId)
            ->where('is_active', true)
            ->whereNotNull('beschaftigungsort_lookup_value')
            ->get(['id', 'title', 'beschaftigungsort_lookup_value']);
        $frei = $this->stellenMitFreiemTermin($teamId);

        $out = [];
        foreach ($applicants as $a) {
            $stelle = $a->primaryPosition();
            $angabe = $felder[self::FELD_WUNSCHORT][$a->id] ?? [];

            $out[(int) $a->id] = [
                'wunschorte' => WaitlistEnrollmentPlanner::resolveWunschorte($angabe, $stelle?->beschaftigungsort_lookup_value),
                'taetigkeiten' => $felder[self::FELD_TAETIGKEIT][$a->id] ?? [],
                'auf_warteliste' => isset($warteliste[$a->id]),
                'freier_termin' => array_intersect($this->sichtbareStellen($a, $stelle, $angabe, $stellen), $frei) !== [],
            ];
        }

        return $out;
    }

    /**
     * Schmale Vorauswahl fuer den Wunschort-Filter: erst eingrenzen, dann nur
     * die Treffer vollstaendig laden.
     *
     * @param list<int> $applicantIds
     * @return list<int>
     */
    public function mitWunschort(int $teamId, array $applicantIds, string $ort): array
    {
        $applicants = $this->applicants($teamId, $applicantIds, ['position', 'postings.position']);
        $angaben = $this->feldwerte($applicants->modelKeys())[self::FELD_WUNSCHORT] ?? [];

        return $applicants
            ->filter(fn (RecApplicant $a): bool => in_array($ort, WaitlistEnrollmentPlanner::resolveWunschorte(
                $angaben[$a->id] ?? [],
                $a->primaryPosition()?->beschaftigungsort_lookup_value,
            ), true))
            ->modelKeys();
    }

    private function applicants(int $teamId, array $ids, array $with = ['phase', 'position', 'postings.position', 'interviewBookings'])
    {
        return RecApplicant::forTeam($teamId)
            ->whereIn('id', array_values(array_unique(array_map('intval', $ids))))
            ->with($with)
            ->get();
    }

    /**
     * Dieselbe Regel wie die Terminauswahl des Bewerbers
     * (Public/InterviewBooking::resolvePositionIdsForApplicant): festgelegt →
     * nur die eigene Stelle, sonst die Stellen der Wunschorte plus die eigene.
     * Wer dort etwas aendert, aendert es hier mit.
     *
     * @param list<string> $wunschorte
     * @return list<int>
     */
    private function sichtbareStellen(RecApplicant $a, ?RecPosition $eigene, array $wunschorte, $stellen): array
    {
        $ids = $eigene !== null ? [(int) $eigene->id] : [];
        $festgelegt = ($a->phase?->order ?? 0) >= 3
            || $a->interviewBookings->where('status', '!=', 'cancelled')->isNotEmpty();
        if ($festgelegt) {
            return $ids;
        }

        $alt = fn (?string $titel): bool => str_contains((string) $titel, ' bis ');
        foreach ($stellen as $s) {
            if (in_array($s->beschaftigungsort_lookup_value, $wunschorte, true) && $alt($s->title) === $alt($eigene?->title)) {
                $ids[] = (int) $s->id;
            }
        }

        return $ids;
    }

    /** @return list<int> Stellen mit mindestens einem kommenden, buchbaren Termin mit freiem Platz */
    private function stellenMitFreiemTermin(int $teamId): array
    {
        return RecInterview::forTeam($teamId)
            ->active()
            ->whereNotNull('rec_position_id')
            ->where('starts_at', '>', now())
            ->whereIn('status', ['planned', 'confirmed'])
            ->withCount(['bookings as seat_taking_count' => fn ($q) => $q->seatTaking()])
            ->get()
            ->filter(fn ($i) => !$i->max_participants || (int) $i->seat_taking_count < (int) $i->max_participants)
            ->pluck('rec_position_id')
            ->map(fn ($id) => (int) $id)
            ->unique()
            ->values()
            ->all();
    }

    /**
     * Beide Formularfelder fuer alle Bewerber in EINEM Query (Muster
     * IchBinLabels): das Feld hat je Stelle eine eigene Definition, bei
     * mehreren gilt der zuletzt gespeicherte Wert.
     *
     * @param list<int> $ids
     * @return array<string, array<int, list<string>>> Feldname => applicant_id => Werte
     */
    private function feldwerte(array $ids): array
    {
        if ($ids === []) {
            return [];
        }

        $rows = DB::table('core_extra_field_values as v')
            ->join('core_extra_field_definitions as d', 'd.id', '=', 'v.definition_id')
            ->where('v.fieldable_type', 'rec_applicant')
            ->whereIn('v.fieldable_id', $ids)
            ->whereIn('d.name', [self::FELD_WUNSCHORT, self::FELD_TAETIGKEIT])
            ->whereNotNull('v.value')
            ->whereNotIn('v.value', ['', '[]'])
            ->orderByDesc('v.updated_at')
            ->orderByDesc('v.id')
            ->get(['d.name', 'v.fieldable_id', 'v.value']);

        $out = [];
        foreach ($rows as $row) {
            $out[$row->name][(int) $row->fieldable_id] ??= self::werte((string) $row->value);
        }

        return $out;
    }

    /** @return list<string> */
    private static function werte(string $roh): array
    {
        $liste = json_decode($roh, true);

        return array_values(array_filter(
            array_map('strval', is_array($liste) ? $liste : [$roh]),
            fn (string $v): bool => $v !== '',
        ));
    }
}
