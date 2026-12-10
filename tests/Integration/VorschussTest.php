<?php

namespace Platform\Recruiting\Tests\Integration;

use Carbon\Carbon;
use Illuminate\Container\Container;
use Illuminate\Database\Capsule\Manager as Capsule;
use Platform\Recruiting\Models\RecEmployee;
use Platform\Recruiting\Models\RecVorschuss;
use Platform\Recruiting\Models\RecZeitWaesche;
use Platform\Recruiting\Services\Comms\AkteAmpel;
use Platform\Recruiting\Services\Vorschuss\VorschussDienst;
use Platform\Recruiting\Services\Vorschuss\VorschussEinstellungen;
use Platform\Recruiting\Services\Vorschuss\VorschussRechner;

/**
 * Vorschuss (Markus 11./12.11., Clara 20.11.2026): Grenze aus erledigten Stunden des Monats × Lohn laut ZAS,
 * 80 % bzw. 70 % bei Steuerklasse 6, abzüglich Vorschüsse und Wäsche; Hindernisse; Freigabe.
 */
class VorschussTest extends ZeitTestCase
{
    private object $einst;
    private object $ampel;

    public static function setUpBeforeClass(): void
    {
        parent::setUpBeforeClass();
        $own = dirname(__DIR__, 2);
        foreach ([
            '2026_05_20_000001_create_rec_employees_table',
            '2026_05_22_000001_add_personnel_number_to_rec_employees',
            '2026_10_21_000001_add_is_test_to_rec_employees',
            '2026_08_24_000004_add_portal_lock_to_rec_employees',
            '2026_05_21_000002_create_rec_employee_hr_data_table',
            '2026_05_21_000003_add_full_hr_field_set_to_rec_employees_and_hr_data',
            '2026_10_19_000001_add_zas_lohn_to_hr_data',
            '2026_11_30_000001_create_rec_vorschuss_tables',
            '2026_11_30_000002_create_rec_iban_beobachtungen',
            '2026_12_08_000001_add_selbst_bestaetigt_to_rec_iban_beobachtungen',
        ] as $name) {
            (require "{$own}/database/migrations/{$name}.php")->up();
        }
    }

    protected function setUp(): void
    {
        parent::setUp();
        foreach (['rec_vorschuesse', 'rec_vorschuss_laeufe', 'rec_employee_hr_data', 'rec_employees', 'rec_iban_beobachtungen'] as $t) {
            Capsule::table($t)->delete();
        }
        Carbon::setTestNow('2026-11-20 12:00:00');
        // Log-Attrappe für Hinweise der IBAN-Wache (Meldungen ohne IBAN, nur Masken).
        \Illuminate\Container\Container::getInstance()->instance('log', new class {
            public function __call($m, $a) {}
        });
        \Illuminate\Support\Facades\Facade::clearResolvedInstance('log');
        $this->einst = new class extends VorschussEinstellungen {
            public bool $an = true;
            public bool $ohne = false;
            public function aktiv(): bool { return $this->an; }
            public function ohneFreigabe(): bool { return $this->ohne; }
            public function teamId(): int { return 1101; }
            public function prozent(bool $s6): int { return $s6 ? 70 : 80; }
            public ?string $freigeber = null;
            public function istFreigeber(?string $email): bool { return $this->freigeber !== null && $email === $this->freigeber; }
            public function ganzzahl(string $key, int $standard, int $min, int $max): int { return $standard; }
        };
        $this->ampel = new class extends AkteAmpel {
            public bool $gruen = true;
            public function fuer(\Platform\Recruiting\Models\RecEmployee $employee): array
            {
                return ['gruen' => $this->gruen, 'luecken' => [], 'nachweise' => 0, 'agenda' => null];
            }
        };
    }

    private function rechner(): VorschussRechner
    {
        return new VorschussRechner($this->einst, $this->ampel);
    }

    private function dienst(): VorschussDienst
    {
        return new VorschussDienst($this->einst, $this->rechner());
    }

    private function ma(int $id = 901, string $pnr = 'RG901', ?string $stkl = '1', ?float $grund = 13.90, float $zuschlag = 1.10, bool $kein = false): RecEmployee
    {
        Capsule::table('rec_employees')->insert([
            'id' => $id, 'uuid' => 'u' . $id, 'team_id' => self::TEAM, 'first_name' => 'E', 'last_name' => 'M', 'is_active' => true,
            'personnel_number' => $pnr, 'tax_class' => $stkl, 'iban' => 'DE89370400440532013000', 'created_at' => now(), 'updated_at' => now(),
        ]);
        Capsule::table('rec_employee_hr_data')->insert([
            'uuid' => 'h' . $id, 'team_id' => self::TEAM, 'rec_employee_id' => $id, 'zas_grundlohn' => $grund, 'zas_zuschlag' => $zuschlag, 'kein_vorschuss' => $kein,
            'created_at' => now(), 'updated_at' => now(),
        ]);

        return RecEmployee::query()->findOrFail($id);
    }

    /** Erledigte Schicht: Minuten Arbeitszeit ohne Pause (≤ 6 h, also keine Regelpause). */
    private function schicht(int $person, string $tag, int $minuten, bool $erledigt = true): int
    {
        $a = $this->assignment($this->event(), ['rec_employee_id' => $person, 'datum' => $tag]);
        $kommen = Carbon::parse("{$tag} 10:00:00", 'UTC');
        Capsule::table('rec_zeit_eintraege')->insert([
            'uuid' => uniqid('z', true), 'team_id' => self::TEAM, 'person_typ' => 'rec_employee', 'person_id' => $person,
            'bezug_typ' => 'rec_dispo_assignment', 'bezug_id' => $a->id, 'tag' => $tag,
            'kommen_at' => $kommen, 'gehen_at' => $kommen->copy()->addMinutes($minuten),
            'gesperrt_at' => $erledigt ? $kommen->copy()->addDay() : null, 'gesperrt_grund' => $erledigt ? 'erledigt' : null,
            'created_at' => now(), 'updated_at' => now(),
        ]);

        return (int) $a->id;
    }

    private function lohnAmEinsatz(int $assignmentId, ?float $lohn): void
    {
        Capsule::table('rec_dispo_assignments')->where('id', $assignmentId)
            ->update(['source_meta' => json_encode($lohn === null ? ['verrechnungssatz' => 27.49] : ['verrechnungssatz' => 27.49, 'lohn' => $lohn])]);
    }

    /** Lohn je Einsatz (Olaf 02.12.2026): jede Stunde mit dem Lohn ihres Einsatzes, nie der Verrechnungssatz. */
    public function test_lohn_je_einsatz(): void
    {
        $e = $this->ma(); // Grundlohn 13,90 + 1,10 = 15 €
        $this->lohnAmEinsatz($this->schicht(901, '2026-11-05', 300), 17.0);   // Runner
        $this->lohnAmEinsatz($this->schicht(901, '2026-11-06', 300), 18.0);   // Supervisor

        $r = $this->rechner()->rechne($e, now());
        $this->assertSame(14000, $r['grenzeCent'], '(5 h × 17 € + 5 h × 18 €) × 80 % = 140 € (mit Grundlohn wären es 120 €)');
        $this->assertSame([1750, 1500], [$r['stundenlohnCent'], $r['grundlohnCent']], 'Anzeige: Ø 17,50 €');
    }

    public function test_lohn_je_einsatz_fehlt_dann_grundlohn(): void
    {
        $e = $this->ma();
        $this->lohnAmEinsatz($this->schicht(901, '2026-11-05', 300), null);   // ohne Lohn → 15 €
        $this->lohnAmEinsatz($this->schicht(901, '2026-11-06', 300), 18.0);
        $this->lohnAmEinsatz($this->schicht(901, '2026-11-07', 60), 0.0);     // 0 zählt als fehlend → 15 €

        $r = $this->rechner()->rechne($e, now());
        $this->assertSame(14400, $r['grenzeCent'], '(5 × 15 + 5 × 18 + 1 × 15) × 80 % = 144 €');
    }

    /** Über der Stundengrenze zählen die günstigsten Stunden (Sebastian 02.12.2026). */
    public function test_stundengrenze_nimmt_die_guenstigsten_stunden(): void
    {
        $e = $this->ma();
        $this->lohnAmEinsatz($this->schicht(901, '2026-11-05', 300), 18.0);
        $this->lohnAmEinsatz($this->schicht(901, '2026-11-06', 300), 16.0);
        Capsule::table('rec_employee_hr_data')->where('rec_employee_id', 901)->update(['zas_max_stunden_monat' => 7]);

        $r = $this->rechner()->rechne($e->fresh(), now());
        $this->assertSame([600, 420], [$r['minuten'], $r['gezaehltMinuten']]);
        $this->assertSame(9200, $r['grenzeCent'], '(5 h × 16 € + 2 h × 18 €) × 80 % = 92,80 € → volle Euro 92 € (die teuren zuerst wären 99 €)');
    }

    public function test_regelpause_zaehlt_nicht_mit(): void
    {
        $e = $this->ma();
        $this->schicht(901, '2026-11-05', 600); // 10 h anwesend, 45 Min Pause (über 9 h) → 9:15 h

        $r = $this->rechner()->rechne($e, now());
        $this->assertSame(555, $r['minuten']);
        $this->assertSame(11100, $r['grenzeCent'], '9,25 h × 15 € × 80 % = 111 €');
    }

    public function test_grenze_80_prozent_der_erledigten_stunden_des_monats(): void
    {
        $e = $this->ma();
        $this->schicht(901, '2026-11-05', 300);           // 5 h
        $this->schicht(901, '2026-11-12', 300);           // 5 h
        $this->schicht(901, '2026-11-18', 300, false);    // nicht erledigt: zählt nicht
        $this->schicht(901, '2026-10-30', 300);           // Vormonat: zählt nicht

        $r = $this->rechner()->rechne($e, now());
        $this->assertSame(600, $r['minuten']);
        $this->assertSame(1500, $r['stundenlohnCent'], '13,90 + 1,10');
        $this->assertSame(12000, $r['grenzeCent'], '10 h × 15 € × 80 % = 120 €');
        $this->assertSame(12000, $r['verfuegbarCent']);
    }

    public function test_steuerklasse_6_70_prozent_und_abrunden_auf_volle_euro(): void
    {
        $e = $this->ma(stkl: '6', grund: 13.90, zuschlag: 0.0);
        $this->schicht(901, '2026-11-05', 245);  // 4:05 h × 13,90 = 56,76 € × 70 % = 39,73 → 39 €

        $this->assertSame(3900, $this->rechner()->rechne($e, now())['grenzeCent']);
    }

    public function test_abzug_vorschuesse_und_waesche(): void
    {
        $e = $this->ma();
        $aid = $this->schicht(901, '2026-11-05', 360); // 6 h × 15 € × 80 % = 72 €
        RecVorschuss::create(['rec_employee_id' => 901, 'firma' => 'RG', 'monat' => '2026-11', 'quelle' => 'portal', 'status' => 'bezahlt', 'angefordert_cent' => 3000, 'betrag_cent' => 2000, 'angefordert_von' => 'x']);
        RecVorschuss::create(['rec_employee_id' => 901, 'firma' => 'RG', 'monat' => '2026-11', 'quelle' => 'portal', 'status' => 'abgelehnt', 'angefordert_cent' => 5000, 'angefordert_von' => 'x']);
        RecVorschuss::create(['rec_employee_id' => 901, 'firma' => 'RG', 'monat' => '2026-10', 'quelle' => 'portal', 'status' => 'bezahlt', 'angefordert_cent' => 5000, 'betrag_cent' => 5000, 'angefordert_von' => 'x']);
        RecZeitWaesche::create(['rec_dispo_assignment_id' => $aid, 'rec_employee_id' => 901, 'artikel_key' => 'weste', 'bezeichnung' => 'Weste',
            'preis_cent' => 3000, 'reinigung_lohn_cent' => 0, 'leihe_kunde' => true, 'anzahl' => 1, 'zurueck' => 0, 'ausgegeben_von' => 'TL']);

        $r = $this->rechner()->rechne($e, now());
        $this->assertSame(2000, $r['vorschuesseCent'], 'gekürzter Betrag zählt, abgelehnt und Vormonat nicht');
        $this->assertSame(3000, $r['waescheCent']);
        $this->assertSame(2200, $r['verfuegbarCent'], '72 − 20 − 30');
    }

    public function test_hindernisse(): void
    {
        $this->assertSame('gesperrt', $this->rechner()->hindernis($this->ma(1, 'RG1', kein: true)));
        $this->assertSame('ohne_firma', $this->rechner()->hindernis($this->ma(2, '1234')));
        $this->assertSame('kein_lohn', $this->rechner()->hindernis($this->ma(3, 'MA3', grund: 0.0)));
        $this->ampel->gruen = false;
        $this->assertSame('akte', $this->rechner()->hindernis($this->ma(4, 'RG4')));
        $this->ampel->gruen = true;
        $this->assertNull($this->rechner()->hindernis($this->ma(5, 'MA5')));
        $this->einst->an = false;
        $this->assertSame('aus', $this->rechner()->hindernis($this->ma(6, 'RG6')));
    }

    public function test_anfordern_bis_zur_grenze_und_freigabe(): void
    {
        $e = $this->ma();
        $this->vertraut(901);
        $this->schicht(901, '2026-11-05', 300);
        $this->schicht(901, '2026-11-06', 300); // zusammen 10 h ohne Regelpause → 120 €
        $d = $this->dienst();

        $this->assertSame('zu_hoch', $d->anfordern($e, 12100, now(), 'Erika'));
        $this->assertSame('ungueltig', $d->anfordern($e, 50, now(), 'Erika'), 'unter 1 €');
        $this->assertSame('ok', $d->anfordern($e, 8000, now(), 'Erika'));
        $this->assertSame('zu_hoch', $d->anfordern($e, 5000, now(), 'Erika'), 'angefordert zählt schon mit');
        $this->assertSame('ok', $d->anfordern($e, 4000, now(), 'Erika'));

        $v = RecVorschuss::query()->orderBy('id')->first();
        $this->assertSame([RecVorschuss::ANGEFORDERT, 'RG', '2026-11', null], [$v->status, $v->firma, $v->monat, $v->betrag_cent]);

        $this->assertSame('ungueltig', $d->freigeben($v, 9000, 'Clara'), 'nie höher als angefordert');
        $this->assertSame('ok', $d->freigeben($v, 6000, 'Clara'));
        $this->assertSame('schon_entschieden', $d->ablehnen($v->fresh(), '', 'Clara'));
        $this->assertSame([RecVorschuss::FREIGEGEBEN, 6000, 'Clara'], [$v->fresh()->status, $v->fresh()->betrag_cent, $v->fresh()->entschieden_von]);

        $this->assertSame(2000, $this->rechner()->rechne($e, now())['verfuegbarCent'], 'Kürzung gibt 20 € wieder frei');
    }

    /** Vertraute IBAN: seit der Frist unverändert die aktuelle (aktuell_seit weit zurück). */
    private function vertraut(int $person, string $iban = 'DE89370400440532013000'): void
    {
        Capsule::table('rec_iban_beobachtungen')->insertOrIgnore([
            'rec_employee_id' => $person, 'iban_hash' => \Platform\Recruiting\Services\Vorschuss\IbanWache::hash($iban),
            'iban_maske' => \Platform\Recruiting\Services\Vorschuss\IbanWache::maske($iban), 'zuerst_gesehen_at' => '2026-10-01 10:00:00',
            'aktuell_seit' => '2026-10-01 10:00:00', 'bestand' => false, 'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    public function test_ohne_freigabe_gleich_freigegeben(): void
    {
        $e = $this->ma();
        $this->vertraut(901);
        $this->schicht(901, '2026-11-05', 300);
        $this->einst->ohne = true;

        $this->assertSame('ok', $this->dienst()->anfordern($e, 5000, now(), 'Erika'));
        $v = RecVorschuss::query()->first();
        $this->assertSame([RecVorschuss::FREIGEGEBEN, 5000, 'automatisch'], [$v->status, $v->betrag_cent, $v->entschieden_von]);
        $this->assertSame(\Platform\Recruiting\Services\Vorschuss\IbanWache::hash('DE89370400440532013000'), $v->iban_hash, 'merkt sich die IBAN');
    }

    public function test_neue_iban_geht_trotz_ohne_freigabe_zur_pruefung(): void
    {
        $e = $this->ma();
        $this->vertraut(901);
        $this->schicht(901, '2026-11-05', 300);
        $this->einst->ohne = true;
        // IBAN direkt in der Datenbank getauscht — an jeder Maske vorbei.
        Capsule::table('rec_employees')->where('id', 901)->update(['iban' => 'AT611904300234573201']);

        $this->assertSame('ok', $this->dienst()->anfordern($e->fresh(), 5000, now(), 'Erika'));
        $v = RecVorschuss::query()->first();
        $this->assertSame(RecVorschuss::ANGEFORDERT, $v->status, 'nicht automatisch');
        $this->assertNull($v->iban_hash);
        $this->assertSame('IBAN neu seit 20.11.', $v->notiz);

        // Nach Ablauf der Frist wieder automatisch
        Carbon::setTestNow('2026-11-27 13:00:00');
        $this->assertSame('ok', $this->dienst()->anfordern($e->fresh(), 500, now(), 'Erika'));
        $this->assertSame(RecVorschuss::FREIGEGEBEN, RecVorschuss::query()->orderByDesc('id')->first()->status);
    }

    /**
     * Der Geldweg der Passwort-Bestätigung (08.12.2026): vom Mitarbeiter bestätigte neue IBAN + „ohne Freigabe“
     * = sofort freigegeben; dieselbe IBAN ohne Bestätigung geht zur Prüfung (Test oben). Und der Lauf sagt es dazu.
     */
    public function test_selbst_bestaetigte_neue_iban_geht_ohne_freigabe_direkt_raus_und_steht_im_lauf(): void
    {
        $e = $this->ma();
        $this->vertraut(901);
        $this->schicht(901, '2026-11-05', 300);
        $this->einst->ohne = true;
        Capsule::table('rec_employees')->where('id', 901)->update(['iban' => 'AT611904300234573201']);
        $wache = new \Platform\Recruiting\Services\Vorschuss\IbanWache($this->einst, new class extends \Platform\Recruiting\Services\Vorschuss\IbanHinweisSender {
            public function sende(RecEmployee $employee): string { return 'sent'; }
        });
        $this->assertTrue($wache->bestaetigeSelbst($e->fresh(), now()));

        $this->assertSame('ok', $this->dienst()->anfordern($e->fresh(), 5000, now(), 'Erika'));
        $v = RecVorschuss::query()->first();
        $this->assertSame(RecVorschuss::FREIGEGEBEN, $v->status, 'bestätigt: ohne Frist, ohne Freigeber');
        $this->assertSame(\Platform\Recruiting\Services\Vorschuss\IbanWache::hash('AT611904300234573201'), $v->iban_hash);

        $r = $this->laeufe()->erzeugen(now());
        $this->assertCount(1, $r['laeufe']);
        $this->assertStringContainsString('neue IBAN (AT61 •••• •••• 3201), vom Mitarbeiter im Portal mit Passwort bestätigt', implode(' ', $r['probleme']));
    }

    public function test_iban_nach_der_freigabe_getauscht_kommt_nicht_in_die_datei(): void
    {
        $this->ma(901, 'RG901');
        $v = $this->freigegeben(901, 'RG', 6000);
        Capsule::table('rec_employees')->where('id', 901)->update(['iban' => 'AT611904300234573201']);

        $r = $this->laeufe()->erzeugen(now());

        $this->assertSame([], $r['laeufe']);
        $this->assertStringContainsString('IBAN seit der Freigabe geändert', implode(' ', $r['probleme']));
        $this->assertSame([RecVorschuss::ANGEFORDERT, null], [$v->fresh()->status, $v->fresh()->iban_hash], 'zurück zur Prüfung');
        $this->assertStringNotContainsString('AT61', implode(' ', $r['probleme']), 'keine IBAN in der Mail');
    }

    public function test_freigabe_merkt_sich_die_aktuelle_iban(): void
    {
        $e = $this->ma();
        $this->vertraut(901);
        $this->schicht(901, '2026-11-05', 300);
        $this->dienst()->anfordern($e, 3000, now(), 'Erika');
        $v = RecVorschuss::query()->first();
        $this->assertSame('ok', $this->dienst()->freigeben($v, null, 'Clara'));
        $this->assertSame(\Platform\Recruiting\Services\Vorschuss\IbanWache::hash('DE89370400440532013000'), $v->fresh()->iban_hash);

        Capsule::table('rec_employees')->where('id', 901)->update(['iban' => '']);
        $this->dienst()->anfordern($e->fresh(), 1000, now(), 'Erika');
        $this->assertSame('keine_iban', $this->dienst()->anfordern($e->fresh(), 1000, now(), 'Erika'));
    }

    public function test_anfordern_mit_hindernis_und_buero_vorschuss(): void
    {
        $e = $this->ma(kein: true);
        $this->schicht(901, '2026-11-05', 600);
        $d = $this->dienst();
        $this->assertSame('gesperrt', $d->anfordern($e, 1000, now(), 'Erika'));

        // Büro: ohne Stunden-Grenze und ohne Akten-Prüfung, aber mit Notiz (und nicht bei „kein Vorschuss“)
        $this->ampel->gruen = false;
        $frei = $this->ma(902, 'RG902');
        $this->vertraut(902);
        $this->assertSame('ungueltig', $d->anlegen($frei, 30000, '', now(), 'Clara'));
        $this->assertSame('ok', $d->anlegen($frei, 30000, 'Nachbuchung Oktober', now(), 'Clara'));
        $v = RecVorschuss::query()->first();
        $this->assertSame([RecVorschuss::FREIGEGEBEN, 'buero', 30000], [$v->status, $v->quelle, $v->betrag_cent]);
    }

    private function laeufe(): \Platform\Recruiting\Services\Vorschuss\VorschussLaeufe
    {
        $einst = new class extends VorschussEinstellungen {
            public array $konten = [];
            public function aktiv(): bool { return true; }
            public function teamId(): int { return 1101; }
            public function konto(string $firma): ?array { return $this->konten[$firma] ?? null; }
        };
        $einst->konten = ['RG' => ['inhaber' => 'RheinGedeck GmbH', 'iban' => 'DE89370400440532013000', 'bic' => '']];
        $this->laufEinst = $einst;

        return new \Platform\Recruiting\Services\Vorschuss\VorschussLaeufe($einst);
    }

    /**
     * Sebastian 10.12.2026: Bei jeder Entscheidung zum Vorschuss kommt die Benachrichtigung im Portal mit der
     * Phase (freigegeben / überwiesen / abgelehnt) — nur wenn die Entscheidung wirklich gefallen ist, und ein
     * Ausfall des Push-Dienstes ändert an der Entscheidung nichts.
     */
    public function test_entscheidungen_benachrichtigen_im_portal(): void
    {
        $push = new class implements \Platform\Recruiting\Services\Push\PortalPush {
            public array $hinweise = [];
            public bool $wirft = false;
            public function aktiv(): bool { return true; }
            public function neueAngebote(array $employeeIds): void {}
            public function hinweis(array $employeeIds, string $art): void
            {
                $this->hinweise[] = [$employeeIds, $art];
                if ($this->wirft) {
                    throw new \RuntimeException('Push-Dienst weg');
                }
            }
            public function probe(int $employeeId): void {}
        };
        Container::getInstance()->instance(\Platform\Recruiting\Services\Push\PortalPush::class, $push);
        try {
            $this->ma(901, 'RG901');
            Capsule::table('rec_employees')->where('id', 901)->update(['iban' => 'DE89370400440532013000', 'account_holder' => 'Erika Muster']);
            $this->ma(902, 'RG902');
            $this->vertraut(901);
            $d = $this->dienst();
            $neu = fn (int $person) => RecVorschuss::create(['rec_employee_id' => $person, 'firma' => 'RG', 'monat' => '2026-11', 'quelle' => 'portal', 'status' => 'angefordert', 'angefordert_cent' => 5000, 'angefordert_von' => 'x']);

            // Gescheiterte Entscheidung: nichts.
            $a = $neu(901);
            $this->assertSame('ungueltig', $d->freigeben($a, 9000, 'Clara'));
            $this->assertSame([], $push->hinweise);

            $this->assertSame('ok', $d->freigeben($a, null, 'Clara'));
            $this->assertSame('schon_entschieden', $d->freigeben($a->fresh(), null, 'Clara'));
            $b = $neu(902);
            $this->assertSame('ok', $d->ablehnen($b, 'geht nicht', 'Clara'));
            $c = $neu(901);
            $this->assertSame('ok', $d->freigeben($c, null, 'Clara'));
            $this->assertSame('ok', $d->zurueckziehen($c->fresh(), 'Tippfehler', 'Clara'));
            $this->assertSame([
                [[901], 'vorschuss_freigegeben'],
                [[902], 'vorschuss_abgelehnt'],
                [[901], 'vorschuss_freigegeben'],
                [[901], 'vorschuss_abgelehnt'],
            ], $push->hinweise);

            // Vom Büro angelegt und wegen Tippfehler zurückgezogen: der Mitarbeiter kennt ihn gar nicht — nichts.
            $push->hinweise = [];
            $buero = RecVorschuss::create(['rec_employee_id' => 902, 'firma' => 'RG', 'monat' => '2026-11', 'quelle' => 'buero',
                'status' => 'freigegeben', 'angefordert_cent' => 5000, 'betrag_cent' => 5000, 'angefordert_von' => 'Clara']);
            $this->assertSame('ok', $d->zurueckziehen($buero, 'Tippfehler', 'Clara'));
            $this->assertSame(RecVorschuss::ABGELEHNT, $buero->fresh()->status);
            $this->assertSame([], $push->hinweise);

            // Überwiesen: beim Herunterladen der Datei, EIN Auftrag für alle im Lauf, kein zweites Mal.
            $this->ma(904, 'RG904');
            Capsule::table('rec_employees')->where('id', 904)->update(['iban' => 'DE89370400440532013000', 'account_holder' => 'Bert Muster']);
            $this->freigegeben(904, 'RG', 3000);
            $l = $this->laeufe();
            $lauf = $l->erzeugen(now())['laeufe'][0];
            $this->assertSame('ok', $l->bezahlt($lauf, 'Markus'));
            $this->assertSame('schon', $l->bezahlt($lauf->fresh(), 'Markus'));
            $this->assertCount(1, $push->hinweise);
            sort($push->hinweise[0][0]);
            $this->assertSame([[[901, 904], 'vorschuss_ueberwiesen']], $push->hinweise);

            // Push-Dienst fällt beim Herunterladen aus: der Lauf gilt trotzdem als bezahlt.
            $push->wirft = true;
            $this->freigegeben(904, 'RG', 2000);
            $zweiter = $l->erzeugen(now()->addMinute())['laeufe'][0];
            $this->assertSame('ok', $l->bezahlt($zweiter, 'Markus'));
            $this->assertNotNull($zweiter->fresh()->bezahlt_at);
            $push->wirft = false;

            // Push-Dienst fällt aus: die Entscheidung steht trotzdem.
            $push->wirft = true;
            $e = $neu(902);
            $this->assertSame('ok', $d->ablehnen($e, '', 'Clara'));
            $this->assertSame(RecVorschuss::ABGELEHNT, $e->fresh()->status);
        } finally {
            Container::getInstance()->forgetInstance(\Platform\Recruiting\Services\Push\PortalPush::class);
            unset(Container::getInstance()[\Platform\Recruiting\Services\Push\PortalPush::class]);
        }
    }

    private ?object $laufEinst = null;

    private function freigegeben(int $person, string $firma, int $cent, array $extra = []): RecVorschuss
    {
        $this->vertraut($person);

        return RecVorschuss::create($extra + ['rec_employee_id' => $person, 'firma' => $firma, 'monat' => '2026-11', 'quelle' => 'portal',
            'status' => 'freigegeben', 'angefordert_cent' => $cent, 'betrag_cent' => $cent, 'angefordert_von' => 'x',
            'iban_hash' => \Platform\Recruiting\Services\Vorschuss\IbanWache::hash('DE89370400440532013000')]);
    }

    public function test_sepa_lauf_buendelt_je_firma_und_nur_einmal(): void
    {
        $this->ma(901, 'RG901');
        Capsule::table('rec_employees')->where('id', 901)->update(['iban' => 'DE89370400440532013000', 'account_holder' => 'Erika Muster']);
        $this->ma(902, 'RG902');
        Capsule::table('rec_employees')->where('id', 902)->update(['iban' => null]); // ohne IBAN
        $this->ma(903, 'MA903');
        Capsule::table('rec_employees')->where('id', 903)->update(['iban' => 'DE89370400440532013000']);
        $a = $this->freigegeben(901, 'RG', 6000);
        $ohneIban = $this->freigegeben(902, 'RG', 3000);
        $ma = $this->freigegeben(903, 'MA', 4000);
        $offen = RecVorschuss::create(['rec_employee_id' => 901, 'firma' => 'RG', 'monat' => '2026-11', 'quelle' => 'portal', 'status' => 'angefordert', 'angefordert_cent' => 1000, 'angefordert_von' => 'x']);

        $l = $this->laeufe();
        $r = $l->erzeugen(now());

        $this->assertCount(1, $r['laeufe'], 'MA ohne Konto: kein Lauf');
        $lauf = $r['laeufe'][0];
        $this->assertSame(['RG', 1, 6000], [$lauf->firma, $lauf->anzahl, $lauf->summe_cent]);
        $this->assertStringContainsString('<Nm>Erika Muster</Nm>', $lauf->datei);
        $this->assertSame($lauf->id, $a->fresh()->rec_vorschuss_lauf_id);
        $this->assertNull($ohneIban->fresh()->rec_vorschuss_lauf_id);
        $this->assertNull($ma->fresh()->rec_vorschuss_lauf_id);
        $this->assertNull($offen->fresh()->rec_vorschuss_lauf_id, 'nicht freigegeben: bleibt draußen');
        $this->assertCount(2, $r['probleme'], 'fehlende IBAN und fehlendes MA-Konto');

        $this->assertSame([], $l->erzeugen(now()->addMinute())['laeufe'], 'zweiter Lauf nimmt nichts doppelt');

        $this->assertSame('ok', $l->bezahlt($lauf, 'Markus'));
        $this->assertSame('schon', $l->bezahlt($lauf->fresh(), 'Markus'));
        $this->assertSame(RecVorschuss::BEZAHLT, $a->fresh()->status);
        $this->assertSame(RecVorschuss::FREIGEGEBEN, $ohneIban->fresh()->status);
    }

    public function test_hinweis_mail_ohne_kontodaten(): void
    {
        $lauf = new \Platform\Recruiting\Models\RecVorschussLauf(['firma' => 'RG', 'anzahl' => 2, 'summe_cent' => 12050, 'datei' => '<IBAN>DE89370400440532013000</IBAN>']);
        [$betreff, $text, $html] = \Platform\Recruiting\Console\Commands\VorschussSepaLauf::inhalt([$lauf], ['Vorschuss 30.00 € für RG902: keine gültige Bankverbindung'], 'https://hcm.example/vorschuss?tab=dateien');

        $this->assertSame('Vorschüsse: neue SEPA-Datei zum Hochladen', $betreff);
        $this->assertStringContainsString('RheinGedeck GmbH: 2 Vorschüsse, 120,50 €', $text);
        $this->assertStringContainsString('keine gültige Bankverbindung', $html);
        $this->assertStringNotContainsString('DE89', $text . $html, 'keine IBAN in der Mail');
    }

    private function portal(array $gruppe): \Platform\Recruiting\Services\Vorschuss\VorschussPortal
    {
        $id = new class extends \Platform\Recruiting\Services\Zas\Dispo\DispoIdentityResolver {
            public array $gruppe = [];
            public function groupFor(int $employeeId): array { return $this->gruppe; }
        };
        $id->gruppe = $gruppe;

        return new \Platform\Recruiting\Services\Vorschuss\VorschussPortal($this->einst, $this->rechner(), $this->dienst(), $id);
    }

    public function test_portal_je_anstellung_und_nur_eigene(): void
    {
        $rg = $this->ma(901, 'RG901');
        $this->ma(902, 'MA902', grund: 0.0);   // MA ohne Lohn aus ZAS
        $this->ma(950, 'RG950');               // fremde Person
        $this->schicht(901, '2026-11-05', 300); // 5 h → 60 €
        $this->schicht(950, '2026-11-05', 300);
        $p = $this->portal([901, 902]);

        $u = $p->uebersicht($rg, now(), true);
        $this->assertSame(['RheinGedeck GmbH', 'MA Dienstleistungen für die Gastronomie UG (haftungsbeschränkt)'], array_column($u, 'firma'));
        $this->assertSame('60,00', $u[0]['verfuegbar']);
        $this->assertNull($u[0]['hinweis']);
        $this->assertNull($u[1]['verfuegbar']);
        $this->assertStringContainsString('nicht möglich', $u[1]['hinweis']);

        $this->assertSame('Das geht gerade nicht.', $p->anfordern($rg, 950, '10', now(), true), 'fremde Anstellung');
        $this->assertSame(0, RecVorschuss::query()->count());
        $this->assertStringContainsString('höher', $p->anfordern($rg, 901, '60,01', now(), true));
        $this->assertStringContainsString('Betrag in Euro', $p->anfordern($rg, 901, 'viel', now(), false));
        $this->assertStringContainsString('geprüft', $p->anfordern($rg, 901, '40', now(), true));
        $this->assertSame(['40,00', 'wird geprüft'], [$p->uebersicht($rg, now(), true)[0]['eintraege'][0]['betrag'], $p->uebersicht($rg, now(), true)[0]['eintraege'][0]['status']]);
        $this->assertSame('20,00', $p->uebersicht($rg, now(), true)[0]['verfuegbar']);

        $this->einst->an = false;
        $this->assertNull($p->uebersicht($rg, now(), true), 'ausgeschaltet: kein Kasten');
    }

    public function test_lauf_fehler_gibt_keine_dateidaten_in_die_mail(): void
    {
        $this->ma(901, 'RG901');
        Capsule::table('rec_employees')->where('id', 901)->update(['iban' => 'DE89370400440532013000']);
        $this->freigegeben(901, 'RG', 6000);
        $log = new class {
            public array $zeilen = [];
            public function warning(string $m, array $c = []): void { $this->zeilen[] = [$m, $c]; }
            public function info(string $m, array $c = []): void { $this->zeilen[] = [$m, $c]; }
        };
        \Illuminate\Container\Container::getInstance()->instance('log', $log);
        \Illuminate\Support\Facades\Facade::clearResolvedInstance('log');
        // Datenbankfehler beim Anlegen des Laufs: Spalte weg (QueryException mit SQL samt Bindings, also der Datei)
        Capsule::schema()->table('rec_vorschuss_laeufe', fn ($t) => $t->renameColumn('datei', 'datei_weg'));
        try {
            $r = $this->laeufe()->erzeugen(now());
        } finally {
            Capsule::schema()->table('rec_vorschuss_laeufe', fn ($t) => $t->renameColumn('datei_weg', 'datei'));
        }

        $this->assertSame([], $r['laeufe']);
        $this->assertSame(['RheinGedeck GmbH: Datei konnte nicht erzeugt werden – der nächste Lauf versucht es wieder.'], $r['probleme']);
        $this->assertNull(RecVorschuss::query()->first()->rec_vorschuss_lauf_id, 'nichts zugeordnet');
        $this->assertStringNotContainsString('DE89', json_encode($log->zeilen), 'keine IBAN im Log');
        \Illuminate\Container\Container::getInstance()->forgetInstance('log');
        \Illuminate\Support\Facades\Facade::clearResolvedInstance('log');
    }

    public function test_verwerfen_gibt_die_vorschuesse_fuer_den_naechsten_lauf_frei(): void
    {
        $this->ma(901, 'RG901');
        Capsule::table('rec_employees')->where('id', 901)->update(['iban' => 'DE89370400440532013000']);
        $v = $this->freigegeben(901, 'RG', 6000);
        $l = $this->laeufe();
        $lauf = $l->erzeugen(now())['laeufe'][0];

        $this->assertSame('ok', $l->verwerfen($lauf, 'Markus'));
        $this->assertNull($v->fresh()->rec_vorschuss_lauf_id);
        $this->assertSame('verworfen', $l->bezahlt($lauf->fresh(), 'Markus'));
        $neu = $l->erzeugen(now()->addMinute())['laeufe'];
        $this->assertCount(1, $neu, 'kommt in den nächsten Lauf');
        $this->assertNotSame($lauf->nachricht_id, $neu[0]->nachricht_id);
        $this->assertSame('ok', $l->bezahlt($neu[0], 'Markus'));
        $this->assertSame(RecVorschuss::BEZAHLT, $v->fresh()->status);

        // Seit 01.12.2026 heißt Herunterladen „bezahlt“. Lehnt die Bank ab, darf noch verworfen werden,
        // solange ZAS nichts abgeholt hat: zurück auf freigegeben, in den nächsten Lauf.
        $this->assertSame('ok', $l->verwerfen($neu[0]->fresh(), 'Markus'));
        $this->assertSame([RecVorschuss::FREIGEGEBEN, null], [$v->fresh()->status, $v->fresh()->rec_vorschuss_lauf_id]);
        $this->assertSame([], (new \Platform\Recruiting\Services\Zas\ZasVorschussExport())->ermitteln(), 'nichts mehr für ZAS');

        $dritter = $l->erzeugen(now()->addMinutes(2))['laeufe'];
        $this->assertCount(1, $dritter);
        $this->assertSame('ok', $l->bezahlt($dritter[0], 'Markus'));
        Capsule::table('rec_vorschuesse')->where('id', $v->id)->update(['zas_exported_at' => now()]);
        $this->assertSame('bei_zas', $l->verwerfen($dritter[0]->fresh(), 'Markus'), 'ZAS hat schon abgezogen → Korrektur in ZAS');
        $this->assertSame(RecVorschuss::BEZAHLT, $v->fresh()->status);
        $this->assertNull($dritter[0]->fresh()->verworfen_at);

        // Review 01.12.: bezahlt UND verworfen → gilt als verworfen, die Datei geht nie wieder raus (sonst doppelt bezahlt)
        $this->assertSame('verworfen', $l->bezahlt($neu[0]->fresh(), 'Markus'));
    }

    /** Markus 01.12.2026: „Status automatisch setzen, wenn ich die Daten hole“ — der Knopf Herunterladen setzt bezahlt. */
    public function test_herunterladen_setzt_bezahlt(): void
    {
        $this->ma(901, 'RG901');
        Capsule::table('rec_employees')->where('id', 901)->update(['iban' => 'DE89370400440532013000']);
        $v = $this->freigegeben(901, 'RG', 6000);
        $lauf = $this->laeufe()->erzeugen(now())['laeufe'][0];

        $c = \Illuminate\Container\Container::getInstance();
        $auth = new class implements \Illuminate\Contracts\Auth\Factory {
            public function guard($name = null) { return $this; }
            public function shouldUse($name) {}
            public function user(): object { return (object) ['id' => 7, 'name' => 'Markus Test', 'email' => 'markus@test.de']; }
            public function id(): int { return 7; }
        };
        $c->instance('auth', $auth);
        $c->instance(\Illuminate\Contracts\Auth\Factory::class, $auth);
        $memo = new \ReflectionProperty(\Platform\Recruiting\Services\Zas\Dispo\DispoAccess::class, 'memo');
        $memo->setValue(null, [\Platform\Recruiting\Services\Zas\Dispo\DispoAccess::SETTING_EVENT_ONLY => [], \Platform\Recruiting\Services\Zas\Dispo\DispoAccess::SETTING_TRAINING_LEADER => []]);
        $antworten = $this->createMock(\Illuminate\Contracts\Routing\ResponseFactory::class);
        $antworten->method('streamDownload')->willReturnCallback(fn ($cb, $name) => new \Symfony\Component\HttpFoundation\StreamedResponse($cb));
        $c->instance(\Illuminate\Contracts\Routing\ResponseFactory::class, $antworten);
        $c->instance(VorschussEinstellungen::class, $this->einst);
        try {
            $antwort = (new \Platform\Recruiting\Livewire\Vorschuss\Index())->herunterladen((int) $lauf->id);
            $this->assertInstanceOf(\Symfony\Component\HttpFoundation\StreamedResponse::class, $antwort, 'Datei wird ausgeliefert');
            $this->assertNotNull($lauf->fresh()->bezahlt_at);
            $this->assertSame('Markus Test', $lauf->fresh()->bezahlt_von);
            $this->assertSame(RecVorschuss::BEZAHLT, $v->fresh()->status);

            // Zweites Herunterladen: bleibt bezahlt, nichts doppelt
            (new \Platform\Recruiting\Livewire\Vorschuss\Index())->herunterladen((int) $lauf->id);
            $this->assertSame(RecVorschuss::BEZAHLT, $v->fresh()->status);

            // Verworfene Datei gibt es nicht mehr
            $l2 = $this->laeufe();
            $v2 = $this->freigegeben(901, 'RG', 1000);
            $lauf2 = $l2->erzeugen(now()->addMinute())['laeufe'][0];
            $this->assertSame('ok', $l2->verwerfen($lauf2, 'Markus'));
            $this->assertNull((new \Platform\Recruiting\Livewire\Vorschuss\Index())->herunterladen((int) $lauf2->id));
            $this->assertNull($lauf2->fresh()->bezahlt_at);
            $this->assertSame(RecVorschuss::FREIGEGEBEN, $v2->fresh()->status);
        } finally {
            $memo->setValue(null, []);
            foreach (['auth', \Illuminate\Contracts\Auth\Factory::class, \Illuminate\Contracts\Routing\ResponseFactory::class, VorschussEinstellungen::class] as $k) {
                $c->forgetInstance($k);
            }
        }
    }

    public function test_zurueckziehen_nur_freigegeben_und_nicht_im_lauf(): void
    {
        $this->ma();
        $v = $this->freigegeben(901, 'RG', 150000);
        $d = $this->dienst();

        $this->assertSame('ungueltig', $d->zurueckziehen($v, '', 'Clara'), 'Grund ist Pflicht');
        $this->assertSame('ok', $d->zurueckziehen($v, 'Tippfehler, 150 € gemeint', 'Clara'));
        $this->assertSame([RecVorschuss::ABGELEHNT, 'zurückgezogen: Tippfehler, 150 € gemeint'], [$v->fresh()->status, $v->fresh()->notiz]);
        $this->assertSame('schon_entschieden', $d->zurueckziehen($v->fresh(), 'nochmal', 'Clara'));

        $imLauf = $this->freigegeben(901, 'RG', 1000, ['rec_vorschuss_lauf_id' => 9]);
        $this->assertSame('im_lauf', $d->zurueckziehen($imLauf, 'zu spät', 'Clara'));
    }

    public function test_kein_vorschuss_sperrt_auch_buero_und_freigabe(): void
    {
        $e = $this->ma();
        $this->schicht(901, '2026-11-05', 300);
        $d = $this->dienst();
        $this->assertSame('ok', $d->anfordern($e, 3000, now(), 'Erika'));
        Capsule::table('rec_employee_hr_data')->where('rec_employee_id', 901)->update(['kein_vorschuss' => true]);

        $v = RecVorschuss::query()->first();
        $this->assertSame('gesperrt', $d->freigeben($v, null, 'Clara'), 'nach der Anforderung gesetzt: nur noch ablehnen');
        $this->assertSame('ok', $d->ablehnen($v, 'Pfändung', 'Clara'));
        $this->assertSame('gesperrt', $d->anlegen($e, 5000, 'Nachbuchung', now(), 'Clara'));
    }

    public function test_entscheiden_geht_auch_bei_ausgeschaltetem_vorschuss(): void
    {
        $this->ma();
        $v = RecVorschuss::create(['rec_employee_id' => 901, 'firma' => 'RG', 'monat' => '2026-11', 'quelle' => 'portal', 'status' => 'angefordert', 'angefordert_cent' => 3000, 'angefordert_von' => 'x']);
        $this->einst->an = false;

        $this->assertSame('ok', $this->dienst()->ablehnen($v, 'Vorschuss abgeschaltet', 'Clara'));
    }

    public function test_monat_nach_berliner_zeit(): void
    {
        $e = $this->ma();
        $this->schicht(901, '2026-11-30', 300);
        $this->schicht(901, '2026-12-01', 300);

        $this->schicht(901, '2026-12-06', 120);

        Carbon::setTestNow(Carbon::parse('2026-12-05 23:30:00', 'UTC')); // in Berlin schon der 6.12. (00:30) → Dezember
        $r = $this->rechner()->rechne($e, now());
        $this->assertSame('2026-12', $r['monat']);
        $this->assertSame(420, $r['minuten'], 'nur die Dezember-Einsätze');
    }

    /** Stichtag (Markus/Clara 01.12.2026): bis einschließlich 5. des Folgemonats zählt der Vormonat. */
    public function test_stichtag_bis_zum_fuenften_zaehlt_der_vormonat(): void
    {
        $e = $this->ma();
        $this->schicht(901, '2026-11-30', 300);
        $this->schicht(901, '2026-12-01', 300);

        Carbon::setTestNow(Carbon::parse('2026-11-30 23:30:00', 'UTC')); // Berlin 1.12. → noch November
        $r = $this->rechner()->rechne($e, now());
        $this->assertSame('2026-11', $r['monat']);
        $this->assertSame(300, $r['minuten'], 'nur der November-Einsatz');

        $this->assertSame('2026-11', VorschussRechner::monat(Carbon::parse('2026-12-05 22:59:00', 'UTC'))); // 23:59 am 5.
        $this->assertSame('2026-12', VorschussRechner::monat(Carbon::parse('2026-12-05 23:00:00', 'UTC'))); // 00:00 am 6.
        $this->assertSame('2025-12', VorschussRechner::monat(Carbon::parse('2026-01-03 10:00:00', 'UTC'))); // über den Jahreswechsel
        $this->assertSame('2026-01', VorschussRechner::monat(Carbon::parse('2026-01-31 10:00:00', 'UTC')));
        $this->assertSame('November', VorschussRechner::monatName('2026-11'));
    }

    /** Anforderung am 3.12.: zählt gegen November-Stunden und November-Vorschüsse, wird als November gespeichert. */
    public function test_anforderung_vor_dem_stichtag_zaehlt_fuer_den_vormonat(): void
    {
        $e = $this->ma();
        $this->vertraut(901);
        $this->schicht(901, '2026-11-05', 300);
        $this->schicht(901, '2026-11-06', 300);   // November: 10 h ohne Regelpause → 120 €
        $this->schicht(901, '2026-12-01', 300);
        $this->schicht(901, '2026-12-02', 300);   // Dezember: zählt erst ab dem 6.
        Carbon::setTestNow('2026-12-03 10:00:00');
        $d = $this->dienst();

        $this->assertSame('zu_hoch', $d->anfordern($e, 12100, now(), 'Erika'));
        $this->assertSame('ok', $d->anfordern($e, 12000, now(), 'Erika'));
        $this->assertSame('2026-11', RecVorschuss::query()->first()->monat);

        Carbon::setTestNow('2026-12-06 10:00:00');   // ab dem 6.: Dezember, neue Grenze
        $this->assertSame('2026-12', $this->rechner()->rechne($e->fresh(), now())['monat']);
        $this->assertSame('ok', $d->anfordern($e->fresh(), 12000, now(), 'Erika'));
        $this->assertSame(['2026-11', '2026-12'], RecVorschuss::query()->orderBy('id')->pluck('monat')->all());
    }

    public function test_ueberzogen_wenn_stunden_nachtraeglich_sinken(): void
    {
        $e = $this->ma();
        $this->schicht(901, '2026-11-05', 300); // 60 €
        $this->freigegeben(901, 'RG', 6000);
        Capsule::table('rec_zeit_eintraege')->update(['gehen_at' => Carbon::parse('2026-11-05 12:00:00', 'UTC')]); // nur noch 2 h → 24 €

        $r = $this->rechner()->rechne($e, now());
        $this->assertSame(0, $r['verfuegbarCent']);
        $this->assertSame(3600, $r['ueberzogenCent']);
    }

    public function test_wasche_ohne_erledigte_zeit_zaehlt_nicht(): void
    {
        $e = $this->ma();
        $offen = $this->schicht(901, '2026-11-05', 300, false);
        RecZeitWaesche::create(['rec_dispo_assignment_id' => $offen, 'rec_employee_id' => 901, 'artikel_key' => 'weste', 'bezeichnung' => 'Weste',
            'preis_cent' => 3000, 'reinigung_lohn_cent' => 0, 'leihe_kunde' => true, 'anzahl' => 1, 'zurueck' => 0, 'ausgegeben_von' => 'TL']);

        $this->assertSame(0, $this->rechner()->rechne($e, now())['waescheCent']);
    }

    public function test_ueberzahlung_aus_vormonaten_wird_abgezogen(): void
    {
        $e = $this->ma();
        $this->schicht(901, '2026-11-05', 300); // 60 €
        Capsule::table('rec_employee_hr_data')->where('rec_employee_id', 901)->update(['vorschuss_ueberzahlung_cent' => 2550]);

        $r = $this->rechner()->rechne($e, now());
        $this->assertSame(2550, $r['ueberzahlungCent']);
        $this->assertSame(3450, $r['verfuegbarCent'], '60 − 25,50');
        $this->assertSame('zu_hoch', $this->dienst()->anfordern($e, 3500, now(), 'Erika'));
    }

    public function test_maximale_stundenzahl_begrenzt_die_basis(): void
    {
        $e = $this->ma();
        foreach (['2026-11-02', '2026-11-03', '2026-11-04'] as $tag) {
            $this->schicht(901, $tag, 300); // 3 × 5 h = 15 h
        }
        Capsule::table('rec_employee_hr_data')->where('rec_employee_id', 901)->update(['zas_max_stunden_monat' => 10]);

        $r = $this->rechner()->rechne($e, now());
        $this->assertSame(900, $r['minuten']);
        $this->assertSame(600, $r['gezaehltMinuten']);
        $this->assertSame(12000, $r['grenzeCent'], '10 h × 15 € × 80 %');

        Capsule::table('rec_employee_hr_data')->where('rec_employee_id', 901)->update(['zas_max_stunden_monat' => 0]);
        $this->assertSame(18000, $this->rechner()->rechne($e->fresh(), now())['grenzeCent'], '0 = keine Grenze');
    }

    public function test_entscheiden_nicht_wenn_schon_in_einer_sepa_datei(): void
    {
        $e = $this->ma();
        $v = RecVorschuss::create(['rec_employee_id' => 901, 'firma' => 'RG', 'monat' => '2026-11', 'quelle' => 'portal', 'status' => 'angefordert',
            'angefordert_cent' => 3000, 'angefordert_von' => 'x', 'rec_vorschuss_lauf_id' => 5]);

        $this->assertSame('im_lauf', $this->dienst()->ablehnen($v, 'zu spät', 'Clara'));
    }

    public function test_freigabe_auf_neue_iban_nur_durch_den_freigeber(): void
    {
        $e = $this->ma();
        $this->schicht(901, '2026-11-05', 300);
        $d = $this->dienst();
        $d->anfordern($e, 3000, now(), 'Erika'); // IBAN zum ersten Mal gesehen: ab jetzt läuft die Frist
        $v = RecVorschuss::query()->first();
        $gesehen = (int) \Platform\Recruiting\Services\Vorschuss\IbanWache::aktuelle(901)->id;

        $this->assertSame('neue_iban', $d->freigeben($v, null, 'Clara', 'clara@example.test', $gesehen));
        $this->assertSame('neue_iban', $d->freigeben($v, null, 'Clara', null, $gesehen), 'ohne Freigeber: niemand');
        $this->einst->freigeber = 'chef@example.test';
        $this->assertSame('neue_iban', $d->freigeben($v, null, 'Clara', 'clara@example.test', $gesehen));
        $this->assertSame(RecVorschuss::ANGEFORDERT, $v->fresh()->status);
        $this->assertSame('ok', $d->freigeben($v, null, 'Chef', 'chef@example.test', $gesehen));
        $this->assertSame(RecVorschuss::FREIGEGEBEN, $v->fresh()->status);

        // Büro-Vorschuss auf eine neue IBAN: dieselbe Regel
        $neu = $this->ma(902, 'RG902');
        $this->assertSame('neue_iban', $d->anlegen($neu, 1000, 'Nachbuchung', now(), 'Clara', 'clara@example.test'));
        $this->assertSame('ok', $d->anlegen($neu, 1000, 'Nachbuchung', now(), 'Chef', 'chef@example.test'));

        // nach der Frist darf jeder
        Carbon::setTestNow('2026-11-27 13:00:00');
        $d->anfordern($e, 1000, now(), 'Erika');
        $zwei = RecVorschuss::query()->where('rec_employee_id', 901)->where('status', RecVorschuss::ANGEFORDERT)->first();
        $this->assertSame('ok', $d->freigeben($zwei, null, 'Clara', 'clara@example.test', $gesehen));
    }

    public function test_freigabe_scheitert_wenn_die_iban_seit_dem_anzeigen_gewechselt_hat(): void
    {
        $e = $this->ma();
        $this->vertraut(901);
        $this->schicht(901, '2026-11-05', 300);
        $d = $this->dienst();
        $d->anfordern($e, 3000, now(), 'Erika');
        $v = RecVorschuss::query()->first();
        $gesehen = (int) \Platform\Recruiting\Services\Vorschuss\IbanWache::aktuelle(901)->id;
        $this->einst->freigeber = 'chef@example.test';

        Capsule::table('rec_employees')->where('id', 901)->update(['iban' => 'AT611904300234573201']);
        $this->assertSame('iban_geaendert', $d->freigeben($v, null, 'Chef', 'chef@example.test', $gesehen), 'auch der Freigeber muss neu hinsehen');
        $this->assertSame('iban_geaendert', $d->freigeben($v, null, 'Chef', 'chef@example.test', -1), 'nichts angezeigt');
        $this->assertSame(RecVorschuss::ANGEFORDERT, $v->fresh()->status);

        // Zurückgetauscht: dieselbe Zeile, aber die Uhr läuft neu — kein „vorgealtertes“ Konto
        Capsule::table('rec_employees')->where('id', 901)->update(['iban' => 'DE89370400440532013000']);
        $this->assertSame('neue_iban', $d->freigeben($v, null, 'Clara', 'clara@example.test', $gesehen));
    }

    public function test_lauf_vermerkt_zahlung_auf_neue_iban(): void
    {
        $this->ma(901, 'RG901');
        RecVorschuss::create(['rec_employee_id' => 901, 'firma' => 'RG', 'monat' => '2026-11', 'quelle' => 'portal',
            'status' => 'freigegeben', 'angefordert_cent' => 6000, 'betrag_cent' => 6000, 'angefordert_von' => 'x', 'entschieden_von' => 'Chef',
            'iban_hash' => \Platform\Recruiting\Services\Vorschuss\IbanWache::hash('DE89370400440532013000')]);

        $r = $this->laeufe()->erzeugen(now());

        $this->assertCount(1, $r['laeufe'], 'vom Freigeber freigegeben: wird bezahlt');
        $this->assertStringContainsString('neue IBAN (DE89 •••• •••• 3000), freigegeben von Chef', implode(' ', $r['probleme']));
    }

    /**
     * Test-Veranstaltung (recruiting:dispo-test-va): ihre Stunden tragen nur bei einer Testperson einen Vorschuss.
     * Bei einer echten Person wäre es echtes Geld auf Stunden, die es nicht gibt (Sebastian 10.12.2026).
     */
    public function test_stunden_aus_test_veranstaltung_zaehlen_nur_fuer_testpersonen(): void
    {
        $echt = $this->ma();
        $testperson = $this->ma(902, 'RG902');
        Capsule::table('rec_employees')->where('id', 902)->update(['is_test' => true]);
        $testperson = $testperson->fresh();

        $this->schicht(901, '2026-11-05', 300);                       // echte Veranstaltung: zählt
        foreach ([[901, '2026-11-06'], [902, '2026-11-06']] as [$person, $tag]) {
            $a = $this->schicht($person, $tag, 300);
            Capsule::table('rec_dispo_events')
                ->where('id', Capsule::table('rec_dispo_assignments')->where('id', $a)->value('rec_dispo_event_id'))
                ->update(['ist_test' => true]);
        }

        $this->assertSame(300, $this->rechner()->rechne($echt, now())['minuten'], 'echte Person: nur die echte Veranstaltung');
        $this->assertSame(300, $this->rechner()->rechne($testperson, now())['minuten'], 'Testperson: die Test-Veranstaltung zählt');
    }

    /**
     * Zeit ohne Einbuchung (Einbuchung gelöscht, z. B. Test-VA per --remove): ZAS bekommt sie nie, also trägt sie
     * auch keinen Vorschuss (Review 10.12.2026 — sonst zählten Test-Stunden nach dem Aufräumen plötzlich wieder).
     */
    public function test_zeit_ohne_einbuchung_traegt_keinen_vorschuss(): void
    {
        $e = $this->ma();
        $this->schicht(901, '2026-11-05', 300);
        $weg = $this->schicht(901, '2026-11-06', 300);
        $this->assertSame(600, $this->rechner()->rechne($e, now())['minuten'], 'Vorflug: beide Schichten zählen');

        Capsule::table('rec_dispo_assignments')->where('id', $weg)->delete();

        $this->assertSame(300, $this->rechner()->rechne($e, now())['minuten']);
    }
}
