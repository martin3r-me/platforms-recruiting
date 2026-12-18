<?php

namespace Platform\Recruiting\Services;

use Illuminate\Support\Facades\DB;
use Platform\Recruiting\Services\Zas\PersonPairLinker;
use Platform\Recruiting\Support\KrankenkasseReal;
use Platform\Recruiting\Support\PhoneE164;
use Platform\Recruiting\Support\PersonPairing;

/**
 * Zwei Akten desselben Menschen in DERSELBEN Firma zusammenfuehren
 * (Sebastian 18.12.2026, Fall RG12024: eine Akte aus ZAS, eine zweite aus
 * einer spaeteren Bewerbung — beide mit Daten, keine ist "das Ueberbleibsel").
 *
 * Was passiert, in dieser Reihenfolge und in EINER Transaktion:
 *  1. Die Personen-Eintraege werden zusammengelegt. Sieger ist der Eintrag
 *     mit Konto, sonst der einzige mit Handynummer, sonst der Eintrag der
 *     bleibenden Akte. PersonPairLinker::stamp() waehlt dagegen immer die
 *     kleinste Kennung — bei einer neuen Bewerbung mit neuer Nummer gewinnt
 *     dort der ALTE Eintrag, und die aktuelle Nummer bleibt am stillgelegten
 *     Eintrag gesperrt. Deshalb hier die eigene Wahl.
 *  2. Leere Felder der bleibenden Akte werden aus der alten gefuellt. Ein
 *     gefuellter Wert wird NIE ueberschrieben (Widerspruch = nur nennen).
 *  3. Die alte Akte wird stillgelegt (is_active = 0), nicht geloescht.
 *
 * WARUM DAS MIT ZAS SAUBER BLEIBT. Beide Exporte an ZAS nehmen nur aktive
 * Akten (ZasEmployeeInitial-/UpdateExportController). ZAS merkt sich die
 * Kennung (uuid) der Akte, die wir zuletzt gemeldet haben, und liefert auf
 * genau diese zurueck (Lieferprotokoll RG12024: der Treffer wechselte jedes
 * Mal, nachdem die jeweils andere Akte exportiert worden war). Eine
 * stillgelegte Akte wird nie wieder gemeldet, ZAS bleibt also bei der
 * bleibenden. Deshalb schreibt dieser Dienst per Query-Builder: kein
 * Export-Marker, kein Beobachter — und er loescht einen offenen Marker der
 * alten Akte.
 *
 * GRENZE (Pruef-Lauf 18.12.): "stillgelegt durch Zusammenfuehren" ist in den
 * Daten nicht von "ausgeschieden" zu unterscheiden. Aktiviert HR die alte
 * Akte wieder, setzt der Beobachter einen Marker (is_active ist
 * exportrelevant) und sie geht mit derselben Nummer und anderer uuid an ZAS
 * — genau der Wechsel, den das Zusammenfuehren beenden soll. Der Befehl
 * warnt deshalb ausdruecklich davor; technisch verhindern kann er es nicht.
 * Ebenso: die bleibende Akte muss die sein, auf die ZAS zeigt.
 *
 * WAS BEWUSST NICHT PASSIERT: HR-Daten (rec_employee_hr_data), Dateien und
 * alles, was an der alten Akte haengt (Vertraege, Nachweise, Einsaetze),
 * werden nur GENANNT, nicht umgehaengt. Die alte Akte bleibt am selben
 * Personen-Eintrag, ihr Anhang bleibt also fuer den Menschen erreichbar.
 *
 * Die Ausgabe nennt nur Kennungen, Feldnamen und Zahlen — keine Namen, keine
 * Nummern, keine Inhalte (sie wird in Tickets und Chats kopiert).
 */
final class AktenZusammenfuehrung
{
    /** Spalten, die zur Akte selbst gehoeren und nie uebertragen werden. */
    public const NIE_UEBERTRAGEN = [
        'id', 'uuid', 'team_id', 'rec_applicant_id', 'rec_position_id', 'rec_person_id', 'person_key',
        'rec_zas_inbound_file_id', 'personnel_number', 'company', 'is_active', 'is_test', 'phone',
        'created_at', 'updated_at', 'deleted_at', 'created_by_user_id', 'agenda_zugang',
    ];

    /**
     * Felder, die an DIESER Anstellung haengen und deren Wert Folgen hat:
     * nie automatisch fuellen, nur nennen — ein Mensch traegt sie in der
     * Akte ein, dann greifen die Regeln (Lohn, AnstellungsRegeln).
     *  - Eintritt/Austritt: ein uebernommener Austritt beendete die
     *    bleibende Anstellung.
     *  - Steuerklasse, Haupt-/Nebenarbeitgeber: je Gesellschaft geregelt.
     *  - IfSG-Belehrung: eine leere Spalte heisst dort "aus dem
     *    unterschriebenen Vertrag DIESER Akte rechnen" (PersonenFelder) —
     *    ein aelteres Datum aus der alten Akte wuerde das verdecken.
     */
    public const NUR_NENNEN = [
        'employed_since', 'employment_ended_at', 'zuschlag_manuell',
        // = PersonenFelder::JE_GESELLSCHAFT. Die "Krankenkasse" ist die
        // Meldestelle der Anstellung (Minijob = Knappschaft), nicht die des
        // Menschen.
        'tax_class', 'is_main_employer', 'other_employer', 'health_insurance',
        'infection_protection_instructed_at', 'infection_protection_valid_until',
    ];

    /** Dasselbe ueber den Anfang des Namens: Portal-Zustand, Marker, Zaehler. */
    public const NIE_UEBERTRAGEN_ANFANG = ['portal_', 'zas_', 'payroll_', 'konto_', 'push_'];

    /** Zeiger auf Dateien: nur nennen (die Datei gehoert zur alten Akte). */
    public const DATEI_ENDE = '_file_id';

    /**
     * @return array{
     *   fehler: ?string, schon_erledigt: bool,
     *   bleibt: int, weg: int, firma: ?string,
     *   person_sieger: ?int, person_verlierer: ?int, person_grund: ?string,
     *   mitgezogen: list<int>, nummer_gesperrt: bool,
     *   gefuellt: list<string>, widerspruch: list<string>, dateien: list<string>, nur_genannt: list<string>,
     *   hr_nur_alt: list<string>, anhang: array<string,int>, anhang_person: array<string,int>,
     *   andere_nummer: list<int>, weitere_akten: list<int>,
     * }
     */
    public function laufe(int $bleibtId, int $wegId, bool $schreiben): array
    {
        $b = [
            'fehler' => null, 'schon_erledigt' => false,
            'bleibt' => $bleibtId, 'weg' => $wegId, 'firma' => null,
            'person_sieger' => null, 'person_verlierer' => null, 'person_grund' => null,
            'mitgezogen' => [], 'nummer_gesperrt' => false,
            'gefuellt' => [], 'widerspruch' => [], 'dateien' => [], 'nur_genannt' => [],
            'hr_nur_alt' => [], 'anhang' => [], 'anhang_person' => [],
            'andere_nummer' => [], 'weitere_akten' => [],
        ];

        if ($bleibtId === $wegId) {
            return ['fehler' => 'Beide Angaben nennen dieselbe Akte.'] + $b;
        }
        $bleibt = DB::table('rec_employees')->where('id', $bleibtId)->first();
        $weg = DB::table('rec_employees')->where('id', $wegId)->first();
        if ($bleibt === null || $weg === null) {
            return ['fehler' => 'Akte ' . ($bleibt === null ? $bleibtId : $wegId) . ' gibt es nicht.'] + $b;
        }
        $b['firma'] = $bleibt->company ?? null;

        if ((bool) ($bleibt->is_test ?? false) || (bool) ($weg->is_test ?? false)) {
            return ['fehler' => 'Test-Akten werden nicht zusammengefuehrt.'] + $b;
        }
        if ((string) ($bleibt->team_id ?? '') !== (string) ($weg->team_id ?? '')) {
            return ['fehler' => 'Die Akten stehen in verschiedenen Teams.'] + $b;
        }
        $firmaB = trim((string) ($bleibt->company ?? ''));
        if ($firmaB === '' || $firmaB !== trim((string) ($weg->company ?? ''))) {
            return ['fehler' => 'Die Akten gehoeren nicht zur selben Firma (oder die Firma fehlt). '
                . 'RG und MA desselben Menschen sind ein Paar, kein Doppel — dafuer ist recruiting:person-pair-audit da.'] + $b;
        }
        $nummer = trim((string) ($bleibt->personnel_number ?? ''));
        if ($nummer === '' || $nummer !== trim((string) ($weg->personnel_number ?? ''))) {
            return ['fehler' => 'Die beiden Akten tragen nicht dieselbe Personalnummer (oder sie fehlt). Dann kennt ZAS '
                . 'die bleibende Akte nicht unter der Nummer der alten: Lieferungen und Einsaetze landeten in der stillgelegten.'] + $b;
        }
        if (!PersonPairing::isExactMatch(
            ['first_name' => $bleibt->first_name, 'last_name' => $bleibt->last_name, 'birth_date' => substr((string) ($bleibt->birth_date ?? ''), 0, 10)],
            ['first_name' => $weg->first_name, 'last_name' => $weg->last_name, 'birth_date' => substr((string) ($weg->birth_date ?? ''), 0, 10)],
        )) {
            return ['fehler' => 'Name und Geburtsdatum der beiden Akten stimmen nicht genau ueberein — '
                . 'ob das derselbe Mensch ist, muss erst in den Akten geklaert werden.'] + $b;
        }
        if (!(bool) $bleibt->is_active) {
            return ['fehler' => 'Die Akte, die bleiben soll, ist inaktiv.'] + $b;
        }

        // ---- Personen-Eintraege ---------------------------------------
        $pB = $bleibt->rec_person_id !== null ? (int) $bleibt->rec_person_id : null;
        $pW = $weg->rec_person_id !== null ? (int) $weg->rec_person_id : null;
        if ($pB === null || $pW === null) {
            return ['fehler' => 'Akte ' . ($pB === null ? $bleibtId : $wegId) . ' hat keinen Personen-Eintrag. '
                . 'Erst recruiting:personen-anlegen laufen lassen, dann zusammenfuehren.'] + $b;
        }
        $zeilen = DB::table('rec_persons')->whereIn('id', [$pB, $pW])
            ->get(['id', 'phone', 'password_hash', 'merged_into_person_id'])->keyBy('id');
        if (!isset($zeilen[$pB], $zeilen[$pW])) {
            return ['fehler' => 'Ein Personen-Eintrag fehlt in rec_persons.'] + $b;
        }
        foreach ($zeilen as $z) {
            if ($z->merged_into_person_id !== null) {
                return ['fehler' => 'Personen-Eintrag ' . (int) $z->id . ' ist selbst schon stillgelegt — erst diesen Fall klaeren.'] + $b;
            }
        }

        // Alle Akten an beiden Eintraegen muessen derselbe Mensch sein:
        // fuehreZusammen() zieht ALLE Akten des Verlierers um.
        $fremd = [];
        foreach (DB::table('rec_employees')->whereIn('rec_person_id', array_unique([$pB, $pW]))->orderBy('id')
            ->get(['id', 'first_name', 'last_name', 'birth_date']) as $z) {
            if (!PersonPairing::isExactMatch(
                ['first_name' => $bleibt->first_name, 'last_name' => $bleibt->last_name, 'birth_date' => substr((string) ($bleibt->birth_date ?? ''), 0, 10)],
                ['first_name' => $z->first_name, 'last_name' => $z->last_name, 'birth_date' => substr((string) ($z->birth_date ?? ''), 0, 10)],
            )) {
                $fremd[] = (int) $z->id;
            }
        }
        if ($fremd !== []) {
            return ['fehler' => 'An den beteiligten Personen-Eintraegen haengen Akten mit anderem Namen oder Geburtsdatum: '
                . implode(', ', $fremd) . '. Erst klaeren, ob das derselbe Mensch ist.'] + $b;
        }

        $sieger = $pB;
        $verlierer = null;
        $grund = null;
        if ($pB !== $pW) {
            [$zB, $zW] = [$zeilen[$pB], $zeilen[$pW]];
            $kontoB = $zB->password_hash !== null && $zB->password_hash !== '';
            $kontoW = $zW->password_hash !== null && $zW->password_hash !== '';
            if ($kontoB && $kontoW) {
                return ['fehler' => 'Beide Personen-Eintraege haben ein Konto. Eines ginge beim Zusammenlegen verloren — '
                    . 'das entscheidet ein Mensch (HR), nicht dieser Befehl.'] + $b;
            }
            $nrB = trim((string) ($zB->phone ?? '')) !== '';
            $nrW = trim((string) ($zW->phone ?? '')) !== '';
            if ($kontoW) {
                [$sieger, $verlierer, $grund] = [$pW, $pB, 'hat das Konto'];
            } elseif ($kontoB) {
                [$sieger, $verlierer, $grund] = [$pB, $pW, 'hat das Konto'];
            } elseif ($nrW && !$nrB) {
                [$sieger, $verlierer, $grund] = [$pW, $pB, 'hat als einziger eine Handynummer'];
            } else {
                [$sieger, $verlierer, $grund] = [$pB, $pW, $nrB && !$nrW ? 'hat als einziger eine Handynummer' : 'gehoert zur bleibenden Akte'];
            }
            $b['nummer_gesperrt'] = $sieger === $pB ? $nrW : $nrB;
            $b['mitgezogen'] = DB::table('rec_employees')->where('rec_person_id', $verlierer)->orderBy('id')
                ->pluck('id')->map(fn ($i) => (int) $i)->all();
            $b['anhang_person'] = $this->anhang('rec_person_id', $verlierer);
        }
        $b['person_sieger'] = $sieger;
        $b['person_verlierer'] = $verlierer;
        $b['person_grund'] = $grund;

        // ---- Felder ----------------------------------------------------
        $fuellen = [];
        foreach ((array) $weg as $feld => $wertAlt) {
            if (self::istLeer($wertAlt) || !$this->uebertragbar((string) $feld)) {
                continue;
            }
            // Rohkopie umgeht den Speicher-Haken des Modells (RecEmployee::booted).
            if ($feld === 'health_insurance_real' && KrankenkasseReal::istKnappschaft($wertAlt)) {
                continue;
            }
            $wertNeu = $bleibt->{$feld} ?? null;
            if (str_ends_with((string) $feld, self::DATEI_ENDE)) {
                if (self::istLeer($wertNeu)) {
                    $b['dateien'][] = (string) $feld;
                }
                continue;
            }
            if (in_array((string) $feld, self::NUR_NENNEN, true)) {
                if (self::istLeer($wertNeu)) {
                    $b['nur_genannt'][] = (string) $feld;
                }
                continue;
            }
            if (self::istLeer($wertNeu)) {
                $fuellen[(string) $feld] = $wertAlt;
            } elseif (AktenVerlauf::text($wertNeu) !== AktenVerlauf::text($wertAlt)) {
                $b['widerspruch'][] = (string) $feld;
            }
        }
        $b['gefuellt'] = array_keys($fuellen);

        // ---- HR-Daten und Anhang: nur nennen ---------------------------
        $hrAlt = (array) (DB::table('rec_employee_hr_data')->where('rec_employee_id', $wegId)->first() ?? []);
        $hrNeu = (array) (DB::table('rec_employee_hr_data')->where('rec_employee_id', $bleibtId)->first() ?? []);
        foreach ($hrAlt as $feld => $wert) {
            if (in_array($feld, ['id', 'uuid', 'rec_employee_id', 'team_id', 'created_at', 'updated_at'], true)) {
                continue;
            }
            if (!self::istLeer($wert) && self::istLeer($hrNeu[$feld] ?? null)) {
                $b['hr_nur_alt'][] = (string) $feld;
            }
        }
        $b['anhang'] = $this->anhang('rec_employee_id', $wegId);

        $stillZuLegen = (bool) $weg->is_active || $weg->zas_changed_at !== null;
        $b['schon_erledigt'] = $verlierer === null && $fuellen === [] && !$stillZuLegen;

        if ($schreiben && !$b['schon_erledigt']) {
            DB::transaction(function () use ($bleibtId, $wegId, $weg, $sieger, $verlierer, $fuellen, $b) {
                $hinB = 'zusammengefuehrt: aus Akte #' . $wegId;
                $hinW = 'zusammengefuehrt: in Akte #' . $bleibtId;
                $hinP = 'Personen-Eintraege zusammengelegt (Akten #' . $bleibtId . ' und #' . $wegId . ')';

                if ($verlierer !== null) {
                    PersonLinker::fuehreZusammen($sieger, $verlierer);
                    foreach ($b['mitgezogen'] as $id) {
                        AktenVerlauf::schreibe($id, ['rec_person_id' => ['old' => $verlierer, 'new' => $sieger]], AktenVerlauf::ABGLEICH, $id === $wegId ? $hinW : ($id === $bleibtId ? $hinB : $hinP));
                    }
                }

                // Gemeinsamer Marker fuer alle Akten des Eintrags (ohne
                // Bewerbung zu vererben): Zweig 2 des PersonScopeResolver und
                // die Entdoppler lesen ihn noch.
                $alle = DB::table('rec_employees')->where('rec_person_id', $sieger)->pluck('id')->map(fn ($i) => (int) $i)->all();
                PersonPairLinker::stamp($alle, null);

                if ($fuellen !== []) {
                    // Unter Sperre neu lesen: was HR seit dem Lesen oben
                    // eingetragen hat, wird nicht ueberschrieben.
                    $jetzt = (array) DB::table('rec_employees')->where('id', $bleibtId)->lockForUpdate()->first(array_keys($fuellen));
                    $fuellen = array_filter($fuellen, fn ($feld) => self::istLeer($jetzt[$feld] ?? null), ARRAY_FILTER_USE_KEY);
                }
                if ($fuellen !== []) {
                    DB::table('rec_employees')->where('id', $bleibtId)->update($fuellen);
                    $aenderungen = [];
                    foreach ($fuellen as $feld => $wert) {
                        $aenderungen[$feld] = ['old' => null, 'new' => $wert];
                    }
                    AktenVerlauf::schreibe($bleibtId, $aenderungen, AktenVerlauf::ABGLEICH, $hinB);
                }

                DB::table('rec_employees')->where('id', $wegId)->update(['is_active' => 0, 'zas_changed_at' => null]);
                if ((bool) $weg->is_active) {
                    AktenVerlauf::schreibe($wegId, ['is_active' => ['old' => true, 'new' => false]], AktenVerlauf::ABGLEICH, $hinW);
                }
            });
        }

        // ---- Hinweise fuer den Menschen (Stand nach dem Lauf bzw. wie er waere).
        // Reine Auskunft: scheitert sie, bleibt das Ergebnis des Laufs gueltig
        // (sonst meldete der Befehl nach dem Schreiben "nichts geschrieben").
        try {
            $ids = array_values(array_unique(array_merge(
                DB::table('rec_employees')->where('rec_person_id', $sieger)->pluck('id')->map(fn ($i) => (int) $i)->all(),
                $b['mitgezogen'],
                [$bleibtId, $wegId],
            )));
            $nummer = PhoneE164::normalize((string) DB::table('rec_persons')->where('id', $sieger)->value('phone'));
            foreach (DB::table('rec_employees')->whereIn('id', $ids)->orderBy('id')->get(['id', 'phone', 'is_active']) as $z) {
                if ((int) $z->id !== $bleibtId && (int) $z->id !== $wegId) {
                    $b['weitere_akten'][] = (int) $z->id;
                }
                if ((int) $z->id !== $wegId && (bool) $z->is_active && PhoneE164::normalize((string) $z->phone) !== $nummer) {
                    $b['andere_nummer'][] = (int) $z->id;
                }
            }
        } catch (\Throwable) {
        }

        return $b;
    }

    private function uebertragbar(string $feld): bool
    {
        if (in_array($feld, self::NIE_UEBERTRAGEN, true)) {
            return false;
        }
        foreach (self::NIE_UEBERTRAGEN_ANFANG as $anfang) {
            if (str_starts_with($feld, $anfang)) {
                return false;
            }
        }

        return true;
    }

    /** Leer = NULL, nur Leerzeichen oder eine leere Liste ('[]'). Eine 0 ist ein Wert (ein "nein"). */
    public static function istLeer(mixed $wert): bool
    {
        return $wert === null || (is_string($wert) && in_array(trim($wert), ['', '[]', '{}'], true));
    }

    /**
     * Alles, was ueber die Spalte an der alten Akte bzw. am stillgelegten
     * Personen-Eintrag haengt — nur gezaehlt.
     *
     * @return array<string,int>
     */
    private function anhang(string $spalte, int $id): array
    {
        $treffer = [];
        try {
            $schema = DB::getSchemaBuilder();
            foreach ($schema->getTables() as $t) {
                $name = (string) ($t['name'] ?? '');
                if ($name === '' || in_array($name, ['rec_employees', 'rec_employee_field_changes', 'rec_employee_hr_data'], true)) {
                    continue;
                }
                if (!$schema->hasColumn($name, $spalte)) {
                    continue;
                }
                $n = DB::table($name)->where($spalte, $id)->count();
                if ($n > 0) {
                    $treffer[$name] = $n;
                }
            }
        } catch (\Throwable) {
            // Die Zaehlung ist Auskunft, kein Schritt: scheitert sie, laeuft der Rest.
        }
        ksort($treffer);

        return $treffer;
    }
}
