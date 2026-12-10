<?php

namespace Platform\Recruiting\Services\Vorschuss;

use Carbon\CarbonImmutable;
use Platform\Recruiting\Models\RecDispoAssignment;
use Platform\Recruiting\Models\RecDispoEvent;
use Platform\Recruiting\Models\RecEmployee;
use Platform\Recruiting\Models\RecEmployeeHrData;
use Platform\Recruiting\Models\RecVorschuss;
use Platform\Recruiting\Models\RecZeitWaesche;
use Platform\Recruiting\Services\Comms\AkteAmpel;
use Platform\Recruiting\Services\Zeit\DispoZeitBezug;
use Platform\Recruiting\Services\Zeit\DispoZeiten;
use Platform\Recruiting\Services\Zeit\RheingedeckZeitRegeln;
use Platform\Recruiting\Services\Zeit\Waesche\WaescheRechner;
use Platform\Recruiting\Services\Zeit\ZeitAnzeige;
use Platform\Recruiting\Zeit\ZeitEintrag;
use Platform\Recruiting\Zeit\ZeitRechner;

/**
 * Wie viel Vorschuss eine Anstellung (rec_employee) im laufenden Monat noch bekommen kann
 * (Markus 11.11.: „80% der Stunden * Stundensatz ansetzten / Lohnabzug im aktuellen Monat vorhanden,
 * dann abziehen / Auszahlung nur wenn die Akte grün ist“; Clara 20.11.: bei Steuerklasse 6 nur 70 %):
 *
 *   Basis     = erledigte Stunden des Monats (Ortszeit, Tag des Einsatzes), höchstens die maximale
 *               Stundenzahl laut ZAS, × Stundenlohn
 *   Stundenlohn = je Einsatz der Lohn laut ZAS-Dispo-Lieferung (seit 02.12.2026); fehlt er, Grundlohn + Zuschlag.
 *                 Über der Stundengrenze zählen die günstigsten Stunden.
 *   Grenze    = Basis × 80 % (Steuerklasse 6: 70 %), abgerundet auf volle Euro
 *   verfügbar = Grenze − Vorschüsse des Monats (nicht abgelehnt) − Wäsche-Abzüge des Monats
 *               − offene Überzahlung aus Vormonaten (von Clara in der Akte gepflegt)
 *
 * Nur erledigte Stunden (Sebastian 18.11.2026). Wieder geöffnete Stunden können später sinken — dann zeigt
 * `ueberzogenCent`, wie weit die Vorschüsse über der Grenze liegen (Anzeige in der Akte).
 */
class VorschussRechner
{
    public function __construct(
        private readonly VorschussEinstellungen $einstellungen,
        private readonly ?AkteAmpel $ampel = null,
        private readonly RheingedeckZeitRegeln $regeln = new RheingedeckZeitRegeln(),
    ) {}

    /** RG / MA aus der Personalnummer; null ohne Firmenkennung. */
    public static function firma(?string $pnr): ?string
    {
        $pnr = strtoupper(trim((string) $pnr));
        foreach (array_keys(VorschussEinstellungen::FIRMEN) as $f) {
            if (str_starts_with($pnr, $f) && strlen($pnr) > strlen($f)) {
                return $f;
            }
        }

        return null;
    }

    /**
     * Stichtag (Markus/Clara 01.12.2026): Bis einschließlich zum 5. des Folgemonats zählt ein Vorschuss noch für
     * den alten Monat (Clara ist vor dem 6. nie mit dem Lohn durch), ab dem 6. für den laufenden.
     */
    public const STICHTAG = 5;

    /** Der Monat (Y-m), für den ein Vorschuss zu diesem Zeitpunkt zählt — Ortszeit, mit Stichtag. */
    public static function monat(\DateTimeInterface $jetzt): string
    {
        $ort = CarbonImmutable::instance(ZeitAnzeige::ortszeit($jetzt));

        return ((int) $ort->format('j') <= self::STICHTAG ? $ort->startOfMonth()->subMonth() : $ort)->format('Y-m');
    }

    /** „November“ für '2026-11'. */
    public static function monatName(string $monat): string
    {
        $namen = [1 => 'Januar', 'Februar', 'März', 'April', 'Mai', 'Juni', 'Juli', 'August', 'September', 'Oktober', 'November', 'Dezember'];

        return $namen[(int) substr($monat, 5, 2)] ?? $monat;
    }

    /**
     * Warum kein Vorschuss geht (null = geht). Reihenfolge: das, was der Mitarbeiter selbst ändern kann, zuletzt.
     *
     * aus | gesperrt | ohne_firma | kein_lohn | akte
     */
    public function hindernis(RecEmployee $e): ?string
    {
        if (!$this->einstellungen->aktiv()) {
            return 'aus';
        }
        $hr = $e->relationLoaded('hrData') ? $e->hrData : RecEmployeeHrData::query()->where('rec_employee_id', $e->id)->first();
        if ($hr !== null && (bool) $hr->kein_vorschuss) {
            return 'gesperrt';
        }
        if (self::firma($e->personnel_number) === null) {
            return 'ohne_firma';
        }
        if ($this->stundenlohnCent($hr) <= 0) {
            return 'kein_lohn';
        }
        if (!($this->ampel ?? app(AkteAmpel::class))->fuer($e)['gruen']) {
            return 'akte';
        }

        return null;
    }

    /**
     * @return array{monat:string, minuten:int, gezaehltMinuten:int, maxStunden:?int, stundenlohnCent:int, prozent:int, grenzeCent:int, vorschuesseCent:int, waescheCent:int, ueberzahlungCent:int, verfuegbarCent:int, ueberzogenCent:int}
     */
    public function rechne(RecEmployee $e, \DateTimeInterface $jetzt): array
    {
        $monat = self::monat($jetzt);
        $hr = $e->relationLoaded('hrData') ? $e->hrData : RecEmployeeHrData::query()->where('rec_employee_id', $e->id)->first();
        $lohn = $this->stundenlohnCent($hr);
        $prozent = $this->einstellungen->prozent(trim((string) $e->tax_class) === '6');

        $start = CarbonImmutable::parse($monat . '-01')->format('Y-m-d');
        $ende = CarbonImmutable::parse($monat . '-01')->endOfMonth()->format('Y-m-d');
        $eintraege = ZeitEintrag::query()
            ->where('person_typ', DispoZeitBezug::PERSON_TYP)
            ->where('person_id', (int) $e->id)
            ->where('bezug_typ', DispoZeitBezug::BEZUG_TYP)
            ->whereNotNull('gesperrt_at')
            ->where('gesperrt_grund', DispoZeiten::GRUND_ERLEDIGT)
            ->whereNotNull('kommen_at')->whereNotNull('gehen_at')
            ->whereDate('tag', '>=', $start)->whereDate('tag', '<=', $ende)
            ->get();

        // Zwei Sorten Stunden tragen keinen Vorschuss (Sebastian 10.12.2026):
        //  - Die Einbuchung gibt es nicht mehr: ZAS bekommt diese Zeit nie (ZasZeitenExport überspringt sie),
        //    es gibt also auch keinen Lohn, aus dem der Vorschuss zurückfließt.
        //  - Die Einbuchung gehört zu einer Test-Veranstaltung (recruiting:dispo-test-va) und die Person ist keine
        //    Testperson — das wäre echtes Geld auf Stunden, die es nicht gibt.
        if ($eintraege->isNotEmpty()) {
            $bezug = $eintraege->pluck('bezug_id')->map(fn ($id) => (int) $id)->unique()->values()->all();
            $da = RecDispoAssignment::query()->whereIn('id', $bezug)->pluck('id')->map(fn ($id) => (int) $id)->all();
            $test = (bool) $e->is_test ? [] : RecDispoAssignment::query()
                ->whereIn('id', $bezug)
                ->whereIn('rec_dispo_event_id', RecDispoEvent::testIds())
                ->pluck('id')->map(fn ($id) => (int) $id)->all();
            $eintraege = $eintraege
                ->filter(fn ($z) => in_array((int) $z->bezug_id, $da, true) && !in_array((int) $z->bezug_id, $test, true))
                ->values();
        }

        // Lohn je Einsatz (Olaf 02.12.2026, 15. Spalte im {Dispo}-Block → source_meta.lohn): jede Stunde zählt mit dem
        // Lohn IHRES Einsatzes, wie ZAS es rechnet (Clara 20.11.: „ZAS berücksichtigt … den Lohn pro Einsatz, z. B. als
        // TL 30 €/h“). Fehlt er am Einsatz, gilt Grundlohn + Zuschlag.
        $einsatzLohn = $this->einsatzLohnCent($eintraege->pluck('bezug_id')->map(fn ($id) => (int) $id)->unique()->values()->all());

        $minuten = 0;
        $stunden = []; // je Eintrag: [Minuten, Cent je Stunde]
        foreach ($eintraege as $z) {
            $anwesend = ZeitRechner::anwesendMinuten($z->kommen_at, $z->gehen_at);
            $pause = ZeitRechner::pauseMinuten($z->pause_minuten === null ? null : (int) $z->pause_minuten, $anwesend, $this->regeln);
            $m = (int) ZeitRechner::arbeitsMinuten($anwesend, $pause);
            $minuten += $m;
            $stunden[] = [$m, $einsatzLohn[(int) $z->bezug_id] ?? $lohn];
        }

        // Stundengrenze je Monat laut ZAS (Werkstudent 80 h …): mehr Stunden werden im Lohnlauf geschoben,
        // dürfen also keinen Vorschuss tragen (Clara 20./30.11.2026). 0/leer = keine Grenze.
        // Über der Grenze zählen die GÜNSTIGSTEN Stunden (Sebastian 02.12.2026): welche Stunden ZAS schiebt, wissen
        // wir nicht — so ist der Vorschuss in keinem Fall zu hoch.
        $max = (int) ($hr?->zas_max_stunden_monat ?? 0);
        $gezaehlt = $max > 0 ? min($minuten, $max * 60) : $minuten;
        usort($stunden, fn ($a, $b) => $a[1] <=> $b[1]);
        $rest = $gezaehlt;
        $basis = 0; // Cent × Minuten
        foreach ($stunden as [$m, $cent]) {
            $nimm = min($m, $rest);
            $basis += $nimm * $cent;
            $rest -= $nimm;
            if ($rest <= 0) {
                break;
            }
        }
        // Anzeige: mittlerer Stundenlohn der gezählten Stunden (bei einheitlichem Lohn genau dieser).
        $mittel = $gezaehlt > 0 ? intdiv($basis, $gezaehlt) : $lohn;

        // Volle Euro: kein Cent-Gefummel bei Teilbeträgen, immer zugunsten der Firma abgerundet.
        $grenze = intdiv(intdiv($basis * $prozent, 60 * 100), 100) * 100;

        $vorschuesse = 0;
        foreach (RecVorschuss::query()->where('rec_employee_id', $e->id)->where('monat', $monat)->whereIn('status', RecVorschuss::ZAEHLT)->get() as $v) {
            $vorschuesse += $v->zaehltCent();
        }

        $posten = RecZeitWaesche::query()
            ->where('rec_employee_id', $e->id)
            ->whereIn('rec_dispo_assignment_id', $eintraege->pluck('bezug_id')->all())
            ->get();
        $waesche = WaescheRechner::rechne($posten->map(fn (RecZeitWaesche $w) => $w->posten())->all())['abzugCent'];
        // Überzahlung aus Vormonaten (Clara 30.11.2026): pflegt sie von Hand, zählt wie ein schon gezahlter Vorschuss.
        $ueberzahlung = max(0, (int) ($hr?->vorschuss_ueberzahlung_cent ?? 0));

        return [
            'monat'           => $monat,
            'minuten'         => $minuten,
            'gezaehltMinuten' => $gezaehlt,
            'maxStunden'      => $max > 0 ? $max : null,
            'stundenlohnCent' => $mittel,
            'grundlohnCent'   => $lohn,
            'prozent'         => $prozent,
            'grenzeCent'      => $grenze,
            'vorschuesseCent' => $vorschuesse,
            'waescheCent'     => $waesche,
            'ueberzahlungCent' => $ueberzahlung,
            'verfuegbarCent'  => max(0, $grenze - $vorschuesse - $waesche - $ueberzahlung),
            // Mehr ausgezahlt als die Grenze erlaubt (z. B. erledigte Stunden später wieder geöffnet und gekürzt).
            'ueberzogenCent'  => max(0, $vorschuesse + $waesche - $grenze),
        ];
    }

    /**
     * Lohn je Einsatz in Cent (rec_dispo_assignments.source_meta.lohn), nur Werte > 0.
     *
     * @param list<int> $ids
     * @return array<int, int> Einbuchung → Cent je Stunde
     */
    private function einsatzLohnCent(array $ids): array
    {
        if ($ids === []) {
            return [];
        }
        $out = [];
        foreach (RecDispoAssignment::query()->whereIn('id', $ids)->get(['id', 'source_meta']) as $a) {
            $wert = ((array) ($a->source_meta ?? []))['lohn'] ?? null;
            if (is_numeric($wert) && (float) $wert > 0) {
                $out[(int) $a->id] = (int) round((float) $wert * 100);
            }
        }

        return $out;
    }

    /** Grundlohn + Zuschlag laut ZAS in Cent; 0 = nicht gepflegt (ZAS liefert bei frischen MA oft 0/0). */
    public function stundenlohnCent(?RecEmployeeHrData $hr): int
    {
        if ($hr === null) {
            return 0;
        }
        $grund = (float) ($hr->zas_grundlohn ?? 0);
        if ($grund <= 0) {
            return 0;
        }

        return (int) round(($grund + max(0, (float) ($hr->zas_zuschlag ?? 0))) * 100);
    }
}
