<?php

namespace Platform\Recruiting\Services;

use Illuminate\Support\Facades\DB;
use Platform\Recruiting\Services\Zas\PersonPairLinker;
use Platform\Recruiting\Support\PersonPairing;
use Platform\Recruiting\Support\PhoneE164;

/**
 * Die Akten EINES Menschen haengen an zwei oder mehr Personen-Eintraegen
 * (Sebastian 18.12.2026: 13 solche Menschen auf Prod, meist weil ZAS sie
 * unter einer zweiten Personalnummer noch einmal geliefert hat — die neue
 * Akte bekam einen Eintrag OHNE Nummer, weil die Nummer schon am ersten
 * lag). Im Konto saehe der Mensch nur die Akten EINES Eintrags, bei den
 * meisten ausgerechnet die ohne laufende Einsaetze.
 *
 * Dieser Dienst legt NUR die Eintraege zusammen. An den Akten aendert sich
 * nichts: kein Feld, kein Stilllegen, kein Export-Marker. Welche von zwei
 * Akten derselben Firma die gueltige ist, entscheidet er nicht — er nennt
 * sie nur (dafuer: AktenZusammenfuehrung bei gleicher Personalnummer, sonst
 * HR/ZAS).
 *
 * Abgrenzung zu recruiting:person-pair-audit --pair (PersonPairLinker::stamp):
 * dort gewinnt immer die kleinste Personen-Kennung, es gibt keinen Probelauf,
 * keine Pruefung auf denselben Menschen und keinen Akten-Verlauf. Hier:
 *  - Sieger ist der Eintrag mit Konto; sonst der EINZIGE mit Handynummer;
 *    haben mehrere eine Nummer, muss ein Mensch entscheiden (--nummer-von);
 *    hat keiner eine, der mit der kleinsten Kennung (wiederholbar).
 *  - ALLE Akten an allen beteiligten Eintraegen muessen in Name und
 *    Geburtsdatum genau uebereinstimmen (fuehreZusammen() zieht alle um).
 *  - Die Nummer eines stillgelegten Eintrags bleibt dort gesperrt (Canvas
 *    1793) — das wird gesagt, nicht geheilt.
 *
 * Die Ausgabe nennt nur Kennungen, Tabellennamen und Zahlen.
 */
final class PersonenZusammenlegung
{
    /**
     * @param  list<int> $aktenIds
     * @return array{
     *   fehler: ?string, schon_erledigt: bool,
     *   sieger: ?int, grund: ?string, verlierer: list<int>,
     *   mitgezogen: array<int,int>, nummer_gesperrt: list<int>,
     *   akten: list<int>, doppelt: array<string,list<int>>,
     *   andere_nummer: list<int>, anhang: array<string,int>,
     * }
     */
    public function laufe(array $aktenIds, ?int $nummerVon, bool $schreiben): array
    {
        $b = [
            'fehler' => null, 'schon_erledigt' => false,
            'sieger' => null, 'grund' => null, 'verlierer' => [],
            'mitgezogen' => [], 'nummer_gesperrt' => [],
            'akten' => [], 'doppelt' => [], 'andere_nummer' => [], 'anhang' => [],
        ];

        $aktenIds = array_values(array_unique(array_map('intval', $aktenIds)));
        if (count($aktenIds) < 2) {
            return ['fehler' => 'Es braucht mindestens zwei verschiedene Akten.'] + $b;
        }
        $genannt = DB::table('rec_employees')->whereIn('id', $aktenIds)->orderBy('id')
            ->get(['id', 'team_id', 'is_test', 'rec_person_id', 'first_name', 'last_name', 'birth_date']);
        $fehlt = array_values(array_diff($aktenIds, $genannt->pluck('id')->map(fn ($i) => (int) $i)->all()));
        if ($fehlt !== []) {
            return ['fehler' => 'Diese Akten gibt es nicht: ' . implode(', ', $fehlt) . '.'] + $b;
        }
        if ($genannt->contains(fn ($z) => (bool) $z->is_test)) {
            return ['fehler' => 'Test-Akten werden nicht zusammengelegt.'] + $b;
        }
        if ($genannt->pluck('team_id')->map(fn ($t) => (string) $t)->unique()->count() > 1) {
            return ['fehler' => 'Die Akten stehen in verschiedenen Teams.'] + $b;
        }
        $ohne = $genannt->filter(fn ($z) => $z->rec_person_id === null)->pluck('id')->map(fn ($i) => (int) $i)->all();
        if ($ohne !== []) {
            return ['fehler' => 'Ohne Personen-Eintrag: ' . implode(', ', $ohne) . '. Erst recruiting:personen-anlegen laufen lassen.'] + $b;
        }
        if ($nummerVon !== null && !in_array($nummerVon, $aktenIds, true)) {
            return ['fehler' => '--nummer-von muss eine der genannten Akten sein.'] + $b;
        }

        $personIds = $genannt->pluck('rec_person_id')->map(fn ($i) => (int) $i)->unique()->sort()->values()->all();
        $personen = DB::table('rec_persons')->whereIn('id', $personIds)->orderBy('id')
            ->get(['id', 'team_id', 'phone', 'password_hash', 'merged_into_person_id'])->keyBy('id');
        if ($personen->count() !== count($personIds)) {
            return ['fehler' => 'Ein Personen-Eintrag fehlt in rec_persons.'] + $b;
        }
        foreach ($personen as $p) {
            if ($p->merged_into_person_id !== null) {
                return ['fehler' => 'Personen-Eintrag ' . (int) $p->id . ' ist selbst schon stillgelegt — erst diesen Fall klaeren.'] + $b;
            }
        }

        // Alle Akten an allen beteiligten Eintraegen: derselbe Mensch?
        $alle = DB::table('rec_employees')->whereIn('rec_person_id', $personIds)->orderBy('id')
            ->get(['id', 'company', 'phone', 'is_active', 'is_test', 'rec_person_id', 'first_name', 'last_name', 'birth_date']);
        $erste = $genannt->first();
        $muster = ['first_name' => $erste->first_name, 'last_name' => $erste->last_name, 'birth_date' => substr((string) ($erste->birth_date ?? ''), 0, 10)];
        $fremd = [];
        foreach ($alle as $z) {
            if (!PersonPairing::isExactMatch($muster, ['first_name' => $z->first_name, 'last_name' => $z->last_name, 'birth_date' => substr((string) ($z->birth_date ?? ''), 0, 10)])) {
                $fremd[] = (int) $z->id;
            }
        }
        if ($fremd !== []) {
            return ['fehler' => 'Name oder Geburtsdatum stimmen nicht genau ueberein (oder das Geburtsdatum fehlt) bei: '
                . implode(', ', $fremd) . '. Erst in den Akten klaeren, ob das derselbe Mensch ist.'] + $b;
        }
        $b['akten'] = $alle->pluck('id')->map(fn ($i) => (int) $i)->all();

        // ---- Sieger ----------------------------------------------------
        $mitKonto = $personen->filter(fn ($p) => $p->password_hash !== null && $p->password_hash !== '')->keys()->map(fn ($i) => (int) $i)->values()->all();
        $mitNummer = $personen->filter(fn ($p) => trim((string) ($p->phone ?? '')) !== '')->keys()->map(fn ($i) => (int) $i)->values()->all();
        $gewuenscht = $nummerVon !== null ? (int) $genannt->firstWhere('id', $nummerVon)->rec_person_id : null;

        if (count($personIds) === 1) {
            $b['sieger'] = $personIds[0];
            $b['schon_erledigt'] = true;
        } elseif (count($mitKonto) > 1) {
            return ['fehler' => 'Mehrere Personen-Eintraege haben ein Konto (' . implode(', ', $mitKonto) . '). Eines ginge verloren — das entscheidet HR, nicht dieser Befehl.'] + $b;
        } elseif (count($mitKonto) === 1) {
            if ($gewuenscht !== null && $gewuenscht !== $mitKonto[0]) {
                return ['fehler' => 'Eintrag ' . $mitKonto[0] . ' hat ein Konto und gewinnt deshalb immer — --nummer-von zeigt auf einen anderen Eintrag. '
                    . 'Die Nummer aendert der Mensch im Portal oder HR im Konto-Kasten.'] + $b;
            }
            [$b['sieger'], $b['grund']] = [$mitKonto[0], 'hat das Konto'];
        } elseif (count($mitNummer) > 1) {
            if ($gewuenscht === null) {
                return ['fehler' => 'Mehrere Personen-Eintraege haben eine Handynummer (' . implode(', ', $mitNummer) . '), keiner ein Konto. '
                    . 'Welche Nummer bleibt, muss ein Mensch entscheiden: --nummer-von=<Akte mit der richtigen Nummer>. Die andere Nummer ist danach gesperrt.'] + $b;
            }
            [$b['sieger'], $b['grund']] = [$gewuenscht, 'von Hand bestimmt (--nummer-von)'];
        } elseif (count($mitNummer) === 1) {
            if ($gewuenscht !== null && $gewuenscht !== $mitNummer[0]) {
                return ['fehler' => '--nummer-von zeigt auf einen Eintrag ohne Handynummer; die einzige Nummer liegt an Eintrag ' . $mitNummer[0] . '.'] + $b;
            }
            [$b['sieger'], $b['grund']] = [$mitNummer[0], 'hat als einziger eine Handynummer'];
        } else {
            [$b['sieger'], $b['grund']] = [$personIds[0], 'kein Eintrag hat Konto oder Nummer — der mit der kleinsten Kennung'];
        }

        $sieger = (int) $b['sieger'];
        $b['verlierer'] = array_values(array_filter($personIds, fn ($p) => $p !== $sieger));
        foreach ($alle as $z) {
            if ((int) $z->rec_person_id !== $sieger) {
                $b['mitgezogen'][(int) $z->id] = (int) $z->rec_person_id;
            }
        }
        $b['nummer_gesperrt'] = array_values(array_intersect($b['verlierer'], $mitNummer));
        foreach ($b['verlierer'] as $v) {
            foreach ($this->anhang($v) as $tabelle => $n) {
                $b['anhang'][$tabelle] = ($b['anhang'][$tabelle] ?? 0) + $n;
            }
        }

        // ---- Hinweise: wie es danach aussieht --------------------------
        $jeFirma = [];
        $nummer = PhoneE164::normalize((string) ($personen[$sieger]->phone ?? ''));
        foreach ($alle as $z) {
            if (!(bool) $z->is_active || (bool) $z->is_test) {
                continue;
            }
            $jeFirma[trim((string) ($z->company ?? '')) ?: '?'][] = (int) $z->id;
            if ($nummer !== null && PhoneE164::normalize((string) $z->phone) !== $nummer) {
                $b['andere_nummer'][] = (int) $z->id;
            }
        }
        ksort($jeFirma);
        $b['doppelt'] = array_filter($jeFirma, fn ($ids) => count($ids) > 1);

        if ($schreiben && !$b['schon_erledigt']) {
            DB::transaction(function () use ($b, $sieger) {
                foreach ($b['verlierer'] as $verlierer) {
                    PersonLinker::fuehreZusammen($sieger, $verlierer);
                }
                $hinweis = 'Personen-Eintraege zusammengelegt (' . implode(', ', $b['verlierer']) . ' in ' . $sieger . ')';
                foreach ($b['mitgezogen'] as $akte => $alt) {
                    AktenVerlauf::schreibe($akte, ['rec_person_id' => ['old' => $alt, 'new' => $sieger]], AktenVerlauf::ABGLEICH, $hinweis);
                }
                // Gemeinsamer Marker, ohne Bewerbung zu vererben (Zweig 2 des
                // PersonScopeResolver und die Entdoppler lesen ihn noch).
                PersonPairLinker::stamp($b['akten'], null);
            });
        }

        return $b;
    }

    /** @return array<string,int> was am stillgelegten Eintrag haengt — nur gezaehlt */
    private function anhang(int $personId): array
    {
        $treffer = [];
        try {
            $schema = DB::getSchemaBuilder();
            foreach ($schema->getTables() as $t) {
                $name = (string) ($t['name'] ?? '');
                if ($name === '' || in_array($name, ['rec_employees', 'rec_employee_field_changes'], true) || !$schema->hasColumn($name, 'rec_person_id')) {
                    continue;
                }
                $n = DB::table($name)->where('rec_person_id', $personId)->count();
                if ($n > 0) {
                    $treffer[$name] = $n;
                }
            }
        } catch (\Throwable) {
            // Auskunft, kein Schritt.
        }
        ksort($treffer);

        return $treffer;
    }
}
