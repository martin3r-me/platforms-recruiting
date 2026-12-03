<?php

namespace Platform\Recruiting\Services;

use Illuminate\Support\Facades\DB;
use Platform\Recruiting\Models\RecEmployee;

/**
 * Welche IfSG-Belehrung gilt fuer den MENSCHEN? (Clara 03.12.2026: in ZAS ist
 * sie zwischen RG- und MA-Akte verknuepft.)
 *
 * Die Belehrung steht bei uns an zwei Stellen: als gepflegtes Feld je Akte
 * (HR oder ZAS-Lieferung) und als unterschriebener IfSG-Vertrag der Bewerbung
 * (gilt zwei Jahre). Bis 03.12.2026 rechnete der ZAS-Export je Akte "Feld,
 * sonst Vertrag dieser Akte". Zwei Fehler daraus:
 *  - die Schwester-Akte schickte einen aelteren oder leeren Stand an ZAS, und
 *    ZAS ueberschrieb damit die andere Akte (wie Fall Konde);
 *  - ein altes Feld verdeckte eine spaeter unterschriebene Belehrung.
 *
 * Deshalb wird hier NICHTS zwischen den Akten kopiert (ein kopiertes Datum
 * wuerde den Vertrags-Rueckfall der Zielakte dauerhaft verdecken, Review
 * 03.12.). Stattdessen: aus allen Akten des Menschen und ihren Vertraegen
 * gewinnt der spaeteste Stand — Regel wie bei den Nachweis-Daten (Markus
 * 02.12.: "neuesten Eintrag uebernehmen"). Export und Hinweis in der Akte
 * lesen nur hier.
 */
final class IfsgBelehrungsStand
{
    public const FELD = 'feld';
    public const VERTRAG = 'vertrag';

    /** Die Belehrung gilt zwei Jahre (IfSG § 43, Folgebelehrung). */
    public const JAHRE = 2;

    /**
     * Reine Auswahl, ohne Datenbank. Es gewinnt der Kandidat mit dem
     * spaetesten Ende; fehlt "gueltig bis", zaehlt "belehrt am" + 2 Jahre nur
     * fuer den VERGLEICH (ausgegeben wird nichts Erfundenes). Bei Gleichstand
     * bleibt die Reihenfolge der Eingabe (eigene Akte zuerst, Feld vor
     * Vertrag). Fehlt dem Sieger eine der beiden Angaben, kommt sie nur aus
     * derselben Akte ("Feld, sonst Vertrag", je Spalte einzeln — wie bisher),
     * nie aus einer anderen.
     *
     * @param  list<array{am:?string, bis:?string, quelle:string, akte:?int}> $kandidaten
     * @return array{am:?string, bis:?string, quelle:?string, akte:?int}
     */
    public static function waehle(array $kandidaten): array
    {
        $mit = [];
        foreach ($kandidaten as $k) {
            $am = self::tag($k['am'] ?? null);
            $bis = self::tag($k['bis'] ?? null);
            if ($am === null && $bis === null) {
                continue;
            }
            $mit[] = ['am' => $am, 'bis' => $bis, 'quelle' => (string) $k['quelle'], 'akte' => $k['akte'] ?? null,
                'ende' => $bis ?? self::plusJahre($am)];
        }
        if ($mit === []) {
            return ['am' => null, 'bis' => null, 'quelle' => null, 'akte' => null];
        }
        usort($mit, fn (array $a, array $b) => strcmp($b['ende'], $a['ende']));   // stabil seit PHP 8

        $sieger = $mit[0];
        $am = $sieger['am'];
        $bis = $sieger['bis'];
        // Fehlende Angabe nur aus DERSELBEN Akte und nur, wenn es zusammen
        // stimmig bleibt (Ende nicht vor der Belehrung). Sonst bleibt sie
        // leer: ein "gueltig bis" aus der anderen Akte gehoert zu einer
        // anderen Belehrung (Review 03.12.: 01.11.2026 / 01.03.2022).
        foreach (array_slice($mit, 1) as $k) {
            if ($k['akte'] !== $sieger['akte']) {
                continue;
            }
            if ($am === null && $k['am'] !== null && ($bis === null || $k['am'] <= $bis)) {
                $am = $k['am'];
            }
            if ($bis === null && $k['bis'] !== null && ($am === null || $k['bis'] >= $am)) {
                $bis = $k['bis'];
            }
        }

        return ['am' => $am, 'bis' => $bis, 'quelle' => $sieger['quelle'], 'akte' => $sieger['akte']];
    }

    /**
     * Kandidaten der ANDEREN Akten desselben Menschen (Feld und Vertrag je
     * Akte). Die eigene Akte liefert der Aufrufer selbst — der Export hat
     * dafuer einen eigenen, in Tests ersetzbaren Weg.
     *
     * @return list<array{am:?string, bis:?string, quelle:string, akte:?int}>
     */
    public function geschwister(RecEmployee $employee): array
    {
        $zeilen = $this->geschwisterZeilen($employee);
        if ($zeilen->isEmpty()) {
            return [];
        }
        $vertraege = self::vertraegeAm($zeilen->pluck('rec_applicant_id')->filter()->map(fn ($id) => (int) $id)->all());

        $aus = [];
        foreach ($zeilen as $z) {
            $aus[] = ['am' => $z->infection_protection_instructed_at, 'bis' => $z->infection_protection_valid_until,
                'quelle' => self::FELD, 'akte' => (int) $z->id];
            $am = $z->rec_applicant_id !== null ? ($vertraege[(int) $z->rec_applicant_id] ?? null) : null;
            if ($am !== null) {
                $aus[] = self::ausVertrag($am, (int) $z->id);
            }
        }

        return $aus;
    }

    /**
     * Die anderen Akten des Menschen mit ihren Belehrungs-Feldern. Eine
     * Test-Akte liefert nie den Stand eines echten Menschen (und umgekehrt).
     *
     * @return \Illuminate\Support\Collection<int, object>
     */
    public function geschwisterZeilen(RecEmployee $employee): \Illuminate\Support\Collection
    {
        if (!$employee->exists) {
            return collect();
        }
        $ids = array_values(array_filter($this->akten($employee), fn (int $id) => $id !== (int) $employee->id));
        if ($ids === []) {
            return collect();
        }

        return DB::table('rec_employees')->whereIn('id', $ids)
            ->where('is_test', (bool) $employee->getAttribute('is_test'))->orderBy('id')
            ->get(['id', 'personnel_number', 'is_active', 'rec_applicant_id', 'infection_protection_instructed_at', 'infection_protection_valid_until']);
    }

    /** Ende einer Belehrung fuer den VERGLEICH: "gueltig bis", sonst "belehrt am" + 2 Jahre. */
    public static function ende(mixed $am, mixed $bis): ?string
    {
        $bis = self::tag($bis);
        $am = self::tag($am);

        return $bis ?? ($am !== null ? self::plusJahre($am) : null);
    }

    /**
     * Alle Akten des Menschen — von JEDER seiner Akten aus dieselbe Menge.
     *
     * PersonScopeResolver allein reicht dafuer nicht: von einer Akte MIT
     * rec_person_id sieht er nur Akten derselben Person-Zeile, von einer
     * Akte OHNE (ZAS-Neuanlage vor der Paarung) findet er die andere ueber
     * person_key + Telefon. Die eine Akte schickte dann den gemeinsamen
     * Stand, die andere ihren eigenen (Review 03.12.). Hier wird deshalb in
     * beide Richtungen ergaenzt; die Trefferregel (gleicher Schluessel UND
     * gleiche Nummer) bleibt die von PersonProofScope.
     *
     * @return list<int>
     */
    private function akten(RecEmployee $employee): array
    {
        $ids = (new PersonScopeResolver())->forEmployee($employee)['ids'];

        if ($employee->rec_person_id === null) {
            // Ueber den Schluessel gefunden: deren Person-Zeilen ganz dazunehmen.
            $personen = DB::table('rec_employees')->whereIn('id', $ids)->whereNotNull('rec_person_id')
                ->distinct()->pluck('rec_person_id')->all();
            if ($personen !== []) {
                $ids = array_merge($ids, DB::table('rec_employees')->whereIn('rec_person_id', $personen)->pluck('id')->all());
            }
        } else {
            // Akten ohne Person-Zeile, die ueber Schluessel + Nummer zu einer
            // Akte dieser Person gehoeren.
            $mitglieder = DB::table('rec_employees')->whereIn('id', $ids)->get(['id', 'person_key', 'phone']);
            foreach ($mitglieder as $m) {
                $key = trim((string) $m->person_key);
                if ($key === '') {
                    continue;
                }
                $ohne = DB::table('rec_employees')->where('person_key', $key)->whereNull('rec_person_id')
                    ->where('id', '!=', $m->id)->get(['id', 'person_key', 'phone'])
                    ->map(fn ($r) => ['id' => (int) $r->id, 'person_key' => $r->person_key, 'phone' => $r->phone])->all();
                if ($ohne === []) {
                    continue;
                }
                $treffer = \Platform\Recruiting\Support\PersonProofScope::resolve(
                    ['id' => (int) $m->id, 'person_key' => $m->person_key, 'phone' => $m->phone], $ohne,
                )['ids'];
                $ids = array_merge($ids, $treffer);
            }
        }

        $ids = array_values(array_unique(array_map('intval', $ids)));
        sort($ids);

        return $ids;
    }

    /**
     * Stand fuer den Menschen, von dieser Akte aus gesehen.
     *
     * @return array{am:?string, bis:?string, quelle:?string, akte:?int}
     */
    public function fuer(RecEmployee $employee): array
    {
        $eigene = [[
            'am' => $employee->getAttribute('infection_protection_instructed_at'),
            'bis' => $employee->getAttribute('infection_protection_valid_until'),
            'quelle' => self::FELD, 'akte' => $employee->id !== null ? (int) $employee->id : null,
        ]];
        if ($employee->rec_applicant_id) {
            $am = self::vertraegeAm([(int) $employee->rec_applicant_id])[(int) $employee->rec_applicant_id] ?? null;
            if ($am !== null) {
                $eigene[] = self::ausVertrag($am, $employee->id !== null ? (int) $employee->id : null);
            }
        }

        return self::waehle(array_merge($eigene, $this->geschwister($employee)));
    }

    /**
     * Hinweis fuer die HR-Akte: nur wenn fuer den Menschen etwas anderes gilt
     * als in den beiden Feldern DIESER Akte steht (sonst null). Sagt, woher
     * der Stand kommt — sonst sucht HR ein Datum, das in der Akte nicht steht.
     *
     * @param array{am:?string, bis:?string, quelle:?string, akte:?int} $stand
     */
    public static function hinweis(array $stand, RecEmployee $employee): ?string
    {
        if ($stand['am'] === null && $stand['bis'] === null) {
            return null;
        }
        $eigenAm = self::tag($employee->getAttribute('infection_protection_instructed_at'));
        $eigenBis = self::tag($employee->getAttribute('infection_protection_valid_until'));
        if ($stand['am'] === $eigenAm && $stand['bis'] === $eigenBis) {
            return null;
        }

        $eigene = $stand['akte'] !== null && $employee->id !== null && (int) $stand['akte'] === (int) $employee->id;
        if ($eigene) {
            $woher = $stand['quelle'] === self::VERTRAG
                ? 'aus dem unterschriebenen IfSG-Vertrag'
                : 'aus dieser Akte, ergänzt aus dem unterschriebenen IfSG-Vertrag';
        } else {
            $name = $stand['akte'] !== null
                ? (string) (DB::table('rec_employees')->where('id', $stand['akte'])->value('personnel_number') ?: '#' . $stand['akte'])
                : 'der anderen Akte';
            $woher = $stand['quelle'] === self::VERTRAG
                ? "aus dem unterschriebenen IfSG-Vertrag der Akte {$name}"
                : "aus der Akte {$name}";
        }

        $teile = [];
        if ($stand['am'] !== null) {
            $teile[] = 'belehrt am ' . \Carbon\Carbon::parse($stand['am'])->format('d.m.Y');
        }
        if ($stand['bis'] !== null) {
            $teile[] = 'gültig bis ' . \Carbon\Carbon::parse($stand['bis'])->format('d.m.Y');
        }

        return 'Für die Person gilt: ' . implode(', ', $teile) . " ({$woher}). So geht es an ZAS, das spätere Datum gewinnt.";
    }

    /** @return array{am:?string, bis:?string, quelle:string, akte:?int} */
    public static function ausVertrag(mixed $unterschriebenAm, ?int $akte): array
    {
        $am = self::tag($unterschriebenAm);

        return ['am' => $am, 'bis' => $am !== null ? self::plusJahre($am) : null, 'quelle' => self::VERTRAG, 'akte' => $akte];
    }

    /**
     * Juengste Unterschrift des IfSG-Vertrags je Bewerbung.
     *
     * @param  list<int> $bewerberIds
     * @return array<int, string> rec_applicant_id => signed_at
     */
    public static function vertraegeAm(array $bewerberIds): array
    {
        if ($bewerberIds === []) {
            return [];
        }

        return DB::table('rec_contracts')
            ->join('rec_contract_templates', 'rec_contracts.rec_contract_template_id', '=', 'rec_contract_templates.id')
            ->whereIn('rec_contracts.rec_applicant_id', $bewerberIds)
            ->where('rec_contract_templates.code', '=', 'IFSG')
            ->whereNotNull('rec_contracts.signed_at')
            ->groupBy('rec_contracts.rec_applicant_id')
            ->selectRaw('rec_contracts.rec_applicant_id as bewerber, MAX(rec_contracts.signed_at) as am')
            ->pluck('am', 'bewerber')
            ->map(fn ($am) => (string) $am)
            ->all();
    }

    /** Y-m-d oder null; leere und unlesbare Werte zaehlen nicht. */
    public static function tag(mixed $wert): ?string
    {
        if ($wert === null || $wert === '') {
            return null;
        }
        if ($wert instanceof \DateTimeInterface) {
            return $wert->format('Y-m-d');
        }
        $text = substr(trim((string) $wert), 0, 10);

        return preg_match('/^\d{4}-\d{2}-\d{2}$/', $text) === 1 ? $text : null;
    }

    private static function plusJahre(string $tag): string
    {
        // addYears wie der Export bisher (29.02. + 2 Jahre = 01.03.).
        return \Carbon\Carbon::parse($tag)->addYears(self::JAHRE)->format('Y-m-d');
    }
}
