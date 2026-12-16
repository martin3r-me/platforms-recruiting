<?php

namespace Platform\Recruiting\Services\Zeit;

use Illuminate\Support\Facades\Log;
use Platform\Recruiting\Models\RecApplicantSettings;
use Platform\Recruiting\Models\RecDispoAssignment;
use Platform\Recruiting\Models\RecDispoBedarf;
use Platform\Recruiting\Models\RecDispoEvent;
use Platform\Recruiting\Models\RecZeitUeberhang;
use Platform\Recruiting\Zeit\ZeitAkteur;
use Platform\Recruiting\Zeit\ZeitEintrag;
use Platform\Recruiting\Zeit\ZeitVerlauf;

/**
 * Ueberhang beim Einchecken (Markus 18.11. + 02.12.2026, Olaf 14.12.2026).
 *
 * Markus plant bei manchen Veranstaltungen mehr Leute ein, als der Kunde bestellt hat
 * (z. B. 28 benoetigt, 32 eingeplant). Wer ueber dem Bedarf eincheckt, wird hier
 * vorgemerkt; der Teamleiter haelt dann fest:
 *  - „Kunde zahlt“ (mit Namen des Freigebenden beim Kunden) oder
 *  - „Kunde zahlt nicht“ (Markus 02.12.: „wird für 4h eingesetzt und muss dann
 *    ausgecheckt werden“) → in der Zeiten-Datei an ZAS steht Rabatt 100, der Lohn
 *    bleibt voll (Olaf 14.12.: „Für den Lohn hat es keinen Einfluss“).
 *
 * Gezaehlt wird die Gesamtmenge je Veranstaltung + Tag, ueber alle Taetigkeiten
 * (Markus 14.12.2026: „du musst bitte nur die Gesamtmenge prüfen lassen. Es ist egal
 * in welcher Stückelung der Qualifikationen wir das Projekt disponieren. Wenn 50
 * Mitarbeiter gemischt bestellt sind, muss ab dem 51 Mitarbeiter der den Check in
 * auslöst der Prozess starten.“). Der Bedarf ist die Summe der BESTELLTEN Menge
 * (`soll_anzahl`, Olafs „Soll-Dispo-Zahl“ vom 15.12.2026) aller aktiven Bedarfszeilen
 * der Veranstaltung an dem Tag — nicht `anzahl`, das ist die „Anzahl der Disponierten“
 * und enthaelt die zusaetzlich Eingeplanten schon. Gibt es an dem Tag gar keinen Bedarf
 * oder fehlt die bestellte Menge an einem Posten, wird NICHT nachgefragt — lieber keine
 * Frage als eine falsche.
 *
 * Bedarf und Rang sind ein Schnappschuss vom Einchecken und bleiben stehen: kommt
 * danach jemand dazu oder aendert ZAS den Bedarf, rechnet nichts um. Erst wenn das
 * Kommen wieder geleert wird, faellt die Vormerkung weg.
 *
 * Eigener Schalter (`zeit_ueberhang_aktiv`), zusaetzlich zum Schalter der
 * Zeiterfassung. Aus heisst: nichts wird vorgemerkt, nichts gefragt, nichts gesperrt;
 * schon getroffene Entscheidungen gehen trotzdem an ZAS.
 */
class DispoUeberhang
{
    public const SETTING_AKTIV = 'zeit_ueberhang_aktiv';

    /** Feld und Art der Verlaufszeilen in rec_zeit_verlauf. */
    public const FELD = 'ueberhang';
    public const ART = 'ueberhang';

    /** Markus 02.12.2026: ohne Kundenfreigabe wird die Person 4 Stunden eingesetzt. */
    public const STUNDEN_OHNE_KUNDE = 4;

    public const TEXT_ZAHLT_NICHT = 'Kunde zahlt nicht (4 Stunden)';

    public function __construct(private ZeitSchalter $schalter)
    {
    }

    /** Beide Schalter an; jeder Fehler heisst „aus“. */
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

            // Schalter an, aber migrate noch nicht gelaufen: wie aus.
            return (bool) RecApplicantSettings::query()->where('team_id', $team)->first()?->getSetting(self::SETTING_AKTIV)
                && self::tabelleDa();
        } catch (\Throwable) {
            return false;
        }
    }

    /**
     * Nach jedem erfolgreichen Einchecken oder Korrigieren aufrufen. Merkt die Person
     * vor, wenn sie ueber dem Bedarf eingecheckt ist, und nimmt die Vormerkung zurueck,
     * wenn es kein Kommen mehr gibt. Wirft nie: das Stempeln selbst darf daran nicht
     * scheitern.
     */
    public function abgleichen(RecDispoAssignment $a): void
    {
        try {
            if (!$this->aktiv()) {
                return;
            }
            $bezug = DispoZeitBezug::fuer($a, $this->teamId());
            if ($bezug === null) {
                return;
            }
            $e = ZeitEintrag::finde($bezug->personTyp, $bezug->personId, $bezug->bezugTyp, $bezug->bezugId);
            $vorhanden = RecZeitUeberhang::query()->where('rec_dispo_assignment_id', (int) $a->id)->first();

            // Notnagel: der Import zieht die Vormerkung beim Personenwechsel mit um (umhaengen/personUmschreiben).
            // Haengt hier trotzdem noch eine fremde, gilt sie fuer die neue Person nicht.
            if ($vorhanden !== null && (int) $vorhanden->rec_employee_id !== $bezug->personId) {
                $vorhanden->delete();
                Log::info('Dispo Ueberhang: Vormerkung nach Personenwechsel entfernt', ['assignment' => (int) $a->id]);
                $vorhanden = null;
            }

            if ($e === null || $e->kommen_at === null) {
                if ($vorhanden !== null && ($e === null || !$e->istGesperrt())) {
                    $alt = self::text($vorhanden);
                    $vorhanden->delete();
                    if ($e !== null) {
                        $this->verlauf($e, $alt ?? self::rangText((int) $vorhanden->rang, (int) $vorhanden->bedarf), 'aufgehoben (kein Kommen mehr)', new ZeitAkteur('system', null, 'System'));
                    }
                }

                return;
            }
            if ($vorhanden !== null || $e->istGesperrt()) {
                return;
            }

            $taetigkeit = trim((string) $a->taetigkeit); // nur zur Anzeige, gezaehlt wird die Gesamtmenge
            $team = $this->teamId();

            // Zaehlen und Vormerken in einer Transaktion hinter der Sperre der Veranstaltung: checken zwei im
            // selben Augenblick an der Bedarfsgrenze ein, wird nur einer vorgemerkt (Review 14.12.2026).
            $e->getConnection()->transaction(function () use ($a, $e, $bezug, $taetigkeit, $team) {
                RecDispoEvent::query()->whereKey((int) $a->rec_dispo_event_id)->lockForUpdate()->first(['id']);
                if (RecZeitUeberhang::query()->where('rec_dispo_assignment_id', (int) $a->id)->exists()) {
                    return;
                }
                // Gezaehlt wird gegen die BESTELLTE Menge (`soll_anzahl`), nie gegen `anzahl`: das ist laut Olaf
                // (15.12.2026) die „Anzahl der Disponierten“ und enthaelt die zusaetzlich Eingeplanten schon.
                // Fehlt die bestellte Menge an auch nur einem Posten des Tages, ist die Summe nicht belastbar.
                $posten = RecDispoBedarf::query()
                    ->where('rec_dispo_event_id', (int) $a->rec_dispo_event_id)
                    ->whereDate('datum', $bezug->tag)
                    ->where('status_id', '!=', RecDispoBedarf::STATUS_STORNO)
                    ->whereNull('missing_since')
                    ->pluck('soll_anzahl');
                // Streng vergleichen: 0 ist eine echte bestellte Menge und darf nicht als „fehlt“ gelten (Review 16.12.2026).
                if ($posten->isEmpty() || $posten->containsStrict(null)) {
                    return; // kein Bedarf oder bestellte Menge nicht geliefert: nicht nachfragen
                }
                $bedarf = (int) $posten->sum();
                if ($bedarf <= 0) {
                    return; // nicht zuordenbar: nicht nachfragen
                }

                // Alle Einbuchungen der Veranstaltung an dem Tag, die es in ZAS noch gibt (nicht verschwunden,
                // nicht abgesagt, nicht zum Loeschen markiert); gezaehlt werden Koepfe mit Kommen.
                $personen = [];
                foreach (RecDispoAssignment::query()
                    ->where('rec_dispo_event_id', (int) $a->rec_dispo_event_id)
                    ->whereDate('datum', $bezug->tag)
                    ->whereNotNull('rec_employee_id')
                    ->whereNull('missing_since')
                    ->whereNull('deletion_marked_at')
                    ->whereNull('declined_at')
                    ->get(['id', 'rec_employee_id']) as $k) {
                    $personen[(int) $k->id] = (int) $k->rec_employee_id;
                }
                $personen[(int) $a->id] = $bezug->personId; // die eigene zaehlt immer: sie hat gerade eingecheckt
                $da = [];
                foreach (ZeitEintrag::query()
                    ->where('person_typ', DispoZeitBezug::PERSON_TYP)
                    ->where('bezug_typ', DispoZeitBezug::BEZUG_TYP)
                    ->whereIn('bezug_id', array_keys($personen))
                    ->whereNotNull('kommen_at')
                    ->get(['id', 'person_id', 'bezug_id']) as $z) {
                    if (($personen[(int) $z->bezug_id] ?? null) !== (int) $z->person_id) {
                        continue; // Rest einer anderen Person an der Zeile
                    }
                    if ((int) $z->bezug_id !== (int) $a->id && (int) $z->person_id === $bezug->personId) {
                        return; // dieselbe Person ist ueber eine zweite Schicht schon gezaehlt
                    }
                    $da[(int) $z->person_id] = true;
                }
                $rang = count($da);
                if ($rang <= $bedarf) {
                    return;
                }
                // Schon so viele vorgemerkt, wie ueber dem Bedarf da sind (gleichzeitiges Einchecken, oder ein
                // anderer ist wieder gegangen): diese Person fuellt den Bedarf auf.
                $vorgemerkt = RecZeitUeberhang::query()->whereIn('rec_dispo_assignment_id', array_keys($personen))->count();
                if ($vorgemerkt >= $rang - $bedarf) {
                    return;
                }

                RecZeitUeberhang::create([
                    'team_id'                 => $team,
                    'rec_dispo_assignment_id' => (int) $a->id,
                    'rec_employee_id'         => $bezug->personId,
                    'rec_dispo_event_id'      => (int) $a->rec_dispo_event_id,
                    'tag'                     => $bezug->tag,
                    'taetigkeit'              => mb_substr($taetigkeit, 0, 190),
                    'bedarf'                  => min($bedarf, 65535),
                    'rang'                    => min($rang, 65535),
                ]);
                $this->verlauf($e, null, self::rangText($rang, $bedarf), new ZeitAkteur('system', null, 'System'));
            });
        } catch (\Throwable $t) {
            try {
                Log::warning('Dispo Ueberhang: Abgleich fehlgeschlagen', ['assignment' => (int) $a->id, 'fehler' => $t->getMessage()]);
            } catch (\Throwable) {
                // auch ohne Protokoll: das Stempeln steht
            }
        }
    }

    /**
     * ZAS-Import: dieselbe Person wechselt an der Zeile die Anstellung (RG ↔ MA) — die Vormerkung zieht
     * mit dem Zeiteintrag mit, sonst ginge ein entschiedener Rabatt still verloren (Review 14.12.2026).
     * Ohne Tabelle nichts; Fehler wirft der Aufrufer-Riegel (DispoPersonenwechsel::zeitFehler) weiter oder protokolliert.
     */
    public static function personUmschreiben(int $assignmentId, int $vonEmployeeId, int $nachEmployeeId): void
    {
        if (!self::tabelleDa()) {
            return;
        }
        RecZeitUeberhang::query()
            ->where('rec_dispo_assignment_id', $assignmentId)
            ->where('rec_employee_id', $vonEmployeeId)
            ->update(['rec_employee_id' => $nachEmployeeId]);
    }

    /**
     * ZAS-Import: eine ANDERE Person uebernimmt die Zeile — Zeiteintrag und Vormerkung der alten Person
     * ziehen auf die Ablage-Zeile (~altN) um; dort geht der Eintrag samt Rabatt weiter an ZAS.
     */
    public static function umhaengen(int $liveId, int $ablageId, int $employeeId): void
    {
        if (!self::tabelleDa()) {
            return;
        }
        RecZeitUeberhang::query()
            ->where('rec_dispo_assignment_id', $liveId)
            ->where('rec_employee_id', $employeeId)
            ->update(['rec_dispo_assignment_id' => $ablageId]);
    }

    /** Gibt es die Tabelle schon (Deploy vor migrate)? */
    private static function tabelleDa(): bool
    {
        $modell = new RecZeitUeberhang();

        return $modell->getConnection()->getSchemaBuilder()->hasTable($modell->getTable());
    }

    /** Vormerkung der Person, die AKTUELL an der Einbuchung haengt; null bei Schalter aus. */
    public function fuer(RecDispoAssignment $a): ?RecZeitUeberhang
    {
        if (!$this->aktiv() || empty($a->rec_employee_id)) {
            return null;
        }

        return RecZeitUeberhang::query()
            ->where('rec_dispo_assignment_id', (int) $a->id)
            ->where('rec_employee_id', (int) $a->rec_employee_id)
            ->first();
    }

    /**
     * Vormerkungen der Veranstaltung nach Einbuchungs-ID (nur die der aktuell eingebuchten
     * Person). Leer ohne Abfrage bei Schalter aus.
     *
     * @return array<int, RecZeitUeberhang>
     */
    public function fuerEvent(int $eventId): array
    {
        if (!$this->aktiv()) {
            return [];
        }
        $zeilen = RecZeitUeberhang::query()->where('rec_dispo_event_id', $eventId)->get();
        if ($zeilen->isEmpty()) {
            return [];
        }
        $personen = RecDispoAssignment::query()
            ->whereIn('id', $zeilen->pluck('rec_dispo_assignment_id')->all())
            ->pluck('rec_employee_id', 'id');
        $aus = [];
        foreach ($zeilen as $u) {
            if ((int) ($personen[(int) $u->rec_dispo_assignment_id] ?? 0) === (int) $u->rec_employee_id) {
                $aus[(int) $u->rec_dispo_assignment_id] = $u;
            }
        }

        return $aus;
    }

    /** Muss vor „Erledigt“ noch entschieden werden? Bei Schalter aus nie. */
    public function offen(RecDispoAssignment $a): bool
    {
        return $this->fuer($a)?->offen() ?? false;
    }

    /**
     * Daten fuers Fenster „Zeit“; null ohne Vormerkung.
     *
     * @return array{rang:int,bedarf:int,taetigkeit:string,entscheidung:?string,freigeber:string,text:?string,von:string,am:string,bis:string}|null
     */
    public function fenster(RecDispoAssignment $a): ?array
    {
        $u = $this->fuer($a);
        if ($u === null) {
            return null;
        }
        $bis = '';
        if ($u->entscheidung === RecZeitUeberhang::KUNDE_ZAHLT_NICHT) {
            $bezug = DispoZeitBezug::fuer($a, $this->teamId());
            $e = $bezug === null ? null : ZeitEintrag::finde($bezug->personTyp, $bezug->personId, $bezug->bezugTyp, $bezug->bezugId);
            if ($e?->kommen_at !== null) {
                $bis = ZeitAnzeige::uhrzeit(\Carbon\CarbonImmutable::instance($e->kommen_at)->addHours(self::STUNDEN_OHNE_KUNDE));
            }
        }

        return [
            'rang'         => (int) $u->rang,
            'bedarf'       => (int) $u->bedarf,
            'taetigkeit'   => (string) $u->taetigkeit,
            'entscheidung' => $u->entscheidung,
            'freigeber'    => (string) ($u->freigeber_name ?? ''),
            'text'         => self::text($u),
            'von'          => (string) ($u->entschieden_von ?? ''),
            'am'           => ZeitAnzeige::ortszeit($u->entschieden_at)?->format('d.m. H:i') ?? '',
            'bis'          => $bis,
        ];
    }

    /**
     * Entscheidung des Teamleiters. Aendern geht, solange die Zeit nicht erledigt ist;
     * jede Aenderung steht im Verlauf.
     *
     * ok | unveraendert | ungueltig | gesperrt | keiner | aus
     */
    public function entscheiden(RecDispoAssignment $a, ZeitAkteur $akteur, string $entscheidung, string $freigeber = ''): string
    {
        if (!$this->aktiv()) {
            return 'aus';
        }
        if (!in_array($entscheidung, [RecZeitUeberhang::KUNDE_ZAHLT, RecZeitUeberhang::KUNDE_ZAHLT_NICHT], true)) {
            return 'ungueltig';
        }
        $name = null;
        if ($entscheidung === RecZeitUeberhang::KUNDE_ZAHLT) {
            $name = trim((string) preg_replace('/\s+/u', ' ', (string) preg_replace('/[\p{C}\p{Zl}\p{Zp}]+/u', ' ', $freigeber)));
            if (mb_strlen($name) < 2 || mb_strlen($name) > 120) {
                return 'ungueltig';
            }
        }
        $bezug = DispoZeitBezug::fuer($a, $this->teamId());
        if ($bezug === null) {
            return 'keiner';
        }
        $roh = ZeitEintrag::finde($bezug->personTyp, $bezug->personId, $bezug->bezugTyp, $bezug->bezugId);
        if ($roh === null) {
            return 'keiner';
        }

        return $roh->getConnection()->transaction(function () use ($a, $akteur, $entscheidung, $name, $roh, $bezug) {
            // Gesperrt gelesen: „Erledigt“ und der ZAS-Abruf schreiben dieselbe Zeile.
            $e = ZeitEintrag::query()->whereKey($roh->getKey())->lockForUpdate()->first();
            if ($e === null) {
                return 'keiner';
            }
            if ($e->istGesperrt()) {
                return 'gesperrt';
            }
            $u = RecZeitUeberhang::query()
                ->where('rec_dispo_assignment_id', (int) $a->id)
                ->where('rec_employee_id', $bezug->personId)
                ->lockForUpdate()->first();
            if ($u === null) {
                return 'keiner';
            }
            if ($u->entscheidung === $entscheidung && (string) ($u->freigeber_name ?? '') === (string) ($name ?? '')) {
                return 'unveraendert';
            }
            $alt = self::text($u);
            $u->entscheidung = $entscheidung;
            $u->freigeber_name = $name;
            $u->entschieden_von = mb_substr($akteur->name, 0, 255);
            $u->entschieden_at = now();
            $u->save();
            $this->verlauf($e, $alt, self::text($u), $akteur);

            return 'ok';
        });
    }

    /**
     * Fuer die Zeiten-Datei an ZAS: Einbuchungs-ID => Mitarbeiter-ID derer, die der Kunde
     * nicht zahlt. Gilt unabhaengig vom Schalter — eine getroffene Entscheidung geht raus.
     * Ohne die Tabelle (Deploy vor migrate) leer; jeder andere Fehler bricht den Abruf ab,
     * damit kein Rabatt still verloren geht (die Zeile geht nur einmal an ZAS).
     *
     * @param list<int> $assignmentIds
     * @return array<int, int>
     */
    public function ohneKunde(array $assignmentIds): array
    {
        if ($assignmentIds === []) {
            return [];
        }
        if (!self::tabelleDa()) {
            return [];
        }

        return RecZeitUeberhang::query()
            ->whereIn('rec_dispo_assignment_id', $assignmentIds)
            ->where('entscheidung', RecZeitUeberhang::KUNDE_ZAHLT_NICHT)
            ->pluck('rec_employee_id', 'rec_dispo_assignment_id')
            ->map(fn ($id) => (int) $id)->all();
    }

    public static function rangText(int $rang, int $bedarf): string
    {
        return 'als ' . $rang . '. eingecheckt, benötigt ' . $bedarf;
    }

    /** Entscheidung als Text fuer Fenster und Verlauf; null solange offen. */
    public static function text(RecZeitUeberhang $u): ?string
    {
        return match ($u->entscheidung) {
            RecZeitUeberhang::KUNDE_ZAHLT => 'Kunde zahlt (Freigabe: ' . ($u->freigeber_name ?? '') . ')',
            RecZeitUeberhang::KUNDE_ZAHLT_NICHT => self::TEXT_ZAHLT_NICHT,
            default => null,
        };
    }

    private function verlauf(ZeitEintrag $e, ?string $alt, ?string $neu, ZeitAkteur $akteur): void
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
            'grund'               => null,
        ]);
    }

    private function teamId(): ?int
    {
        $t = $this->schalter->teamId();

        return $t > 0 ? $t : null;
    }
}
