<?php

namespace Platform\Recruiting\Services\Zas\Dispo;

use Illuminate\Support\Facades\Log;
use Platform\Recruiting\Models\RecDispoAssignment;
use Platform\Recruiting\Models\RecEmployee;
use Platform\Recruiting\Services\Zas\ZasCsvBuilder;
use Platform\Recruiting\Services\Zeit\DispoUeberhang;
use Platform\Recruiting\Services\Zeit\DispoWaesche;
use Platform\Recruiting\Services\Zeit\DispoZeitBezug;
use Platform\Recruiting\Services\Zeit\DispoZeiten;
use Platform\Recruiting\Services\Zeit\RheingedeckZeitRegeln;
use Platform\Recruiting\Services\Zeit\Waesche\WaescheRechner;
use Platform\Recruiting\Services\Zeit\ZeitAnzeige;
use Platform\Recruiting\Support\ZasPersonnelNumber;
use Platform\Recruiting\Zeit\ZeitEintrag;
use Platform\Recruiting\Zeit\ZeitRechner;

/**
 * Zeiten an ZAS (Olaf 19./20.11.2026): erledigte Zeiteintraege im Format des
 * bisherigen Webportals, damit ZAS nichts umbauen muss
 * (Beispiel `Zeiterfassung.txt`):
 *
 *   PNr;VID;EDatum;VDatum;Start;Ende;Pause;Stunden;Fahrzeit;ZASID;erfasstvon;Bemerkung;Wäsche;Wgross;abgesagt;verspaetet;Wzurueck|;
 *
 * Hinten haengen WAbzug/WKunde/Wfehlt (Mail an Olaf 20.11.: „zusätzliche
 * Felder hinten dran, kein Problem“) und WPreis (Olaf 01.12. „Kostenfaktor“: Preis
 * je fehlendem Teil, paarweise zu Wfehlt, z. B. 12,00|8,50). WAbzug (Euro, Komma) und Wfehlt (Teile mit
 * | getrennt) kommen aus der Wäsche-Erfassung (DispoWaesche, Markus' Regeln).
 * Wäsche/Wgross/Wzurueck/WKunde bleiben vorerst LEER: was ZAS dort heute rechnet
 * und welche IDs aus {Dispo6} gelten, beantwortet Olaf noch — eine falsche
 * Bezeichnung in Wgross liefe in ZAS sonst in die Lohnrechnung.
 *
 * Byteweise wie Olafs Beispiel: UTF-8 OHNE BOM, CRLF, Kopf endet auf `|;`,
 * Datenzeilen auf `;|;`. Pause und Stunden als Dezimalstunden mit Komma
 * (0,5 / 6,00), Pause leer bei 0. Fahrzeit bleibt leer, abgesagt/verspaetet
 * auch („kommt später“ ist nur Planung vor Ort, Markus 20.11.).
 *
 * Geliefert wird nur, was die Disposition als erledigt markiert hat — jeder
 * Eintrag genau einmal (Marker `zas_exported_at`, beanspruchen vor dem
 * Ausliefern wie bei den Buchungen). Danach ist er auch fuer das Wieder-Oeffnen
 * gesperrt (DispoZeiten::oeffnen), Korrekturen macht das Buero in ZAS.
 */
class ZasZeitenExport
{
    public const COLUMNS = [
        'PNr', 'VID', 'EDatum', 'VDatum', 'Start', 'Ende', 'Pause', 'Stunden', 'Fahrzeit', 'ZASID',
        'erfasstvon', 'Bemerkung', 'Wäsche', 'Wgross', 'abgesagt', 'verspaetet', 'Wzurueck',
        'WAbzug', 'WKunde', 'Wfehlt', 'WPreis',
    ];

    /**
     * Rabatt in Prozent (Olaf 11.12.2026: „ein Feld Rabatt einzufügen“, 14.12.: „ich habe es bereits
     * eingebaut … Bei der Rechnungserstellung wird der Rabatt berücksichtigt. Für den Lohn hat es keinen
     * Einfluss.“). Von uns nur leer oder 100: der Teamleiter haelt beim Einchecken einer Person ueber
     * dem Bedarf fest, ob der Kunde sie zahlt (DispoUeberhang). Die Stunden bleiben unveraendert.
     * Die Spalte haengt ganz hinten und kommt erst, wenn der Schalter „Über Bedarf“ an ist oder eine
     * Zeile der Lieferung einen Rabatt traegt — vorher bleibt die Datei byteweise wie bisher.
     */
    public const SPALTE_RABATT = 'Rabatt';
    public const RABATT_KUNDE_ZAHLT_NICHT = '100';

    private const ZEITFELDER = ['kommen_at', 'gehen_at'];

    /** @var array<int, string> Mitarbeiter-ID => Personalnummer (je Abruf) */
    private array $pnrCache = [];

    /** @var array<int, array<string, array<string, true>>> Veranstaltung => Teamleiter-Namen */
    private array $tlCache = [];

    public function __construct(
        private readonly RheingedeckZeitRegeln $regeln = new RheingedeckZeitRegeln(),
        private readonly ?DispoWaesche $waesche = null,
        private readonly ?DispoUeberhang $ueberhang = null,
    ) {}

    /**
     * Lieferbare Zeilen ermitteln, ohne etwas zu schreiben.
     *
     * @return list<array<string, mixed>> je Zeile `id` (Zeiteintrag) plus die Spalten
     */
    public function ermitteln(?string $einsatzRef = null): array
    {
        $einsatzRef = trim((string) $einsatzRef);
        $teamId = (int) (config('recruiting.zas.inbound_team_id') ?: 0);

        $eintraege = ZeitEintrag::query()
            ->where('person_typ', DispoZeitBezug::PERSON_TYP)
            ->where('bezug_typ', DispoZeitBezug::BEZUG_TYP)
            ->whereNotNull('gesperrt_at')
            ->where('gesperrt_grund', DispoZeiten::GRUND_ERLEDIGT)
            ->whereNotNull('kommen_at')
            ->whereNotNull('gehen_at')
            ->whereNull('zas_exported_at')
            ->when($teamId > 0, fn ($q) => $q->where(fn ($t) => $t->whereNull('team_id')->orWhere('team_id', $teamId)))
            ->orderBy('tag')->orderBy('id')
            ->get();
        if ($eintraege->isEmpty()) {
            return [];
        }

        $assignments = RecDispoAssignment::query()
            ->with(['event:id,einsatz_ref,ist_test', 'employee:id,personnel_number,is_test'])
            ->whereIn('id', $eintraege->pluck('bezug_id')->unique()->values()->all())
            ->get()->keyBy('id');

        $verlauf = $this->letzteZeitbuchung($eintraege->pluck('id')->all());
        $waesche = ($this->waesche ?? app(DispoWaesche::class))->rechnungen(
            $assignments->filter(fn ($a) => $a->rec_employee_id !== null)->map(fn ($a) => (int) $a->rec_employee_id)->all()
        );

        // Einbuchung => Mitarbeiter, den der Kunde nicht zahlt (Rabatt 100).
        $ohneKunde = ($this->ueberhang ?? app(DispoUeberhang::class))->ohneKunde($assignments->keys()->map(fn ($id) => (int) $id)->all());

        $zeilen = [];
        foreach ($eintraege as $e) {
            $a = $assignments->get((int) $e->bezug_id);
            if ($a === null || $a->event === null || $a->employee === null) {
                continue; // Einbuchung weg: nichts, woran ZAS die Zeile haengen koennte
            }
            if ((int) $a->rec_employee_id !== (int) $e->person_id || (bool) $a->employee->is_test) {
                continue; // Zeile gehoert inzwischen jemand anderem (Personenwechsel) bzw. Testperson
            }
            if ((bool) $a->event->ist_test) {
                continue; // Test-Veranstaltung: ZAS kennt sie nicht, auch nicht bei einer echten Person
            }
            $pnr = trim((string) $a->employee->personnel_number);
            $vid = trim((string) $a->event->einsatz_ref);
            $zasId = trim((string) $a->ds_ref);
            if ($pnr === '' || $vid === '' || $zasId === '' || !ZasPersonnelNumber::hasPrefix($pnr)) {
                continue;
            }
            if ($einsatzRef !== '' && $vid !== $einsatzRef) {
                continue;
            }

            $anwesend = ZeitRechner::anwesendMinuten($e->kommen_at, $e->gehen_at);
            $pause = ZeitRechner::pauseMinuten($e->pause_minuten, $anwesend, $this->regeln);
            $arbeit = (int) ZeitRechner::arbeitsMinuten($anwesend, $pause);

            $zeilen[] = [
                'id'         => (int) $e->id,
                'PNr'        => $pnr,
                'VID'        => $vid,
                'EDatum'     => ZeitAnzeige::ortszeit($e->gesperrt_at)?->format('d.m.Y') ?? '',
                'VDatum'     => $e->tag->format('d.m.Y'),
                'Start'      => ZeitAnzeige::uhrzeit($e->kommen_at),
                'Ende'       => ZeitAnzeige::uhrzeit($e->gehen_at),
                'Pause'      => $pause > 0 ? self::dezimal($pause, false) : '',
                'Stunden'    => self::dezimal($arbeit, true),
                'ZASID'      => $zasId,
                'erfasstvon' => $this->erfasstVon($verlauf[(int) $e->id] ?? null, $a),
                'Bemerkung'  => self::freitext((string) $e->bemerkung),
                '_gesperrt'  => $e->getRawOriginal('gesperrt_at'),
                // Nur fuer genau die Person, fuer die entschieden wurde (nach einem Personenwechsel nicht).
                self::SPALTE_RABATT => ($ohneKunde[(int) $a->id] ?? null) === (int) $e->person_id ? self::RABATT_KUNDE_ZAHLT_NICHT : '',
            ] + self::waescheSpalten($waesche[(int) $a->id] ?? null);
        }

        return $zeilen;
    }

    /**
     * Beanspruchen vor dem Ausliefern: bedingter UPDATE je Zeile. Nur Zeilen, die
     * DIESER Abruf markiert hat, kommen in die Datei; der Eintrag muss dabei noch
     * erledigt sein (sonst wurde er inzwischen wieder geoeffnet).
     *
     * @param list<array<string, mixed>> $zeilen
     * @return list<array<string, mixed>>
     */
    public function beanspruchen(array $zeilen): array
    {
        $jetzt = now();
        $geliefert = [];
        foreach ($zeilen as $z) {
            // Genau der Sperr-Stand, der gelesen wurde: inzwischen geoeffnet (und evtl. neu erledigt)
            // heisst, die Werte in $z sind veraltet — dann liefert erst der naechste Abruf.
            $n = ZeitEintrag::query()
                ->whereKey((int) $z['id'])
                ->whereNull('zas_exported_at')
                ->where('gesperrt_at', $z['_gesperrt'])
                ->update(['zas_exported_at' => $jetzt]);
            if ($n === 1) {
                $geliefert[] = $z;
            }
        }
        if ($geliefert !== []) {
            Log::info('ZAS Zeiten: erledigte Zeiten uebergeben', ['anzahl' => count($geliefert), 'ids' => array_column($geliefert, 'id')]);
        }

        return $geliefert;
    }

    /** @param list<array<string, mixed>> $zeilen */
    public function csv(array $zeilen, ZasCsvBuilder $builder): string
    {
        $spalten = $this->spalten($zeilen);
        $out = implode(ZasCsvBuilder::SEPARATOR, $spalten) . "|;\r\n";
        foreach ($zeilen as $z) {
            $out .= substr($builder->buildRow($z, $spalten), 0, -1) . "\r\n";
        }

        return $out;
    }

    /**
     * Spalten dieser Lieferung: die bisherigen, dazu hinten „Rabatt“, sobald der Schalter
     * „Über Bedarf“ an ist oder eine Zeile einen Rabatt traegt (dann darf er nie fehlen).
     *
     * @param list<array<string, mixed>> $zeilen
     * @return list<string>
     */
    public function spalten(array $zeilen): array
    {
        $mit = false;
        foreach ($zeilen as $z) {
            if (($z[self::SPALTE_RABATT] ?? '') !== '') {
                $mit = true;
                break;
            }
        }
        if (!$mit) {
            try {
                $mit = ($this->ueberhang ?? app(DispoUeberhang::class))->aktiv();
            } catch (\Throwable) {
                $mit = false;
            }
        }

        return $mit ? [...self::COLUMNS, self::SPALTE_RABATT] : self::COLUMNS;
    }

    /**
     * @param array{abzugCent:int, fehlt:list<string>, fehltCent:list<int>, ausgegeben:list<string>}|null $rechnung
     * @return array{WAbzug:string, Wfehlt:string, WPreis:string}
     */
    private static function waescheSpalten(?array $rechnung): array
    {
        if ($rechnung === null || $rechnung['ausgegeben'] === []) {
            return ['WAbzug' => '', 'Wfehlt' => '', 'WPreis' => ''];
        }
        // Wfehlt und WPreis paarweise: Teil n in Wfehlt kostet Preis n in WPreis (Olaf 01.12.: „Kostenfaktor“).
        // Ein Name, der nach dem Säubern leer ist, fällt mit seinem Preis zusammen raus.
        $namen = [];
        $preise = [];
        foreach ($rechnung['fehlt'] as $i => $name) {
            $name = self::freitext($name);
            if ($name === '') {
                continue;
            }
            $namen[] = $name;
            $preise[] = WaescheRechner::euro((int) ($rechnung['fehltCent'][$i] ?? 0));
        }

        return [
            'WAbzug' => WaescheRechner::euro($rechnung['abzugCent']),
            // Trenner wie in Wgross (Olaf 20.11.); ein | im Namen selbst wird zum Leerzeichen.
            'Wfehlt' => implode('|', $namen),
            'WPreis' => implode('|', $preise),
        ];
    }

    /**
     * Freitext zellsicher machen: der CSV-Baustein entfernt nur `|;`, ein `|` am Zellende
     * ergaebe mit dem Trenner aber ein vorzeitiges Zeilenende. Darum `|` und alle
     * Steuer-/Trennzeichen (auch U+2028/U+2029) zu Leerzeichen, Leerraum zusammengezogen.
     */
    public static function freitext(string $text): string
    {
        $text = (string) preg_replace('/[\p{C}\p{Zl}\p{Zp}|]+/u', ' ', $text);

        return trim((string) preg_replace('/\s+/u', ' ', $text));
    }

    /** Minuten als Dezimalstunden mit Komma: Stunden immer zwei Stellen (6,00), Pause knapp (0,5 / 0,75). */
    public static function dezimal(int $minuten, bool $zweiStellen): string
    {
        $text = number_format(max(0, $minuten) / 60, 2, ',', '');

        return $zweiStellen ? $text : rtrim(rtrim($text, '0'), ',');
    }

    /**
     * Wer die Zeit gebucht hat (Olaf: „erfasstvon“ = Personalnummer, darf leer
     * sein). Massgeblich ist die letzte Buchung von Kommen oder Gehen:
     * Mitarbeiter selbst → seine Nummer; Teamleiter am Eventzugang → die Nummer
     * des gleichnamigen Teamleiters dieser Veranstaltung, wenn eindeutig;
     * Buero mit eigener Anmeldung oder unklar → leer.
     *
     * @param array{akteur_typ:string, akteur_id:?int, akteur_name:string}|null $buchung
     */
    private function erfasstVon(?array $buchung, RecDispoAssignment $a): string
    {
        if ($buchung === null) {
            return '';
        }
        if ($buchung['akteur_typ'] === DispoZeitBezug::PERSON_TYP && $buchung['akteur_id'] !== null) {
            $id = (int) $buchung['akteur_id'];
            $this->pnrCache[$id] ??= trim((string) RecEmployee::query()->whereKey($id)->value('personnel_number'));

            return ZasPersonnelNumber::hasPrefix($this->pnrCache[$id]) ? $this->pnrCache[$id] : '';
        }
        $zusatz = DispoZeiten::EVENTZUGANG;
        $name = $buchung['akteur_name'];
        if ($buchung['akteur_typ'] !== 'user' || !str_ends_with($name, $zusatz)) {
            return '';
        }
        $gesucht = self::namensSchluessel(substr($name, 0, -strlen($zusatz)));
        if ($gesucht === '') {
            return '';
        }

        $treffer = $this->teamleiterNamen((int) $a->rec_dispo_event_id)[$gesucht] ?? [];

        return count($treffer) === 1 ? (string) array_key_first($treffer) : '';
    }

    /**
     * Teamleiter der Veranstaltung nach Namensschluessel => [Personalnummer => true] — dieselbe
     * Auswahl wie die Namensvorschlaege am Eventzugang (Show::zeitTeamleiterVorschlaege): aktive
     * Einbuchungen mit Taetigkeit „TL“/„Teamleit…“. Einmal je Veranstaltung geladen.
     *
     * @return array<string, array<string, true>>
     */
    private function teamleiterNamen(int $eventId): array
    {
        if (isset($this->tlCache[$eventId])) {
            return $this->tlCache[$eventId];
        }
        $aus = [];
        $kollegen = RecDispoAssignment::query()
            ->with('employee:id,first_name,last_name,personnel_number')
            ->where('rec_dispo_event_id', $eventId)
            ->whereNotNull('rec_employee_id')
            ->whereNull('missing_since')->whereNull('deletion_marked_at')->whereNull('declined_at')
            ->get();
        foreach ($kollegen as $k) {
            $emp = $k->employee;
            $t = mb_strtolower(trim((string) $k->taetigkeit));
            if ($emp === null || ($t !== 'tl' && !str_contains($t, 'teamleit'))) {
                continue;
            }
            $pnr = trim((string) $emp->personnel_number);
            if (!ZasPersonnelNumber::hasPrefix($pnr)) {
                continue;
            }
            foreach ([$emp->first_name . ' ' . $emp->last_name, $emp->last_name . ' ' . $emp->first_name] as $n) {
                $aus[self::namensSchluessel($n)][$pnr] = true;
            }
        }

        return $this->tlCache[$eventId] = $aus;
    }

    private static function namensSchluessel(string $name): string
    {
        $name = (string) preg_replace('/[\p{C},]+/u', ' ', $name);

        return mb_strtolower(trim((string) preg_replace('/\s+/u', ' ', $name)));
    }

    /**
     * Letzte Buchung von Kommen/Gehen je Zeiteintrag.
     *
     * @param list<int> $ids
     * @return array<int, array{akteur_typ:string, akteur_id:?int, akteur_name:string}>
     */
    private function letzteZeitbuchung(array $ids): array
    {
        $aus = [];
        $zeilen = \Illuminate\Support\Facades\DB::table('rec_zeit_verlauf')
            ->whereIn('rec_zeit_eintrag_id', $ids)
            ->whereIn('feld', self::ZEITFELDER)
            // Das System bucht keine Zeit: ein Angleich (FrueheCheckinsAngleichen) aendert nicht, wer erfasst hat.
            ->where('akteur_typ', '!=', 'system')
            ->orderBy('id')
            ->get(['rec_zeit_eintrag_id', 'akteur_typ', 'akteur_id', 'akteur_name']);
        foreach ($zeilen as $z) {
            $aus[(int) $z->rec_zeit_eintrag_id] = [
                'akteur_typ'  => (string) $z->akteur_typ,
                'akteur_id'   => $z->akteur_id === null ? null : (int) $z->akteur_id,
                'akteur_name' => (string) $z->akteur_name,
            ];
        }

        return $aus;
    }
}
