<?php

namespace Platform\Recruiting\Tests\Integration;

use Illuminate\Container\Container;
use Illuminate\Database\Capsule\Manager as Capsule;
use PHPUnit\Framework\TestCase;
use Platform\Recruiting\Console\Commands\AktenZusammenfuehren;
use Platform\Recruiting\Services\AktenVerlauf;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\BufferedOutput;

/**
 * recruiting:akten-zusammenfuehren (Sebastian 18.12.2026): derselbe Mensch
 * hat in DERSELBEN Firma zwei Akten. Eine bleibt, die andere wird
 * stillgelegt; nichts wird geloescht, nichts geht an ZAS.
 */
class AktenZusammenfuehrenTest extends TestCase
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
        Capsule::schema()->create('rec_test_anhang', function ($t) {
            $t->increments('id');
            $t->unsignedBigInteger('rec_employee_id');
        });
    }

    protected function setUp(): void
    {
        $this->weltLeeren();
        Capsule::table('rec_employee_field_changes')->delete();
        Capsule::table('rec_employee_hr_data')->delete();
        Capsule::table('rec_test_anhang')->delete();
        AktenVerlauf::vergiss();
    }

    /** @return array{0: int, 1: string} */
    private function run_(array $options): array
    {
        $command = new AktenZusammenfuehren();
        $command->setLaravel(new AktenZusammenfuehrenFakeLaravel());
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

    /** Der Fall vom 18.12.: alte ZAS-Akte + MA-Akte an Person A, neue Akte aus der Bewerbung an Person B. */
    private function fall(array $alt = [], array $neu = []): array
    {
        $pAlt = $this->personMit('+491700000001');
        $pNeu = $this->personMit('+491700000002');
        $basis = ['first_name' => 'Kim', 'last_name' => 'Beispiel', 'birth_date' => '1990-05-04', 'company' => 'RG', 'personnel_number' => 'RG100'];
        $weg = $this->akte(array_merge($basis, ['rec_person_id' => $pAlt, 'phone' => '+491700000001', 'person_key' => 'k-alt', 'iban' => 'DE02120300000000202051', 'steuer_id' => '12345678911', 'city' => 'Koeln'], $alt));
        $ma = $this->akte(array_merge($basis, ['rec_person_id' => $pAlt, 'phone' => '+491700000001', 'person_key' => 'k-alt', 'company' => 'MA', 'personnel_number' => 'MA200']));
        $bleibt = $this->akte(array_merge($basis, ['rec_person_id' => $pNeu, 'phone' => '+491700000002', 'city' => 'Bonn'], $neu));

        return compact('pAlt', 'pNeu', 'weg', 'ma', 'bleibt');
    }

    public function test_ohne_ausfuehren_wird_nichts_geschrieben(): void
    {
        $f = $this->fall();
        [$code, $aus] = $this->run_(['--bleibt' => (string) $f['bleibt'], '--weg' => (string) $f['weg']]);

        $this->assertSame(0, $code);
        $this->assertStringContainsString('Probelauf', $aus);
        $this->assertStringContainsString('iban', $aus);
        $this->assertSame(1, (int) $this->zeile($f['weg'])->is_active);
        $this->assertNull($this->zeile($f['bleibt'])->iban);
        $this->assertSame($f['pAlt'], (int) $this->zeile($f['weg'])->rec_person_id);
        $this->assertNull(Capsule::table('rec_persons')->find($f['pAlt'])->merged_into_person_id);
        $this->assertSame(0, Capsule::table('rec_employee_field_changes')->count());
    }

    public function test_ausfuehren_fuellt_nur_leere_felder_und_ueberschreibt_nichts(): void
    {
        $f = $this->fall();
        [$code, $aus] = $this->run_(['--bleibt' => (string) $f['bleibt'], '--weg' => (string) $f['weg'], '--ausfuehren' => true]);

        $this->assertSame(0, $code, $aus);
        $b = $this->zeile($f['bleibt']);
        $this->assertSame('DE02120300000000202051', $b->iban);
        $this->assertSame('12345678911', $b->steuer_id);
        $this->assertSame('Bonn', $b->city, 'ein gefuellter Wert der bleibenden Akte wird nie ueberschrieben');
        $this->assertStringContainsString('city', $aus, 'der Widerspruch wird genannt');
        $this->assertStringNotContainsString('Koeln', $aus, 'Inhalte gehoeren nicht in die Ausgabe');
        $this->assertStringNotContainsString('Beispiel', $aus, 'Namen gehoeren nicht in die Ausgabe');
    }

    public function test_kennungen_und_nummern_werden_nie_uebertragen(): void
    {
        $f = $this->fall(['portal_token' => 'tok-alt', 'uuid' => 'uuid-alt'], ['personnel_number' => 'RG100']);
        $this->run_(['--bleibt' => (string) $f['bleibt'], '--weg' => (string) $f['weg'], '--ausfuehren' => true]);

        $b = $this->zeile($f['bleibt']);
        $this->assertNotSame('uuid-alt', $b->uuid);
        $this->assertNotSame('tok-alt', $b->portal_token);
        $this->assertSame('+491700000002', $b->phone, 'die aktuelle Nummer bleibt');
        $this->assertSame('RG100', $b->personnel_number);
    }

    public function test_felder_mit_folgen_werden_nur_genannt_nicht_uebernommen(): void
    {
        $f = $this->fall(['infection_protection_valid_until' => '2027-01-01', 'tax_class' => '1', 'is_main_employer' => 1]);
        [, $aus] = $this->run_(['--bleibt' => (string) $f['bleibt'], '--weg' => (string) $f['weg'], '--ausfuehren' => true]);

        $b = $this->zeile($f['bleibt']);
        $this->assertNull($b->infection_protection_valid_until, 'leer heisst dort: aus dem Vertrag dieser Akte rechnen');
        $this->assertNull($b->tax_class);
        $this->assertNull($b->is_main_employer);
        foreach (['infection_protection_valid_until', 'tax_class', 'is_main_employer'] as $feld) {
            $this->assertStringContainsString($feld, $aus);
        }
    }

    public function test_ein_nein_der_alten_akte_ist_ein_wert_und_wird_uebernommen(): void
    {
        $f = $this->fall(['has_car' => 0]);
        Capsule::table('rec_employees')->where('id', $f['bleibt'])->update(['has_car' => null]);
        $this->run_(['--bleibt' => (string) $f['bleibt'], '--weg' => (string) $f['weg'], '--ausfuehren' => true]);

        $this->assertSame(0, (int) $this->zeile($f['bleibt'])->has_car);
        $this->assertNotNull($this->zeile($f['bleibt'])->has_car);
    }

    public function test_fehlende_nummer_und_personalnummer_werden_nicht_aus_der_alten_akte_geholt(): void
    {
        // Die Handynummer regelt der Personen-Eintrag, die Personalnummer ZAS.
        $f = $this->fall([], ['phone' => null, 'personnel_number' => null]);
        [, $aus] = $this->run_(['--bleibt' => (string) $f['bleibt'], '--weg' => (string) $f['weg'], '--ausfuehren' => true]);

        $this->assertNull($this->zeile($f['bleibt'])->phone);
        $this->assertNull($this->zeile($f['bleibt'])->personnel_number);
        $this->assertStringNotContainsString('+4917', $aus, 'keine Nummern in der Ausgabe');
    }

    public function test_ausfuehren_setzt_keinen_export_marker(): void
    {
        $f = $this->fall();
        $this->run_(['--bleibt' => (string) $f['bleibt'], '--weg' => (string) $f['weg'], '--ausfuehren' => true]);

        foreach (['bleibt', 'weg', 'ma'] as $k) {
            $this->assertNull($this->zeile($f[$k])->zas_changed_at, "Akte {$k} darf nicht in den ZAS-Export laufen");
        }
    }

    public function test_offener_marker_der_alten_akte_wird_geloescht(): void
    {
        $f = $this->fall(['zas_changed_at' => '2026-12-01 10:00:00']);
        $this->run_(['--bleibt' => (string) $f['bleibt'], '--weg' => (string) $f['weg'], '--ausfuehren' => true]);

        $this->assertNull($this->zeile($f['weg'])->zas_changed_at, 'sonst ginge die alte Akte bei einer Reaktivierung an ZAS');
    }

    public function test_alte_akte_wird_stillgelegt_und_nicht_geloescht(): void
    {
        $f = $this->fall();
        $this->run_(['--bleibt' => (string) $f['bleibt'], '--weg' => (string) $f['weg'], '--ausfuehren' => true]);

        $w = $this->zeile($f['weg']);
        $this->assertNotNull($w);
        $this->assertSame(0, (int) $w->is_active);
        $this->assertSame('DE02120300000000202051', $w->iban, 'die alte Akte behaelt ihre Daten');
        $this->assertSame(1, (int) $this->zeile($f['bleibt'])->is_active);
        $this->assertSame(1, (int) $this->zeile($f['ma'])->is_active, 'die Akte der anderen Firma bleibt aktiv');
    }

    public function test_person_der_bleibenden_akte_gewinnt_und_nimmt_alle_akten_mit(): void
    {
        $f = $this->fall();
        $this->run_(['--bleibt' => (string) $f['bleibt'], '--weg' => (string) $f['weg'], '--ausfuehren' => true]);

        foreach (['bleibt', 'weg', 'ma'] as $k) {
            $this->assertSame($f['pNeu'], (int) $this->zeile($f[$k])->rec_person_id, "Akte {$k}");
        }
        $this->assertSame($f['pNeu'], (int) Capsule::table('rec_persons')->find($f['pAlt'])->merged_into_person_id);
        $this->assertNull(Capsule::table('rec_persons')->find($f['pNeu'])->merged_into_person_id);
        $this->assertSame('+491700000002', Capsule::table('rec_persons')->find($f['pNeu'])->phone);
        $keys = array_unique([$this->zeile($f['bleibt'])->person_key, $this->zeile($f['weg'])->person_key, $this->zeile($f['ma'])->person_key]);
        $this->assertCount(1, $keys);
        $this->assertNotNull($keys[0]);
    }

    public function test_hat_nur_die_andere_person_eine_nummer_gewinnt_sie(): void
    {
        // Der haeufige ZAS-Fall: die lebendige Akte haengt an einem Eintrag
        // OHNE Nummer, weil die Nummer schon am anderen Eintrag liegt.
        $f = $this->fall();
        Capsule::table('rec_persons')->where('id', $f['pNeu'])->update(['phone' => null]);
        $this->run_(['--bleibt' => (string) $f['bleibt'], '--weg' => (string) $f['weg'], '--ausfuehren' => true]);

        $this->assertSame($f['pAlt'], (int) $this->zeile($f['bleibt'])->rec_person_id);
        $this->assertSame($f['pAlt'], (int) Capsule::table('rec_persons')->find($f['pNeu'])->merged_into_person_id);
        $this->assertSame('+491700000001', Capsule::table('rec_persons')->find($f['pAlt'])->phone);
    }

    public function test_person_mit_konto_gewinnt(): void
    {
        $f = $this->fall();
        Capsule::table('rec_persons')->where('id', $f['pAlt'])->update(['password_hash' => 'x']);
        $this->run_(['--bleibt' => (string) $f['bleibt'], '--weg' => (string) $f['weg'], '--ausfuehren' => true]);

        $this->assertSame($f['pAlt'], (int) $this->zeile($f['bleibt'])->rec_person_id);
        $this->assertSame('x', Capsule::table('rec_persons')->find($f['pAlt'])->password_hash, 'ein bestehendes Konto geht nie verloren');
    }

    public function test_zwei_konten_bricht_ab_und_schreibt_nichts(): void
    {
        $f = $this->fall();
        Capsule::table('rec_persons')->whereIn('id', [$f['pAlt'], $f['pNeu']])->update(['password_hash' => 'x']);
        [$code, $aus] = $this->run_(['--bleibt' => (string) $f['bleibt'], '--weg' => (string) $f['weg'], '--ausfuehren' => true]);

        $this->assertSame(1, $code);
        $this->assertStringContainsString('Konto', $aus);
        $this->assertSame(1, (int) $this->zeile($f['weg'])->is_active);
        $this->assertNull($this->zeile($f['bleibt'])->iban);
    }

    public function test_verschiedene_firma_bricht_ab(): void
    {
        $f = $this->fall();
        [$code, $aus] = $this->run_(['--bleibt' => (string) $f['bleibt'], '--weg' => (string) $f['ma'], '--ausfuehren' => true]);

        $this->assertSame(1, $code);
        $this->assertStringContainsString('Firma', $aus);
        $this->assertSame(1, (int) $this->zeile($f['ma'])->is_active);
    }

    public function test_anderer_mensch_bricht_ab(): void
    {
        $f = $this->fall(['birth_date' => '1991-05-04']);
        [$code, $aus] = $this->run_(['--bleibt' => (string) $f['bleibt'], '--weg' => (string) $f['weg'], '--ausfuehren' => true]);

        $this->assertSame(1, $code);
        $this->assertStringContainsString('Geburtsdatum', $aus);
        $this->assertSame(1, (int) $this->zeile($f['weg'])->is_active);
        $this->assertSame($f['pAlt'], (int) $this->zeile($f['weg'])->rec_person_id);
    }

    public function test_inaktive_bleibende_akte_und_test_akten_brechen_ab(): void
    {
        $f = $this->fall([], ['is_active' => 0]);
        [$c1] = $this->run_(['--bleibt' => (string) $f['bleibt'], '--weg' => (string) $f['weg'], '--ausfuehren' => true]);
        Capsule::table('rec_employees')->where('id', $f['bleibt'])->update(['is_active' => 1, 'is_test' => 1]);
        [$c2] = $this->run_(['--bleibt' => (string) $f['bleibt'], '--weg' => (string) $f['weg'], '--ausfuehren' => true]);
        Capsule::table('rec_employees')->where('id', $f['bleibt'])->update(['is_test' => 0]);
        [$c3] = $this->run_(['--bleibt' => (string) $f['weg'], '--weg' => (string) $f['weg'], '--ausfuehren' => true]);
        [$c4] = $this->run_(['--bleibt' => 'abc', '--weg' => '1']);
        [$c5] = $this->run_(['--bleibt' => '999999', '--weg' => (string) $f['weg']]);

        $this->assertSame([1, 1, 1, 1, 1], [$c1, $c2, $c3, $c4, $c5]);
        $this->assertSame(1, (int) $this->zeile($f['weg'])->is_active);
    }

    public function test_jeder_schritt_steht_im_akten_verlauf(): void
    {
        $f = $this->fall();
        $this->run_(['--bleibt' => (string) $f['bleibt'], '--weg' => (string) $f['weg'], '--ausfuehren' => true]);

        $gefuellt = Capsule::table('rec_employee_field_changes')->where('rec_employee_id', $f['bleibt'])->where('field', 'iban')->first();
        $this->assertNotNull($gefuellt);
        $this->assertSame(AktenVerlauf::ABGLEICH, $gefuellt->source);
        $this->assertStringContainsString('#' . $f['weg'], (string) $gefuellt->note);

        $still = Capsule::table('rec_employee_field_changes')->where('rec_employee_id', $f['weg'])->where('field', 'is_active')->first();
        $this->assertNotNull($still);
        $this->assertSame('0', $still->new_value);
        $this->assertStringContainsString('#' . $f['bleibt'], (string) $still->note);

        foreach (['weg', 'ma'] as $k) {
            $umzug = Capsule::table('rec_employee_field_changes')->where('rec_employee_id', $f[$k])->where('field', 'rec_person_id')->first();
            $this->assertNotNull($umzug, "Umzug der Akte {$k} an den anderen Personen-Eintrag");
            $this->assertSame((string) $f['pAlt'], $umzug->old_value);
            $this->assertSame((string) $f['pNeu'], $umzug->new_value);
        }
    }

    public function test_anhang_und_hr_daten_der_alten_akte_werden_nur_genannt(): void
    {
        $f = $this->fall();
        Capsule::table('rec_test_anhang')->insert([['rec_employee_id' => $f['weg']], ['rec_employee_id' => $f['weg']]]);
        Capsule::table('rec_employee_hr_data')->insert(['rec_employee_id' => $f['weg'], 'team_id' => 614, 'uuid' => 'h1', 'contract_sent_date' => '2026-09-01']);
        Capsule::table('rec_employee_hr_data')->insert(['rec_employee_id' => $f['bleibt'], 'team_id' => 614, 'uuid' => 'h2']);
        [, $aus] = $this->run_(['--bleibt' => (string) $f['bleibt'], '--weg' => (string) $f['weg'], '--ausfuehren' => true]);

        $this->assertMatchesRegularExpression('/rec_test_anhang\D+2/', $aus);
        $this->assertStringContainsString('contract_sent_date', $aus);
        $this->assertSame(2, Capsule::table('rec_test_anhang')->where('rec_employee_id', $f['weg'])->count(), 'Anhang wird nicht umgehaengt');
        $this->assertNull(Capsule::table('rec_employee_hr_data')->where('rec_employee_id', $f['bleibt'])->value('contract_sent_date'));
    }

    public function test_zweiter_lauf_aendert_nichts_mehr(): void
    {
        $f = $this->fall();
        $this->run_(['--bleibt' => (string) $f['bleibt'], '--weg' => (string) $f['weg'], '--ausfuehren' => true]);
        $verlauf = Capsule::table('rec_employee_field_changes')->count();
        [$code, $aus] = $this->run_(['--bleibt' => (string) $f['bleibt'], '--weg' => (string) $f['weg'], '--ausfuehren' => true]);

        $this->assertSame(0, $code);
        $this->assertSame($verlauf, Capsule::table('rec_employee_field_changes')->count());
        $this->assertStringContainsString('schon', $aus);
    }

    public function test_akten_ohne_personen_eintrag_bekommen_einen_gemeinsamen(): void
    {
        $f = $this->fall();
        Capsule::table('rec_employees')->where('id', $f['weg'])->update(['rec_person_id' => null]);
        $this->run_(['--bleibt' => (string) $f['bleibt'], '--weg' => (string) $f['weg'], '--ausfuehren' => true]);

        $this->assertSame($f['pNeu'], (int) $this->zeile($f['weg'])->rec_person_id);
        $this->assertSame($f['pAlt'], (int) $this->zeile($f['ma'])->rec_person_id, 'die MA-Akte haengt weiter an ihrem Eintrag');
    }
}

final class AktenZusammenfuehrenFakeLaravel extends Container
{
    public function runningUnitTests(): bool
    {
        return true;
    }
}
