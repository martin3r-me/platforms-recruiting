<?php

namespace Platform\Recruiting\Tests\Integration;

use Illuminate\Container\Container;
use Illuminate\Database\Capsule\Manager as Capsule;
use PHPUnit\Framework\TestCase;
use Platform\Recruiting\Console\Commands\PersonenZusammenlegen;
use Platform\Recruiting\Services\AktenVerlauf;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\BufferedOutput;

/**
 * recruiting:personen-zusammenlegen (Sebastian 18.12.2026): die Akten eines
 * Menschen haengen an zwei (oder mehr) Personen-Eintraegen — im Konto saehe er
 * nur einen Teil seiner Anstellungen. An den Akten selbst aendert sich nichts.
 */
class PersonenZusammenlegenTest extends TestCase
{
    use SpiegelHarness {
        setUp as weltLeeren;
    }

    public static function setUpBeforeClass(): void
    {
        self::baueWelt(false, [
            '2026_08_26_000002_add_company_to_rec_employees',
            '2026_09_29_000001_add_konto_felder_to_rec_persons',
            '2026_12_02_000001_create_rec_employee_field_changes',
        ]);
        Capsule::schema()->create('rec_test_person_anhang', function ($t) {
            $t->increments('id');
            $t->unsignedBigInteger('rec_person_id');
        });
    }

    protected function setUp(): void
    {
        $this->weltLeeren();
        Capsule::table('rec_employee_field_changes')->delete();
        Capsule::table('rec_test_person_anhang')->delete();
        AktenVerlauf::vergiss();
    }

    /** @return array{0: int, 1: string} */
    private function run_(array $options): array
    {
        $command = new PersonenZusammenlegen();
        $command->setLaravel(new PersonenZusammenlegenFakeLaravel());
        $output = new BufferedOutput();
        $code = $command->run(new ArrayInput($options, $command->getDefinition()), $output);

        return [$code, $output->fetch()];
    }

    private function personMit(?string $phone, ?string $passwort = null): int
    {
        return (int) Capsule::table('rec_persons')->insertGetId([
            'uuid' => uniqid('p', true), 'team_id' => 614, 'phone' => $phone, 'password_hash' => $passwort,
            'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    private function mensch(array $attr): int
    {
        return $this->akte(array_merge(['first_name' => 'Kim', 'last_name' => 'Beispiel', 'birth_date' => '1990-05-04'], $attr));
    }

    /** Der haeufige ZAS-Fall: RG + alte MA-Akte am Eintrag mit Nummer, die lebendige MA-Akte abseits ohne Nummer. */
    private function fall(): array
    {
        $pA = $this->personMit('+491700000001');
        $pB = $this->personMit(null);
        $rg = $this->mensch(['rec_person_id' => $pA, 'company' => 'RG', 'personnel_number' => 'RG1', 'phone' => '+491700000001', 'person_key' => 'k1']);
        $maAlt = $this->mensch(['rec_person_id' => $pA, 'company' => 'MA', 'personnel_number' => 'MA1', 'phone' => '+491700000001', 'person_key' => 'k1']);
        $maNeu = $this->mensch(['rec_person_id' => $pB, 'company' => 'MA', 'personnel_number' => 'MA2', 'phone' => '+491700000001', 'iban' => 'DE02120300000000202051']);

        return compact('pA', 'pB', 'rg', 'maAlt', 'maNeu');
    }

    public function test_ohne_ausfuehren_wird_nichts_geschrieben(): void
    {
        $f = $this->fall();
        [$code, $aus] = $this->run_(['--akten' => $f['rg'] . ',' . $f['maNeu']]);

        $this->assertSame(0, $code, $aus);
        $this->assertStringContainsString('Probelauf', $aus);
        $this->assertSame($f['pB'], (int) $this->zeile($f['maNeu'])->rec_person_id);
        $this->assertNull(Capsule::table('rec_persons')->find($f['pB'])->merged_into_person_id);
        $this->assertSame(0, Capsule::table('rec_employee_field_changes')->count());
    }

    public function test_eintrag_mit_der_einzigen_nummer_gewinnt_und_akten_bleiben_unveraendert(): void
    {
        $f = $this->fall();
        $vorher = (array) $this->zeile($f['maNeu']);
        [$code, $aus] = $this->run_(['--akten' => $f['maNeu'] . ',' . $f['rg'], '--ausfuehren' => true]);

        $this->assertSame(0, $code, $aus);
        foreach (['rg', 'maAlt', 'maNeu'] as $k) {
            $this->assertSame($f['pA'], (int) $this->zeile($f[$k])->rec_person_id, $k);
            $this->assertSame(1, (int) $this->zeile($f[$k])->is_active, 'nichts wird stillgelegt');
            $this->assertNull($this->zeile($f[$k])->zas_changed_at, 'nichts geht an ZAS');
            $this->assertSame('k1', $this->zeile($f[$k])->person_key);
        }
        $this->assertSame($f['pA'], (int) Capsule::table('rec_persons')->find($f['pB'])->merged_into_person_id);
        $this->assertSame('+491700000001', Capsule::table('rec_persons')->find($f['pA'])->phone);
        $nachher = (array) $this->zeile($f['maNeu']);
        unset($vorher['rec_person_id'], $nachher['rec_person_id'], $vorher['person_key'], $nachher['person_key']);
        $this->assertSame($vorher, $nachher, 'ausser Eintrag und Marker aendert sich an der Akte nichts');
        $this->assertNull($this->zeile($f['rg'])->iban, 'keine Felder werden uebertragen');
    }

    public function test_umzug_steht_im_akten_verlauf(): void
    {
        $f = $this->fall();
        $this->run_(['--akten' => $f['rg'] . ',' . $f['maNeu'], '--ausfuehren' => true]);

        $z = Capsule::table('rec_employee_field_changes')->where('rec_employee_id', $f['maNeu'])->where('field', 'rec_person_id')->first();
        $this->assertNotNull($z);
        $this->assertSame((string) $f['pB'], $z->old_value);
        $this->assertSame((string) $f['pA'], $z->new_value);
        $this->assertSame(AktenVerlauf::ABGLEICH, $z->source);
        $this->assertSame(1, Capsule::table('rec_employee_field_changes')->count(), 'nur die umgezogene Akte bekommt eine Zeile');
    }

    public function test_bericht_nennt_doppelte_aktive_akten_je_firma_ohne_namen(): void
    {
        $f = $this->fall();
        [, $aus] = $this->run_(['--akten' => $f['rg'] . ',' . $f['maNeu']]);

        $this->assertMatchesRegularExpression('/MA: ' . $f['maAlt'] . ', ' . $f['maNeu'] . '/', $aus);
        $this->assertStringNotContainsString('Beispiel', $aus);
        $this->assertStringNotContainsString('+4917', $aus);
    }

    public function test_konto_gewinnt_vor_nummer(): void
    {
        $f = $this->fall();
        Capsule::table('rec_persons')->where('id', $f['pB'])->update(['password_hash' => 'x']);
        [$code, $aus] = $this->run_(['--akten' => $f['rg'] . ',' . $f['maNeu'], '--ausfuehren' => true]);

        $this->assertSame(0, $code, $aus);
        $this->assertSame($f['pB'], (int) $this->zeile($f['rg'])->rec_person_id);
        $this->assertSame('x', Capsule::table('rec_persons')->find($f['pB'])->password_hash);
        $this->assertStringContainsString('gesperrt', $aus, 'die Nummer des stillgelegten Eintrags bleibt dort');
    }

    public function test_zwei_konten_brechen_ab(): void
    {
        $f = $this->fall();
        Capsule::table('rec_persons')->whereIn('id', [$f['pA'], $f['pB']])->update(['password_hash' => 'x']);
        [$code, $aus] = $this->run_(['--akten' => $f['rg'] . ',' . $f['maNeu'], '--ausfuehren' => true]);

        $this->assertSame(1, $code);
        $this->assertStringContainsString('Konto', $aus);
        $this->assertSame($f['pB'], (int) $this->zeile($f['maNeu'])->rec_person_id);
    }

    public function test_zwei_nummern_ohne_konto_verlangen_eine_entscheidung(): void
    {
        $f = $this->fall();
        Capsule::table('rec_persons')->where('id', $f['pB'])->update(['phone' => '+491700000002']);
        [$c1, $aus] = $this->run_(['--akten' => $f['rg'] . ',' . $f['maNeu'], '--ausfuehren' => true]);
        $this->assertSame(1, $c1);
        $this->assertStringContainsString('--nummer-von', $aus);
        $this->assertSame($f['pB'], (int) $this->zeile($f['maNeu'])->rec_person_id);

        [$c2, $aus2] = $this->run_(['--akten' => $f['rg'] . ',' . $f['maNeu'], '--nummer-von' => (string) $f['maNeu'], '--ausfuehren' => true]);
        $this->assertSame(0, $c2, $aus2);
        $this->assertSame($f['pB'], (int) $this->zeile($f['rg'])->rec_person_id);
        $this->assertSame('+491700000002', Capsule::table('rec_persons')->find($f['pB'])->phone);
    }

    public function test_nummer_von_kann_ein_konto_nicht_ueberstimmen(): void
    {
        $f = $this->fall();
        Capsule::table('rec_persons')->where('id', $f['pA'])->update(['password_hash' => 'x']);
        Capsule::table('rec_persons')->where('id', $f['pB'])->update(['phone' => '+491700000002']);
        [$code, $aus] = $this->run_(['--akten' => $f['rg'] . ',' . $f['maNeu'], '--nummer-von' => (string) $f['maNeu'], '--ausfuehren' => true]);

        $this->assertSame(1, $code);
        $this->assertStringContainsString('Konto', $aus);
        $this->assertSame($f['pB'], (int) $this->zeile($f['maNeu'])->rec_person_id);
    }

    public function test_nummer_von_muss_eine_der_genannten_akten_sein(): void
    {
        $f = $this->fall();
        Capsule::table('rec_persons')->where('id', $f['pB'])->update(['phone' => '+491700000002']);
        [$code] = $this->run_(['--akten' => $f['rg'] . ',' . $f['maNeu'], '--nummer-von' => '999999', '--ausfuehren' => true]);

        $this->assertSame(1, $code);
        $this->assertSame($f['pB'], (int) $this->zeile($f['maNeu'])->rec_person_id);
    }

    public function test_anderer_mensch_an_einem_eintrag_bricht_ab(): void
    {
        $f = $this->fall();
        Capsule::table('rec_employees')->where('id', $f['maAlt'])->update(['birth_date' => '1980-01-01']);
        [$code, $aus] = $this->run_(['--akten' => $f['rg'] . ',' . $f['maNeu'], '--ausfuehren' => true]);

        $this->assertSame(1, $code);
        $this->assertStringContainsString((string) $f['maAlt'], $aus);
        $this->assertSame($f['pB'], (int) $this->zeile($f['maNeu'])->rec_person_id);
    }

    public function test_ungueltige_angaben_brechen_ab(): void
    {
        $f = $this->fall();
        $fremdTeam = $this->mensch(['rec_person_id' => $this->personMit(null), 'team_id' => 999]);
        $test = $this->mensch(['rec_person_id' => $this->personMit(null), 'is_test' => 1]);
        $ohne = $this->mensch(['rec_person_id' => null]);
        $stillPerson = $this->personMit(null);
        Capsule::table('rec_persons')->where('id', $stillPerson)->update(['merged_into_person_id' => $f['pA']]);
        $still = $this->mensch(['rec_person_id' => $stillPerson]);

        foreach ([
            'abc', (string) $f['rg'], $f['rg'] . ',999999', $f['rg'] . ',' . $fremdTeam, $f['rg'] . ',' . $test,
            $f['rg'] . ',' . $ohne, $f['rg'] . ',' . $still,
        ] as $akten) {
            [$code] = $this->run_(['--akten' => $akten, '--ausfuehren' => true]);
            $this->assertSame(1, $code, $akten);
        }
        $this->assertSame($f['pB'], (int) $this->zeile($f['maNeu'])->rec_person_id);
        $this->assertNull(Capsule::table('rec_persons')->find($f['pB'])->merged_into_person_id);
    }

    public function test_einzige_nummer_gewinnt_auch_am_juengeren_eintrag(): void
    {
        // Ohne diese Regel gewoenne die kleinste Kennung — und die einzige
        // Nummer bliebe am stillgelegten Eintrag gesperrt.
        $pAlt = $this->personMit(null);
        $pNeu = $this->personMit('+491700000005');
        $rg = $this->mensch(['rec_person_id' => $pAlt, 'company' => 'RG', 'phone' => '+491700000005']);
        $ma = $this->mensch(['rec_person_id' => $pNeu, 'company' => 'MA', 'phone' => '+491700000005']);
        [$code, $aus] = $this->run_(['--akten' => $rg . ',' . $ma, '--ausfuehren' => true]);

        $this->assertSame(0, $code, $aus);
        $this->assertSame($pNeu, (int) $this->zeile($rg)->rec_person_id);
        $this->assertSame($pNeu, (int) Capsule::table('rec_persons')->find($pAlt)->merged_into_person_id);
        $this->assertStringNotContainsString('gesperrt', $aus);
    }

    public function test_akte_ohne_personen_eintrag_wird_beim_namen_genannt(): void
    {
        $f = $this->fall();
        $ohne = $this->mensch(['rec_person_id' => null]);
        [$code, $aus] = $this->run_(['--akten' => $f['rg'] . ',' . $ohne, '--ausfuehren' => true]);

        $this->assertSame(1, $code);
        $this->assertStringContainsString('Ohne Personen-Eintrag: ' . $ohne, $aus);
    }

    public function test_ma_akte_die_eine_rg_schwester_bekommt_wird_wegen_lohn_genannt(): void
    {
        $f = $this->fall();
        [, $aus] = $this->run_(['--akten' => $f['rg'] . ',' . $f['maNeu']]);

        // maAlt hing schon bei der RG-Akte, maNeu bekommt sie erst jetzt.
        $this->assertMatchesRegularExpression('/Lohn[^\n]*: ' . $f['maNeu'] . '\./', $aus);
    }

    public function test_ohne_rg_akte_gibt_es_keinen_lohn_hinweis(): void
    {
        $pA = $this->personMit('+491700000007');
        $pB = $this->personMit(null);
        $a = $this->mensch(['rec_person_id' => $pA, 'company' => 'MA', 'personnel_number' => 'MA7']);
        $b = $this->mensch(['rec_person_id' => $pB, 'company' => 'MA', 'personnel_number' => 'MA8']);
        [, $aus] = $this->run_(['--akten' => $a . ',' . $b]);

        $this->assertStringNotContainsString('Lohn', $aus);
    }

    public function test_zwei_aktive_akten_mit_hauptsteuerklasse_werden_genannt(): void
    {
        $f = $this->fall();
        Capsule::table('rec_employees')->whereIn('id', [$f['rg'], $f['maNeu']])->update(['tax_class' => '1']);
        [, $aus] = $this->run_(['--akten' => $f['rg'] . ',' . $f['maNeu']]);
        $this->assertStringContainsString('Steuerklasse 1 bis 5', $aus);

        Capsule::table('rec_employees')->where('id', $f['maNeu'])->update(['tax_class' => '6']);
        [, $aus2] = $this->run_(['--akten' => $f['rg'] . ',' . $f['maNeu']]);
        $this->assertStringNotContainsString('Steuerklasse 1 bis 5', $aus2);
    }

    public function test_zwei_aktive_hauptarbeitgeber_werden_genannt(): void
    {
        $f = $this->fall();
        Capsule::table('rec_employees')->whereIn('id', [$f['rg'], $f['maNeu']])->update(['is_main_employer' => 1]);
        [, $aus] = $this->run_(['--akten' => $f['rg'] . ',' . $f['maNeu']]);

        $this->assertStringContainsString('Hauptarbeitgeber', $aus);
    }

    public function test_fremde_akte_mit_dem_marker_einer_beteiligten_bricht_ab(): void
    {
        $f = $this->fall();
        Capsule::table('rec_employees')->where('id', $f['maNeu'])->update(['person_key' => 'k2']);
        $aussen = $this->mensch(['rec_person_id' => $this->personMit(null), 'company' => 'MA', 'personnel_number' => 'MA9', 'person_key' => 'k2']);
        [$code, $aus] = $this->run_(['--akten' => $f['rg'] . ',' . $f['maNeu'], '--ausfuehren' => true]);

        $this->assertSame(1, $code);
        $this->assertStringContainsString((string) $aussen, $aus);
        $this->assertSame($f['pB'], (int) $this->zeile($f['maNeu'])->rec_person_id);
        $this->assertSame('k2', $this->zeile($f['maNeu'])->person_key);
    }

    public function test_verschiedene_marker_werden_einer(): void
    {
        $f = $this->fall();
        Capsule::table('rec_employees')->where('id', $f['maNeu'])->update(['person_key' => 'k2']);
        [$code, $aus] = $this->run_(['--akten' => $f['rg'] . ',' . $f['maNeu'], '--ausfuehren' => true]);

        $this->assertSame(0, $code, $aus);
        $keys = Capsule::table('rec_employees')->whereIn('id', [$f['rg'], $f['maAlt'], $f['maNeu']])->pluck('person_key')->unique();
        $this->assertCount(1, $keys);
        $this->assertContains($keys->first(), ['k1', 'k2']);
    }

    public function test_offene_einladung_am_stillgelegten_eintrag_wird_genannt(): void
    {
        $f = $this->fall();
        [, $ohne] = $this->run_(['--akten' => $f['rg'] . ',' . $f['maNeu']]);
        $this->assertStringNotContainsString('Einladung', $ohne);

        Capsule::table('rec_persons')->where('id', $f['pB'])->update(['invite_token_hash' => str_repeat('a', 64)]);
        [, $aus] = $this->run_(['--akten' => $f['rg'] . ',' . $f['maNeu']]);
        $this->assertMatchesRegularExpression('/Einladung[^\n]*' . $f['pB'] . '/', $aus);
    }

    public function test_gesperrtes_konto_am_bleibenden_eintrag_wird_genannt(): void
    {
        $f = $this->fall();
        Capsule::table('rec_persons')->where('id', $f['pA'])->update(['password_hash' => 'x']);
        [, $ohne] = $this->run_(['--akten' => $f['rg'] . ',' . $f['maNeu']]);
        $this->assertStringNotContainsString('Konto ist gesperrt', $ohne);

        Capsule::table('rec_persons')->where('id', $f['pA'])->update(['locked_at' => now()]);
        [, $aus] = $this->run_(['--akten' => $f['rg'] . ',' . $f['maNeu']]);
        $this->assertStringContainsString('Konto ist gesperrt', $aus);
    }

    public function test_nur_eine_wirklich_andere_nummer_gilt_als_abweichend(): void
    {
        $f = $this->fall();
        Capsule::table('rec_employees')->where('id', $f['maNeu'])->update(['phone' => null]);
        [, $leer] = $this->run_(['--akten' => $f['rg'] . ',' . $f['maNeu']]);
        $this->assertStringNotContainsString('abweicht', $leer);

        Capsule::table('rec_employees')->where('id', $f['maNeu'])->update(['phone' => '+491700000099']);
        [, $aus] = $this->run_(['--akten' => $f['rg'] . ',' . $f['maNeu']]);
        $this->assertMatchesRegularExpression('/abweicht: ' . $f['maNeu'] . ' /', $aus);
    }

    public function test_ohne_konto_und_nummer_gewinnt_die_kleinste_kennung(): void
    {
        $pA = $this->personMit(null);
        $pB = $this->personMit(null);
        $a = $this->mensch(['rec_person_id' => $pA, 'company' => 'RG']);
        $b = $this->mensch(['rec_person_id' => $pB, 'company' => 'MA']);
        [$code, $aus] = $this->run_(['--akten' => $b . ',' . $a, '--ausfuehren' => true]);

        $this->assertSame(0, $code, $aus);
        $this->assertSame($pA, (int) $this->zeile($b)->rec_person_id);
    }

    public function test_ausgabe_sagt_dass_die_akten_ab_jetzt_zusammengehoeren(): void
    {
        $f = $this->fall();
        [, $aus] = $this->run_(['--akten' => $f['rg'] . ',' . $f['maNeu']]);

        $this->assertStringContainsString('Ab dann', $aus);
    }

    public function test_scheitert_der_akten_verlauf_wird_nichts_festgeschrieben(): void
    {
        $f = $this->fall();
        Capsule::connection()->statement("CREATE TRIGGER rec_test_verlauf BEFORE INSERT ON rec_employee_field_changes BEGIN SELECT RAISE(ABORT, 'zu'); END");
        try {
            [$code, $aus] = $this->run_(['--akten' => $f['rg'] . ',' . $f['maNeu'], '--ausfuehren' => true]);
        } finally {
            Capsule::connection()->statement('DROP TRIGGER rec_test_verlauf');
        }

        $this->assertSame(1, $code);
        $this->assertStringContainsString('nichts geschrieben', $aus);
        $this->assertSame($f['pB'], (int) $this->zeile($f['maNeu'])->rec_person_id);
        $this->assertNull(Capsule::table('rec_persons')->find($f['pB'])->merged_into_person_id);
    }

    public function test_stillgelegte_akten_zaehlen_weder_als_doppelt_noch_fuer_den_lohn(): void
    {
        $f = $this->fall();
        Capsule::table('rec_employees')->where('id', $f['maNeu'])->update(['is_active' => 0]);
        [, $aus] = $this->run_(['--akten' => $f['rg'] . ',' . $f['maNeu']]);

        $this->assertStringNotContainsString('AKTIVE Akten in derselben Firma', $aus);
        $this->assertStringNotContainsString('Lohn', $aus);
    }

    public function test_schon_zusammengelegt_aendert_nichts(): void
    {
        $f = $this->fall();
        $this->run_(['--akten' => $f['rg'] . ',' . $f['maNeu'], '--ausfuehren' => true]);
        $n = Capsule::table('rec_employee_field_changes')->count();
        [$code, $aus] = $this->run_(['--akten' => $f['rg'] . ',' . $f['maNeu'], '--ausfuehren' => true]);

        $this->assertSame(0, $code);
        $this->assertStringContainsString('schon', $aus);
        $this->assertSame($n, Capsule::table('rec_employee_field_changes')->count());
    }

    public function test_drei_eintraege_werden_in_einem_lauf_zusammengelegt(): void
    {
        $f = $this->fall();
        $pC = $this->personMit(null);
        $dritte = $this->mensch(['rec_person_id' => $pC, 'company' => 'MA', 'personnel_number' => 'MA3']);
        [$code, $aus] = $this->run_(['--akten' => $f['rg'] . ',' . $f['maNeu'] . ',' . $dritte, '--ausfuehren' => true]);

        $this->assertSame(0, $code, $aus);
        $this->assertSame($f['pA'], (int) $this->zeile($dritte)->rec_person_id);
        $this->assertSame($f['pA'], (int) $this->zeile($f['maNeu'])->rec_person_id);
        $this->assertSame($f['pA'], (int) Capsule::table('rec_persons')->find($pC)->merged_into_person_id);
    }

    public function test_anhang_am_stillgelegten_eintrag_wird_genannt(): void
    {
        $f = $this->fall();
        Capsule::table('rec_test_person_anhang')->insert(['rec_person_id' => $f['pB']]);
        [, $aus] = $this->run_(['--akten' => $f['rg'] . ',' . $f['maNeu']]);

        $this->assertMatchesRegularExpression('/rec_test_person_anhang\D+1/', $aus);
    }

    public function test_fehler_beim_schreiben_rollt_alles_zurueck_ohne_rohtext(): void
    {
        $f = $this->fall();
        $pC = $this->personMit(null);
        $dritte = $this->mensch(['rec_person_id' => $pC, 'company' => 'MA', 'personnel_number' => 'MA3']);
        // Der Fehler kommt beim ZWEITEN Verlierer — der erste muss zurueckrollen.
        Capsule::connection()->statement("CREATE TRIGGER rec_test_sperre BEFORE UPDATE ON rec_persons WHEN OLD.id = {$pC} BEGIN SELECT RAISE(ABORT, 'geheim'); END");
        try {
            [$code, $aus] = $this->run_(['--akten' => $f['rg'] . ',' . $f['maNeu'] . ',' . $dritte, '--ausfuehren' => true]);
        } finally {
            Capsule::connection()->statement('DROP TRIGGER rec_test_sperre');
        }

        $this->assertSame(1, $code);
        $this->assertStringContainsString('nichts geschrieben', $aus);
        $this->assertStringNotContainsString('geheim', $aus);
        $this->assertSame($f['pB'], (int) $this->zeile($f['maNeu'])->rec_person_id);
        $this->assertNull(Capsule::table('rec_persons')->find($f['pB'])->merged_into_person_id);
        $this->assertSame(0, Capsule::table('rec_employee_field_changes')->count());
    }
}

final class PersonenZusammenlegenFakeLaravel extends Container
{
    public function runningUnitTests(): bool
    {
        return true;
    }
}
