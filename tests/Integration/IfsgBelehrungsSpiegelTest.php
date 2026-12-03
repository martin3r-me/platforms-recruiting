<?php

namespace Platform\Recruiting\Tests\Integration;

use Illuminate\Container\Container;
use Illuminate\Database\Capsule\Manager as Capsule;
use PHPUnit\Framework\TestCase;
use Platform\Recruiting\Console\Commands\IfsgBelehrungAbgleich;
use Platform\Recruiting\Models\RecEmployee;
use Platform\Recruiting\Services\AktenVerlauf;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\BufferedOutput;

/**
 * Die Felder "IfSG-Belehrung am / gueltig bis" stehen in beiden Akten eines
 * Menschen gleich (03.12.2026): beim Speichern ueber den Beobachter, fuer den
 * Bestand ueber recruiting:ifsg-belehrung-abgleich. Spaeteres gewinnt, der
 * eigene IfSG-Vertrag der Zielakte zaehlt mit, kein Export-Marker am Ziel.
 */
class IfsgBelehrungsSpiegelTest extends TestCase
{
    use SpiegelHarness {
        setUp as spiegelSetUp;
    }

    private const AM = 'infection_protection_instructed_at';
    private const BIS = 'infection_protection_valid_until';

    public static function setUpBeforeClass(): void
    {
        self::baueWelt(true, ['2026_12_02_000001_create_rec_employee_field_changes']);
        Capsule::schema()->create('rec_contract_templates', function ($t) {
            $t->increments('id');
            $t->string('code');
        });
        Capsule::schema()->create('rec_contracts', function ($t) {
            $t->increments('id');
            $t->integer('rec_applicant_id');
            $t->integer('rec_contract_template_id');
            $t->dateTime('signed_at')->nullable();
        });
        Capsule::table('rec_contract_templates')->insert([['id' => 1, 'code' => 'IFSG']]);
    }

    protected function setUp(): void
    {
        $this->spiegelSetUp();
        Capsule::table('rec_employee_field_changes')->delete();
        Capsule::table('rec_contracts')->delete();
        AktenVerlauf::vergiss();
    }

    private function vertrag(int $bewerber, string $am): void
    {
        Capsule::table('rec_contracts')->insert(['rec_applicant_id' => $bewerber, 'rec_contract_template_id' => 1, 'signed_at' => $am]);
    }

    /** @return array{0:?string, 1:?string} */
    private function felder(int $akte): array
    {
        $z = $this->zeile($akte);

        return [
            $z->{self::AM} !== null ? substr((string) $z->{self::AM}, 0, 10) : null,
            $z->{self::BIS} !== null ? substr((string) $z->{self::BIS}, 0, 10) : null,
        ];
    }

    /** @return array{0: int, 1: string} */
    private function abgleich(array $options = []): array
    {
        $command = new IfsgBelehrungAbgleich();
        $command->setLaravel(new IfsgSpiegelFakeLaravel());
        $output = new BufferedOutput();
        $code = $command->run(new ArrayInput($options, $command->getDefinition()), $output);

        return [$code, $output->fetch()];
    }

    // ---------------------------------------------------------------- beim Speichern

    public function test_hr_eintrag_landet_in_der_leeren_anderen_akte_ohne_marker_dort(): void
    {
        $p = $this->person();
        $rg = $this->akte(['rec_person_id' => $p]);
        $ma = $this->akte(['rec_person_id' => $p]);

        RecEmployee::find($rg)->update([self::AM => '2026-11-20', self::BIS => '2028-11-20']);

        $this->assertSame(['2026-11-20', '2028-11-20'], $this->felder($ma));
        $this->assertNotNull($this->zeile($rg)->zas_changed_at, 'die geaenderte Akte geht an ZAS');
        $this->assertNull($this->zeile($ma)->zas_changed_at, 'die andere nicht — ZAS verknuepft selbst');

        $v = Capsule::table('rec_employee_field_changes')->where('rec_employee_id', $ma)->get();
        $this->assertCount(2, $v, 'beide Felder stehen im Verlauf der anderen Akte');
        $this->assertSame(['spiegel'], $v->pluck('source')->unique()->values()->all());
    }

    public function test_spaeteres_datum_ersetzt_das_fruehere_der_anderen_akte(): void
    {
        $p = $this->person();
        $rg = $this->akte(['rec_person_id' => $p]);
        $ma = $this->akte(['rec_person_id' => $p, self::AM => '2024-05-01', self::BIS => '2026-05-01']);

        RecEmployee::find($rg)->update([self::AM => '2026-11-20', self::BIS => '2028-11-20']);

        $this->assertSame(['2026-11-20', '2028-11-20'], $this->felder($ma));
    }

    public function test_spaeteres_datum_der_anderen_akte_bleibt_stehen(): void
    {
        $p = $this->person();
        $rg = $this->akte(['rec_person_id' => $p]);
        $ma = $this->akte(['rec_person_id' => $p, self::AM => '2027-01-10', self::BIS => '2029-01-10']);

        RecEmployee::find($rg)->update([self::AM => '2026-11-20', self::BIS => '2028-11-20']);

        $this->assertSame(['2027-01-10', '2029-01-10'], $this->felder($ma));
        $this->assertCount(0, Capsule::table('rec_employee_field_changes')->where('rec_employee_id', $ma)->get());
    }

    /** Beide Akten liefen gleich: dann wandert auch eine Korrektur NACH UNTEN mit (Tippfehler 2029 -> 2028). */
    public function test_korrektur_nach_unten_wandert_mit_wenn_beide_gleich_liefen(): void
    {
        $p = $this->person();
        $rg = $this->akte(['rec_person_id' => $p, self::AM => '2026-11-20', self::BIS => '2029-11-20']);
        $ma = $this->akte(['rec_person_id' => $p, self::AM => '2026-11-20', self::BIS => '2029-11-20']);

        RecEmployee::find($rg)->update([self::BIS => '2028-11-20']);

        $this->assertSame(['2026-11-20', '2028-11-20'], $this->felder($ma));
    }

    /** Tippfehler eingetragen (wandert mit), dann geleert: ohne Mitleeren ginge der Fehler weiter an ZAS. */
    public function test_leeren_wandert_mit_wenn_beide_gleich_liefen(): void
    {
        $p = $this->person();
        $rg = $this->akte(['rec_person_id' => $p]);
        $ma = $this->akte(['rec_person_id' => $p]);
        RecEmployee::find($rg)->update([self::AM => '2026-11-20', self::BIS => '2030-11-20']);
        $this->assertSame(['2026-11-20', '2030-11-20'], $this->felder($ma));

        RecEmployee::find($rg)->update([self::AM => null, self::BIS => null]);

        $this->assertSame([null, null], $this->felder($ma));
    }

    public function test_leeren_laesst_einen_anderen_stand_der_anderen_akte_stehen(): void
    {
        $p = $this->person();
        $rg = $this->akte(['rec_person_id' => $p, self::AM => '2024-01-01', self::BIS => '2026-01-01']);
        $ma = $this->akte(['rec_person_id' => $p, self::AM => '2026-11-20', self::BIS => '2028-11-20']);

        RecEmployee::find($rg)->update([self::AM => null, self::BIS => null]);

        $this->assertSame(['2026-11-20', '2028-11-20'], $this->felder($ma));
    }

    /** Quelle war vorher gefuellt, Ziel weicht ab und endet spaeter: bleibt (kein stilles Ueberschreiben). */
    public function test_abweichender_spaeterer_stand_bleibt_auch_bei_korrektur_der_quelle(): void
    {
        $p = $this->person();
        $rg = $this->akte(['rec_person_id' => $p, self::AM => '2026-11-20', self::BIS => '2029-11-20']);
        $ma = $this->akte(['rec_person_id' => $p, self::AM => '2027-01-10', self::BIS => '2029-01-10']);

        RecEmployee::find($rg)->update([self::BIS => '2028-11-20']);

        $this->assertSame(['2027-01-10', '2029-01-10'], $this->felder($ma));
    }

    /** Ein halbes Paar wuerde in der anderen Akte aus deren altem Vertrag ergaenzt — es wandert nicht. */
    public function test_halbes_paar_wandert_nicht_in_eine_leere_akte(): void
    {
        $p = $this->person();
        $rg = $this->akte(['rec_person_id' => $p]);
        $ma = $this->akte(['rec_person_id' => $p, 'rec_applicant_id' => 72]);
        $this->vertrag(72, '2025-06-01 09:00:00');

        RecEmployee::find($rg)->update([self::AM => '2026-11-20']);

        $this->assertSame([null, null], $this->felder($ma));
        // Beide Akten schicken weiter dasselbe an ZAS.
        $stand = new \Platform\Recruiting\Services\IfsgBelehrungsStand();
        $a = $stand->fuer(RecEmployee::find($rg));
        $b = $stand->fuer(RecEmployee::find($ma));
        $this->assertSame([$a['am'], $a['bis']], [$b['am'], $b['bis']]);
        $this->assertSame('2026-11-20', $a['am']);
    }

    public function test_gleiches_ende_vollstaendig_bleibt_halb_wird_ergaenzt(): void
    {
        $p = $this->person();
        $rg = $this->akte(['rec_person_id' => $p]);
        $voll = $this->akte(['rec_person_id' => $p, self::AM => '2026-10-01', self::BIS => '2028-11-20']);
        $halb = $this->akte(['rec_person_id' => $p, self::BIS => '2028-11-20']);

        RecEmployee::find($rg)->update([self::AM => '2026-11-20', self::BIS => '2028-11-20']);

        $this->assertSame(['2026-10-01', '2028-11-20'], $this->felder($voll), 'gleich spaet und vollstaendig: bleibt');
        $this->assertSame(['2026-11-20', '2028-11-20'], $this->felder($halb), 'gleich spaet, aber halb: wird ergaenzt');
    }

    public function test_vertrag_mit_gleichem_ende_haelt_nicht_auf(): void
    {
        $p = $this->person();
        $rg = $this->akte(['rec_person_id' => $p]);
        $ma = $this->akte(['rec_person_id' => $p, 'rec_applicant_id' => 73]);
        $this->vertrag(73, '2026-11-20 09:00:00');           // endet 20.11.2028

        RecEmployee::find($rg)->update([self::AM => '2026-11-20', self::BIS => '2028-11-20']);

        $this->assertSame(['2026-11-20', '2028-11-20'], $this->felder($ma));
    }

    public function test_verlauf_nennt_alten_und_neuen_wert_richtig_herum(): void
    {
        $p = $this->person();
        $rg = $this->akte(['rec_person_id' => $p]);
        $ma = $this->akte(['rec_person_id' => $p, self::AM => '2024-05-01', self::BIS => '2026-05-01']);

        RecEmployee::find($rg)->update([self::AM => '2026-11-20', self::BIS => '2028-11-20']);

        $v = Capsule::table('rec_employee_field_changes')->where('rec_employee_id', $ma)->get()->keyBy('field');
        $this->assertStringStartsWith('2026-05-01', (string) $v[self::BIS]->old_value);
        $this->assertStringStartsWith('2028-11-20', (string) $v[self::BIS]->new_value);
        $this->assertStringStartsWith('2024-05-01', (string) $v[self::AM]->old_value);
    }

    public function test_akte_ohne_person_zeile_bekommt_den_eintrag_auch(): void
    {
        $p = $this->person();
        $rg = $this->akte(['rec_person_id' => $p, 'person_key' => 'k-sp-1', 'phone' => '+4917012345678']);
        $ohne = $this->akte(['person_key' => 'k-sp-1', 'phone' => '+4917012345678']);

        RecEmployee::find($rg)->update([self::AM => '2026-11-20', self::BIS => '2028-11-20']);

        $this->assertSame(['2026-11-20', '2028-11-20'], $this->felder($ohne));
    }

    /** Gilt der eigene IfSG-Vertrag der Zielakte laenger, bleibt ihr Feld leer — es gilt ohnehin der Vertrag. */
    public function test_laengerer_eigener_vertrag_der_anderen_akte_bleibt_unberuehrt(): void
    {
        $p = $this->person();
        $rg = $this->akte(['rec_person_id' => $p]);
        $ma = $this->akte(['rec_person_id' => $p, 'rec_applicant_id' => 70]);
        $this->vertrag(70, '2026-06-01 09:00:00');           // gilt bis 01.06.2028

        RecEmployee::find($rg)->update([self::AM => '2025-03-01', self::BIS => '2027-03-01']);
        $this->assertSame([null, null], $this->felder($ma));

        // Endet die neue Belehrung spaeter als der Vertrag, wird uebernommen.
        RecEmployee::find($rg)->update([self::AM => '2026-12-01', self::BIS => '2028-12-01']);
        $this->assertSame(['2026-12-01', '2028-12-01'], $this->felder($ma));
    }

    public function test_die_felder_wandern_immer_als_paar(): void
    {
        $p = $this->person();
        $rg = $this->akte(['rec_person_id' => $p, self::AM => '2026-11-20']);
        $ma = $this->akte(['rec_person_id' => $p, self::AM => '2026-11-20']);

        RecEmployee::find($rg)->update([self::BIS => '2028-11-20']);

        $this->assertSame(['2026-11-20', '2028-11-20'], $this->felder($ma));
    }

    public function test_test_akte_und_fremde_person_bleiben_unberuehrt(): void
    {
        $p = $this->person();
        $rg = $this->akte(['rec_person_id' => $p]);
        $test = $this->akte(['rec_person_id' => $p, 'is_test' => 1]);
        $fremd = $this->akte(['rec_person_id' => $this->person()]);

        RecEmployee::find($rg)->update([self::AM => '2026-11-20', self::BIS => '2028-11-20']);

        $this->assertSame([null, null], $this->felder($test));
        $this->assertSame([null, null], $this->felder($fremd));
    }

    public function test_keine_rueckkopplung_andere_aenderung_loest_nichts_aus(): void
    {
        $p = $this->person();
        $rg = $this->akte(['rec_person_id' => $p, self::AM => '2026-11-20', self::BIS => '2028-11-20']);
        $ma = $this->akte(['rec_person_id' => $p, self::AM => '2024-01-01', self::BIS => '2026-01-01']);

        RecEmployee::find($rg)->update(['birth_place' => 'Bonn']);   // kein Belehrungsfeld geaendert

        $this->assertSame(['2024-01-01', '2026-01-01'], $this->felder($ma), 'Bestand gleicht nur der Abgleich-Befehl an');
    }

    // ---------------------------------------------------------------- Bestand

    public function test_abgleich_ohne_schreiben_listet_nur(): void
    {
        $p = $this->person();
        $rg = $this->akte(['rec_person_id' => $p, 'personnel_number' => 'RG1', self::AM => '2026-11-20', self::BIS => '2028-11-20']);
        $ma = $this->akte(['rec_person_id' => $p, 'personnel_number' => 'MA1']);

        [$code, $aus] = $this->abgleich();

        $this->assertSame(0, $code);
        $this->assertStringContainsString("Quelle #{$rg} (RG1)", $aus);
        $this->assertStringContainsString("#{$ma} (MA1)", $aus);
        $this->assertStringContainsString('Personen, bei denen geschrieben wuerde: 1', $aus);
        $this->assertStringContainsString('nichts geschrieben', $aus);
        $this->assertSame([null, null], $this->felder($ma));
    }

    public function test_abgleich_schreibt_spaeteres_ohne_marker_mit_verlauf(): void
    {
        $p = $this->person();
        $rg = $this->akte(['rec_person_id' => $p, self::AM => '2024-05-01', self::BIS => '2026-05-01']);
        $ma = $this->akte(['rec_person_id' => $p, self::AM => '2026-11-20', self::BIS => '2028-11-20']);
        $leer = $this->akte(['rec_person_id' => $p]);

        [, $aus] = $this->abgleich(['--schreiben' => true]);

        $this->assertStringContainsString('Akten geschrieben: 2', $aus);
        $this->assertSame(['2026-11-20', '2028-11-20'], $this->felder($rg));
        $this->assertSame(['2026-11-20', '2028-11-20'], $this->felder($leer));
        $this->assertSame(['2026-11-20', '2028-11-20'], $this->felder($ma), 'die Quelle bleibt');
        foreach ([$rg, $ma, $leer] as $akte) {
            $this->assertNull($this->zeile($akte)->zas_changed_at, "Akte {$akte}: kein Export-Marker");
        }
        $this->assertSame(['abgleich'], Capsule::table('rec_employee_field_changes')->where('rec_employee_id', $rg)->pluck('source')->unique()->values()->all());

        // Zweiter Lauf: nichts mehr zu tun.
        [, $nochmal] = $this->abgleich(['--schreiben' => true]);
        $this->assertStringContainsString('Personen angeglichen: 0', $nochmal);
        $this->assertStringContainsString('Akten geschrieben: 0', $nochmal);
    }

    public function test_abgleich_laesst_inaktive_test_und_vertragsakten(): void
    {
        $p = $this->person();
        $this->akte(['rec_person_id' => $p, self::AM => '2025-03-01', self::BIS => '2027-03-01']);
        $inaktiv = $this->akte(['rec_person_id' => $p, 'is_active' => 0]);
        $test = $this->akte(['rec_person_id' => $p, 'is_test' => 1]);
        $vertrag = $this->akte(['rec_person_id' => $p, 'rec_applicant_id' => 71]);
        $this->vertrag(71, '2026-06-01 09:00:00');           // gilt laenger als 03/2027

        [, $aus] = $this->abgleich(['--schreiben' => true]);

        $this->assertSame([null, null], $this->felder($inaktiv));
        $this->assertSame([null, null], $this->felder($test));
        $this->assertSame([null, null], $this->felder($vertrag));
        $this->assertStringContainsString('Akten geschrieben: 0', $aus);
        $this->assertStringContainsString('Akten unveraendert gelassen: 1', $aus);
    }

    public function test_abgleich_nimmt_kein_halbes_paar_als_quelle_und_setzt_kein_updated_at(): void
    {
        $p = $this->person();
        $this->akte(['rec_person_id' => $p, self::AM => '2027-06-01']);                                  // halb, endet rechnerisch am spaetesten
        $voll = $this->akte(['rec_person_id' => $p, self::AM => '2026-11-20', self::BIS => '2028-11-20']);
        $leer = $this->akte(['rec_person_id' => $p, 'updated_at' => '2026-01-01 00:00:00']);

        $this->abgleich(['--schreiben' => true]);

        $this->assertSame(['2026-11-20', '2028-11-20'], $this->felder($leer));
        $this->assertSame(['2026-11-20', '2028-11-20'], $this->felder($voll));
        $this->assertSame('2026-01-01 00:00:00', (string) $this->zeile($leer)->updated_at);
    }

    public function test_abgleich_nimmt_eine_ausgeschiedene_akte_als_quelle(): void
    {
        $p = $this->person();
        $this->akte(['rec_person_id' => $p, 'is_active' => 0, self::AM => '2026-11-20', self::BIS => '2028-11-20']);
        $aktiv = $this->akte(['rec_person_id' => $p]);

        $this->abgleich(['--schreiben' => true]);

        $this->assertSame(['2026-11-20', '2028-11-20'], $this->felder($aktiv));
    }
}

final class IfsgSpiegelFakeLaravel extends Container
{
    public function runningUnitTests(): bool
    {
        return true;
    }
}
