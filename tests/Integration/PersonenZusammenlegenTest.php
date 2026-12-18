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
