<?php

namespace Platform\Recruiting\Services\Zas\Dispo;

use Illuminate\Support\Facades\Log;
use Carbon\CarbonInterface;
use Platform\Recruiting\Models\RecDispoJobOfferShift;
use Platform\Recruiting\Services\Zas\Dispo\Jobs\DispoJobZusageAustragen;
use Platform\Recruiting\Services\Zas\Dispo\Jobs\ZasAustragenSchalter;
use Platform\Recruiting\Services\Zas\ZasCsvBuilder;
use Platform\Recruiting\Support\ZasPersonnelNumber;

/**
 * Rueckkanal Zusagen -> ZAS als Buchungen (Spec 2026-10-30): jede zugesagte
 * Job-Schicht einmal im Importformat von Olaf Michel
 * (`PNr;Projekt;Dispo;VDatum`). ZAS legt die Zeile in der Dispo-Liste an und
 * bestaetigt sie, wenn sie zu den Zeiteintraegen passt; das Ankommen erkennt
 * danach DispoJobZasAbgleich ueber die naechste Lieferung.
 *
 * Anders als die Bestaetigungen MIT Marker: eine Buchung (Person, Posten, Tag),
 * die einmal geliefert wurde, geht nie wieder raus (sonst Dublette in ZAS).
 * Reihenfolge: erst beanspruchen (bedingter UPDATE je Zeile), dann ausliefern —
 * zwei gleichzeitige Abrufe teilen sich die Zeilen, keiner liefert doppelt.
 *
 * Austragen (Olaf 01.12.2026, Sebastian 01.12.): ist der Schalter an
 * (ZasAustragenSchalter), kommt hinten die Spalte `Austragen` dazu. Leer =
 * Buchung wie bisher, 1 = die Zusage wurde ausgetragen, ZAS entfernt die
 * Buchung. Eine 1 geht genau einmal raus (Marker `zas_austragen_exported_at`)
 * und nur, wenn ZAS die Buchung hat (uebergeben, Haken von Hand oder
 * angekommen), die Austragung nach dem Einschalten passierte und der Tag
 * nicht vor dem Tag der Austragung liegt. Steht fuer dieselbe Buchung (Person,
 * Posten, Tag) wieder eine Zusage, geht keine 1 raus — ZAS behaelt die
 * Buchung, und die neue Zusage gilt als schon eingetragen (keine Dublette).
 * Die Spalte Austragen steht immer in der Datei (Olaf 01.12.2026); ohne Schalter bleibt sie leer.
 */
class ZasDispoBookingExport
{
    public const COLUMNS = ['PNr', 'Projekt', 'Dispo', 'VDatum'];
    public const COLUMNS_MIT_AUSTRAGEN = ['PNr', 'Projekt', 'Dispo', 'VDatum', 'Austragen'];

    /** Datenzeilen tragen eine fuenfte, leere Zelle — exakt wie Olafs Beispiel aus dem alten Portal. */
    private const ROW_COLUMNS = ['PNr', 'Projekt', 'Dispo', 'VDatum', ''];
    private const ROW_COLUMNS_MIT_AUSTRAGEN = ['PNr', 'Projekt', 'Dispo', 'VDatum', 'Austragen', ''];

    public function __construct(private readonly ?ZasAustragenSchalter $schalter = null) {}

    /** Werte, die `?dry_run=` als „nein“ gelten lassen; alles andere (auch ohne Wert) ist ein Trockenlauf. */
    private const NEIN = ['0', 'false', 'no', 'off', 'nein'];

    /**
     * Trockenlauf aus den Query-Parametern: `?dry_run`, `?dry_run=1`, `?dry_run=true`
     * sind Trockenlaeufe; nur ein ausdrueckliches Nein (0/false/no/off/nein) markiert.
     * Ein Test-Abruf darf nie aus Versehen Zeilen fuer immer verbrauchen.
     *
     * @param array<string, mixed> $query
     */
    public static function dryRun(array $query): bool
    {
        if (!array_key_exists('dry_run', $query)) {
            return false;
        }
        $wert = $query['dry_run'];
        if (!is_scalar($wert) && $wert !== null) {
            return true;
        }

        return !in_array(strtolower(trim((string) $wert)), self::NEIN, true);
    }

    /**
     * Kandidaten ermitteln, ohne etwas zu schreiben.
     *
     * `rows`: eine Zeile je Buchung (Person, Posten, Tag); `ids` sind alle
     * Zusage-Zeilen dahinter (Schwester-Anfragen tragen dieselbe Buchung
     * zweimal, JobOffersZusage sagt beiden zu). `abgedeckt`: Zusage-Zeilen,
     * deren Buchung schon ueber eine Schwester uebergeben, von Hand eingetragen
     * oder angekommen ist — sie werden nicht geliefert, nur als eingetragen
     * markiert.
     *
     * `mit_austragen`: immer true — die Spalte Austragen steht immer in der Datei (Olaf 01.12.2026: „Kannst Du
     * die neue Spalte schon mal leer anhängen?“). Eine 1 kommt nur bei Schalter an; sonst bleibt sie leer.
     *
     * @return array{rows: list<array{id:int, ids:list<int>, PNr:string, Projekt:string, Dispo:string, VDatum:string, Austragen?:string}>, abgedeckt: list<int>, mit_austragen: bool}
     */
    public function ermitteln(?string $einsatzRef = null): array
    {
        $einsatzRef = trim((string) $einsatzRef);
        $heute = now()->toDateString();
        $teamId = (int) (config('recruiting.zas.inbound_team_id') ?: 0);
        $ab = ($this->schalter ?? app(ZasAustragenSchalter::class))->ab();

        $zeilen = RecDispoJobOfferShift::query()
            ->with([
                'shift:id,request_id,rec_dispo_event_id,datum,dispoposten_id',
                'shift.event:id,einsatz_ref',
                'offer:id,rec_employee_id',
                'offer.employee:id,personnel_number',
            ])
            ->whereNotNull('accepted_at')
            ->whereNull('declined_at')
            ->whereNull('zas_exported_at')
            ->whereNull('zas_entered_at')
            ->whereNull('zas_assignment_id')
            ->whereHas('shift', fn ($q) => $q
                ->whereNotNull('dispoposten_id')->where('dispoposten_id', '!=', '')
                ->whereDate('datum', '>=', $heute)
                ->when($teamId > 0, fn ($q2) => $q2->whereHas('request', fn ($r) => $r->where('team_id', $teamId)))
                ->whereHas('event', fn ($e) => $e
                    ->whereNotNull('einsatz_ref')->where('einsatz_ref', '!=', '')
                    ->when($einsatzRef !== '', fn ($e2) => $e2->where('einsatz_ref', $einsatzRef))))
            ->whereHas('offer.employee', fn ($q) => $q
                ->whereNotNull('personnel_number')->where('personnel_number', '!=', '')
                ->where(fn ($t) => $t->whereNull('is_test')->orWhere('is_test', false)))
            ->orderBy('id')
            ->get()
            ->filter(fn (RecDispoJobOfferShift $z) => $z->shift !== null && $z->shift->event !== null && $z->offer?->employee !== null);

        $kandidaten = [];
        foreach ($zeilen as $z) {
            $pnr = trim((string) $z->offer->employee->personnel_number);
            $projekt = trim((string) $z->shift->event->einsatz_ref);
            $posten = trim((string) $z->shift->dispoposten_id);
            // Nach trim nochmal: reine Leerzeichen und Nummern ohne Firmenkennung (RG/MA) bleiben Handarbeit.
            if ($pnr === '' || $projekt === '' || $posten === '' || !ZasPersonnelNumber::hasPrefix($pnr)) {
                continue;
            }
            $kandidaten[] = [
                'id'        => (int) $z->id,
                'schluessel' => self::schluessel((int) $z->offer->rec_employee_id, $posten, $z->shift->datum->format('Y-m-d')),
                'PNr'       => $pnr,
                'Projekt'   => $projekt,
                'Dispo'     => $posten,
                'VDatum'    => $z->shift->datum->format('d.m.Y'),
                '_sort'     => $projekt . '|' . $z->shift->datum->format('Y-m-d') . '|' . $pnr . '|' . str_pad((string) $z->id, 12, '0', STR_PAD_LEFT),
            ];
        }
        $austragen = $ab !== null ? $this->austragenKandidaten($einsatzRef, $teamId, $ab) : [];
        if ($kandidaten === [] && $austragen === []) {
            return ['rows' => [], 'abgedeckt' => [], 'mit_austragen' => true];
        }

        $belegt = $this->belegteSchluessel(
            array_values(array_unique(array_map(fn ($k) => (int) explode('|', $k['schluessel'])[0], $kandidaten))),
            array_values(array_unique(array_column($kandidaten, 'Dispo'))),
        );
        // Ausgetragen, aber die 1 ist noch nicht raus: ZAS hat die Buchung noch.
        foreach ($austragen as $k) {
            $belegt[$k['schluessel']] = true;
        }

        $gruppen = [];
        $abgedeckt = [];
        foreach ($kandidaten as $k) {
            if (isset($belegt[$k['schluessel']])) {
                $abgedeckt[] = $k['id'];
                continue;
            }
            $gruppen[$k['schluessel']] ??= $k + ['ids' => []];
            $gruppen[$k['schluessel']]['ids'][] = $k['id'];
        }

        // Austragungen: keine 1, solange fuer dieselbe Buchung eine Zusage steht (ZAS soll sie behalten).
        if ($austragen !== []) {
            $aktiv = $this->aktiveSchluessel(
                array_values(array_unique(array_map(fn ($k) => (int) explode('|', $k['schluessel'])[0], $austragen))),
                array_values(array_unique(array_column($austragen, 'Dispo'))),
            );
            $raus = [];
            foreach ($austragen as $k) {
                if (isset($aktiv[$k['schluessel']])) {
                    continue;
                }
                $raus[$k['schluessel']] ??= $k + ['ids' => [], 'Austragen' => '1'];
                $raus[$k['schluessel']]['ids'][] = $k['id'];
            }
            foreach ($raus as $schluessel => $g) {
                $gruppen['-' . $schluessel] = $g;
            }
        }
        usort($gruppen, fn ($a, $b) => strcmp($a['_sort'], $b['_sort']));

        return [
            'rows'          => array_map(fn (array $g) => array_diff_key($g, ['_sort' => true, 'schluessel' => true]), array_values($gruppen)),
            'abgedeckt'     => $abgedeckt,
            'mit_austragen' => true,
        ];
    }

    /**
     * Austragungen, deren 1 noch nicht abgeholt ist (fuer den Hinweis beim Ausschalten, Review 01.12.: ohne
     * Schalter gehen sie nie raus, das Buero bekam aber „geht automatisch“ gesagt).
     */
    public function offeneAustragungen(CarbonInterface $ab): int
    {
        $teamId = (int) (config('recruiting.zas.inbound_team_id') ?: 0);

        return count($this->austragenKandidaten('', $teamId, $ab));
    }

    /** Beziehungen, die austragenGehtRaus() braucht. */
    public const AUSTRAGEN_WITH = [
        'shift:id,request_id,rec_dispo_event_id,datum,dispoposten_id',
        'shift.event:id,einsatz_ref',
        'shift.request:id,team_id',
        'offer:id,rec_employee_id',
        'offer.employee:id,personnel_number,is_test',
    ];

    /**
     * EINE Regel fuer „geht die 1 an ZAS?“ — fuer den Abruf UND fuer den Hinweis nach dem Austragen
     * (Review 01.12.: sonst hiesse es „geht automatisch“, obwohl die Zeile nie rausgeht):
     * Schalter an, ausgetragen nach dem Einschalten, NICHT ueber eine Absage auf der Veranstaltungsseite
     * (deren Einbuchung behaelt ZAS mit seinem eigenen Status; ein Rueckgaengig dort holt die Zusage nicht
     * zurueck), ZAS hat die Buchung, 1 noch nicht raus, Tag weder vor der Austragung noch vor heute
     * (ein vergangener Tag kann in ZAS schon Zeiten und Lohn tragen), Posten, Einsatznummer,
     * Personalnummer mit RG/MA, keine Testperson, richtiges Team.
     */
    public static function austragenGehtRaus(RecDispoJobOfferShift $z, ?CarbonInterface $ab, int $teamId = 0, string $einsatzRef = ''): bool
    {
        if ($ab === null || $z->declined_reason !== DispoJobZusageAustragen::GRUND || $z->accepted_at !== null
            || $z->declined_at === null || $z->zas_austragen_exported_at !== null
            || $z->declined_note === DispoJobZusageAustragen::NOTIZ_ABSAGE) {
            return false;
        }
        if ($z->zas_exported_at === null && $z->zas_entered_at === null && $z->zas_assignment_id === null) {
            return false; // ZAS kennt die Buchung nicht
        }
        $shift = $z->shift;
        $employee = $z->offer?->employee;
        if ($shift === null || $shift->event === null || $employee === null || (bool) $employee->is_test) {
            return false;
        }
        if ($teamId > 0 && (int) ($shift->request?->team_id ?? 0) !== $teamId) {
            return false;
        }
        $heute = now()->setTimezone('Europe/Berlin')->format('Y-m-d');
        if ($shift->datum->format('Y-m-d') < $heute || !ZasAustragenSchalter::gehtAutomatisch($ab, true, $shift->datum, $z->declined_at)) {
            return false;
        }
        $projekt = trim((string) $shift->event->einsatz_ref);
        if ($projekt === '' || trim((string) $shift->dispoposten_id) === '' || ($einsatzRef !== '' && $projekt !== $einsatzRef)) {
            return false;
        }

        return ZasPersonnelNumber::hasPrefix(trim((string) $employee->personnel_number));
    }

    /**
     * Ausgetragene Zusagen, deren 1 an ZAS gehen soll (noch ohne den Abgleich gegen wieder zugesagte
     * Buchungen). Je Zeile: id, schluessel, Spalten, _sort.
     *
     * @return list<array{id:int, schluessel:string, PNr:string, Projekt:string, Dispo:string, VDatum:string, _sort:string}>
     */
    private function austragenKandidaten(string $einsatzRef, int $teamId, CarbonInterface $ab): array
    {
        $zeilen = RecDispoJobOfferShift::query()
            ->with(self::AUSTRAGEN_WITH)
            ->where('declined_reason', DispoJobZusageAustragen::GRUND)
            ->whereNotNull('declined_at')->where('declined_at', '>=', $ab)
            ->whereNull('accepted_at')
            ->whereNull('zas_austragen_exported_at')
            ->where(fn ($q) => $q->whereNotNull('zas_exported_at')->orWhereNotNull('zas_entered_at')->orWhereNotNull('zas_assignment_id'))
            ->whereHas('shift', fn ($q) => $q->whereDate('datum', '>=', now()->setTimezone('Europe/Berlin')->toDateString()))
            ->orderBy('id')
            ->get();

        $aus = [];
        foreach ($zeilen as $z) {
            if (!self::austragenGehtRaus($z, $ab, $teamId, $einsatzRef)) {
                continue;
            }
            $pnr = trim((string) $z->offer->employee->personnel_number);
            $projekt = trim((string) $z->shift->event->einsatz_ref);
            $posten = trim((string) $z->shift->dispoposten_id);
            $aus[] = [
                'id'         => (int) $z->id,
                'schluessel' => self::schluessel((int) $z->offer->rec_employee_id, $posten, $z->shift->datum->format('Y-m-d')),
                'PNr'        => $pnr,
                'Projekt'    => $projekt,
                'Dispo'      => $posten,
                'VDatum'     => $z->shift->datum->format('d.m.Y'),
                '_sort'      => $projekt . '|' . $z->shift->datum->format('Y-m-d') . '|' . $pnr . '|' . str_pad((string) $z->id, 12, '0', STR_PAD_LEFT),
            ];
        }

        return $aus;
    }

    /**
     * Buchungen (Person, Posten, Tag) mit einer stehenden Zusage — egal ob schon in ZAS.
     *
     * @param list<int> $employeeIds
     * @param list<string> $posten
     * @return array<string, true>
     */
    private function aktiveSchluessel(array $employeeIds, array $posten): array
    {
        if ($employeeIds === [] || $posten === []) {
            return [];
        }
        $out = [];
        RecDispoJobOfferShift::query()
            ->with(['shift:id,datum,dispoposten_id', 'offer:id,rec_employee_id'])
            ->whereNotNull('accepted_at')->whereNull('declined_at')
            ->whereHas('offer', fn ($q) => $q->whereIn('rec_employee_id', $employeeIds))
            ->whereHas('shift', fn ($q) => $q->whereIn('dispoposten_id', array_map('strval', $posten)))
            ->get()
            ->each(function ($r) use (&$out) {
                if ($r->shift !== null && $r->offer !== null) {
                    $out[self::schluessel((int) $r->offer->rec_employee_id, trim((string) $r->shift->dispoposten_id), $r->shift->datum->format('Y-m-d'))] = true;
                }
            });

        return $out;
    }

    /** Nur die lieferbaren Zeilen (Lesen ohne Schreiben). */
    public function rows(?string $einsatzRef = null): array
    {
        return $this->ermitteln($einsatzRef)['rows'];
    }

    /**
     * Beanspruchen vor dem Ausliefern: je Buchung ein bedingter UPDATE auf die
     * fuehrende Zeile (`zas_exported_at IS NULL`). Nur Zeilen, die DIESER Abruf
     * beansprucht hat, kommen in die Datei; der Rest gehoert einem parallelen
     * Abruf. Schwestern derselben Buchung werden mit markiert. `zas_entered_at`
     * wird gesetzt, wo noch kein Haken von Hand steht (`zas_entered_by_user_id`
     * bleibt leer: das war die Automatik).
     *
     * @param array{rows: list<array<string, mixed>>, abgedeckt: list<int>} $ermittelt
     * @return list<array{id:int, ids:list<int>, PNr:string, Projekt:string, Dispo:string, VDatum:string}> gelieferte Zeilen
     */
    public function beanspruchen(array $ermittelt): array
    {
        $jetzt = now();
        $geliefert = [];
        foreach ($ermittelt['rows'] ?? [] as $row) {
            if (($row['Austragen'] ?? '') === '1') {
                if ($this->austragenBeanspruchen($row, $jetzt)) {
                    $geliefert[] = $row;
                }
                continue;
            }
            $n = RecDispoJobOfferShift::query()
                ->whereKey((int) $row['id'])->whereNull('zas_exported_at')
                ->update(['zas_exported_at' => $jetzt]);
            if ($n !== 1) {
                continue; // ein paralleler Abruf war schneller — der liefert diese Zeile
            }
            $ids = array_values(array_unique(array_map('intval', (array) ($row['ids'] ?? [$row['id']]))));
            RecDispoJobOfferShift::query()->whereIn('id', $ids)->whereNull('zas_exported_at')->update(['zas_exported_at' => $jetzt]);
            RecDispoJobOfferShift::query()->whereIn('id', $ids)->whereNull('zas_entered_at')->update(['zas_entered_at' => $jetzt]);
            $geliefert[] = $row;
        }

        $abgedeckt = array_values(array_unique(array_map('intval', $ermittelt['abgedeckt'] ?? [])));
        if ($abgedeckt !== []) {
            // Buchung ist ueber eine Schwester schon in ZAS: als eingetragen markieren, nie liefern.
            RecDispoJobOfferShift::query()->whereIn('id', $abgedeckt)->whereNull('zas_entered_at')->update(['zas_entered_at' => $jetzt]);
        }

        if ($geliefert !== [] || $abgedeckt !== []) {
            // Austragungen getrennt: `ids` ist die Eingabe fuer recruiting:dispo-buchungen-erneut.
            $buchungen = array_values(array_filter($geliefert, fn ($r) => ($r['Austragen'] ?? '') !== '1'));
            $austragungen = array_values(array_filter($geliefert, fn ($r) => ($r['Austragen'] ?? '') === '1'));
            Log::info('ZAS dispo bookings: Zusagen uebergeben', [
                'geliefert'    => count($geliefert),
                'ids'          => array_merge([], ...array_map(fn ($r) => (array) $r['ids'], $buchungen)),
                'ausgetragen'  => array_merge([], ...array_map(fn ($r) => (array) $r['ids'], $austragungen)),
                'abgedeckt'    => $abgedeckt,
            ]);
        }

        return $geliefert;
    }

    /**
     * Austragung beanspruchen (Review 01.12.): in EINER Transaktion alle Zeilen der Buchung sperren (aufsteigende
     * ID, wie DispoJobZusageAustragen), dann pruefen, dass fuer Person/Posten/Tag keine Zusage mehr steht, und
     * alle Zeilen in einem UPDATE markieren. Eine gleichzeitige Ruecknahme wartet so entweder auf den Abruf
     * (sieht dann den Marker und schickt die Buchung neu) oder gewinnt (dann geht keine 1 raus).
     *
     * @param array<string, mixed> $row
     */
    private function austragenBeanspruchen(array $row, CarbonInterface $jetzt): bool
    {
        $ids = array_values(array_unique(array_map('intval', (array) ($row['ids'] ?? [$row['id']]))));
        sort($ids);

        return (bool) \Illuminate\Support\Facades\DB::connection((new RecDispoJobOfferShift())->getConnectionName())->transaction(function () use ($ids, $row, $jetzt) {
            $zeilen = RecDispoJobOfferShift::query()->whereIn('id', $ids)->orderBy('id')->lockForUpdate()
                ->with(['shift:id,datum,dispoposten_id', 'offer:id,rec_employee_id'])->get();
            $fuehrend = $zeilen->firstWhere('id', (int) $row['id']);
            $offen = fn ($z) => $z->declined_reason === DispoJobZusageAustragen::GRUND && $z->accepted_at === null && $z->zas_austragen_exported_at === null;
            if ($fuehrend === null || !$offen($fuehrend) || $fuehrend->shift === null || $fuehrend->offer === null) {
                return false;
            }
            $posten = trim((string) $fuehrend->shift->dispoposten_id);
            $aktiv = $this->aktiveSchluessel([(int) $fuehrend->offer->rec_employee_id], [$posten]);
            if (isset($aktiv[self::schluessel((int) $fuehrend->offer->rec_employee_id, $posten, $fuehrend->shift->datum->format('Y-m-d'))])) {
                return false; // inzwischen wieder zugesagt: ZAS soll die Buchung behalten
            }
            $markieren = $zeilen->filter($offen)->pluck('id')->all();
            RecDispoJobOfferShift::query()->whereIn('id', $markieren)->update(['zas_austragen_exported_at' => $jetzt]);

            return true;
        });
    }

    /**
     * Datei im ZAS-Format: Kopf mit vier Spalten, Datenzeilen mit fuenfter leerer Zelle.
     * Mit Spalte Austragen (seit 01.12.2026 immer, s. ermitteln()): fuenfte Spalte Austragen, Datenzeilen mit
     * sechster leerer Zelle. Ohne (nur noch in Tests/Altaufrufen): vier Spalten.
     *
     * @param list<array<string, mixed>> $rows
     */
    public function csv(array $rows, ZasCsvBuilder $builder, bool $mitAustragen = false): string
    {
        $out = ZasCsvBuilder::BOM . $builder->buildHeaderLine($mitAustragen ? self::COLUMNS_MIT_AUSTRAGEN : self::COLUMNS);
        foreach ($rows as $row) {
            $out .= $builder->buildRow($row, $mitAustragen ? self::ROW_COLUMNS_MIT_AUSTRAGEN : self::ROW_COLUMNS);
        }

        return $out;
    }

    public static function schluessel(int $employeeId, string $posten, string $datumIso): string
    {
        return $employeeId . '|' . $posten . '|' . $datumIso;
    }

    /**
     * Buchungen (Person, Posten, Tag), die schon uebergeben, von Hand eingetragen
     * oder angekommen sind — eingegrenzt auf die Personen und Posten der Kandidaten.
     *
     * @param list<int> $employeeIds
     * @param list<string> $posten
     * @return array<string, true>
     */
    private function belegteSchluessel(array $employeeIds, array $posten): array
    {
        if ($employeeIds === [] || $posten === []) {
            return [];
        }
        $rows = RecDispoJobOfferShift::query()
            ->with(['shift:id,datum,dispoposten_id', 'offer:id,rec_employee_id'])
            ->whereNotNull('accepted_at')->whereNull('declined_at')
            ->where(fn ($q) => $q->whereNotNull('zas_exported_at')->orWhereNotNull('zas_entered_at')->orWhereNotNull('zas_assignment_id'))
            ->whereHas('offer', fn ($q) => $q->whereIn('rec_employee_id', $employeeIds))
            ->whereHas('shift', fn ($q) => $q->whereIn('dispoposten_id', array_map('strval', $posten)))
            ->get();
        $out = [];
        foreach ($rows as $r) {
            if ($r->shift === null || $r->offer === null) {
                continue;
            }
            $out[self::schluessel((int) $r->offer->rec_employee_id, trim((string) $r->shift->dispoposten_id), $r->shift->datum->format('Y-m-d'))] = true;
        }

        return $out;
    }
}
