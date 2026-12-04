<?php

namespace Platform\Recruiting\Tests\Integration;

use Illuminate\Container\Container;
use Illuminate\Database\Capsule\Manager as Capsule;
use PHPUnit\Framework\TestCase;
use Platform\Recruiting\Console\Commands\NachweisdatenAbgleich;
use Platform\Recruiting\Models\RecEmployee;
use Platform\Recruiting\Services\AktenVerlauf;
use Platform\Recruiting\Services\NachweisSpaltenSpiegel;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\BufferedOutput;

/**
 * Fall Mariam Konde (Clara/Markus 02.12.2026): HR traegt die Verlaengerung der
 * Arbeitserlaubnis in der RG-Akte ein, die MA-Akte bleibt alt und ueberschreibt
 * spaeter ueber ZAS. Geprueft werden: Verlauf der Akte, Spiegel mit
 * Abweichungs-Schutz, Abgleich-Kommando.
 */
class AktenGleichlaufTest extends TestCase
{
    use SpiegelHarness {
        setUp as spiegelSetUp;
    }

    public static function setUpBeforeClass(): void
    {
        self::baueWelt(true, [
            '2026_05_21_000007_add_fiktion_file_ids_to_rec_employees',
            '2026_05_21_000011_add_zusatzblatt_back_file_id_to_rec_employees',
            '2026_07_17_000001_add_arbeitsschutz_fields_to_rec_employees',
            '2026_08_26_000002_add_company_to_rec_employees',
            '2026_09_01_000001_add_first_aider_certificate_file_id_to_rec_employees',
            '2026_09_23_000001_create_rec_employee_proofs_table',
            '2026_09_23_000001_add_nationality_to_rec_employees',
            '2026_12_02_000001_create_rec_employee_field_changes',
        ]);
    }

    protected function setUp(): void
    {
        $this->spiegelSetUp();
        Capsule::table('rec_employee_field_changes')->delete();
        Capsule::table('rec_employee_proofs')->delete();
        AktenVerlauf::vergiss();
    }

    /** @return list<object> */
    private function verlauf(int $akte): array
    {
        return Capsule::table('rec_employee_field_changes')->where('rec_employee_id', $akte)->orderBy('id')->get()->all();
    }

    /** @return array{0: int, 1: string} */
    private function abgleich(array $options): array
    {
        $command = new NachweisdatenAbgleich();
        $command->setLaravel(new AktenGleichlaufFakeLaravel());
        $output = new BufferedOutput();
        $code = $command->run(new ArrayInput($options, $command->getDefinition()), $output);

        return [$code, $output->fetch()];
    }

    // ---- Verlauf -----------------------------------------------------------

    public function test_aenderung_in_der_akte_steht_mit_altem_und_neuem_wert_im_verlauf(): void
    {
        $p = $this->person();
        $rg = $this->akte(['rec_person_id' => $p, 'work_permit_valid_until' => '2026-11-21', 'health_insurance' => 'aok']);

        RecEmployee::find($rg)->update(['work_permit_valid_until' => '2026-12-21', 'health_insurance' => 'tk']);

        $v = array_column($this->verlauf($rg), null, 'field');
        $this->assertSame('2026-11-21', $v['work_permit_valid_until']->old_value);
        $this->assertSame('2026-12-21', $v['work_permit_valid_until']->new_value);
        $this->assertSame('aok', $v['health_insurance']->old_value);
        $this->assertSame('tk', $v['health_insurance']->new_value);
        $this->assertSame($p, (int) $v['health_insurance']->rec_person_id);
        $this->assertNotNull($v['health_insurance']->created_at);
    }

    public function test_kleidergroesse_pkw_und_technische_felder_stehen_nicht_im_verlauf(): void
    {
        $rg = $this->akte(['shirt_size' => 'M', 'has_car' => 0]);

        RecEmployee::find($rg)->update(['shirt_size' => 'L', 'pants_size' => '36', 'shoe_size' => '42', 'has_car' => 1, 'portal_token' => 'neu', 'zas_changed_at' => now()]);

        $this->assertSame([], $this->verlauf($rg));
    }

    public function test_quelle_portal_und_zas_werden_gefuehrt_sonst_system(): void
    {
        $rg = $this->akte(['city' => 'A']);
        AktenVerlauf::als(AktenVerlauf::PORTAL, fn () => RecEmployee::find($rg)->update(['city' => 'B']));
        AktenVerlauf::als(AktenVerlauf::ZAS, fn () => RecEmployee::find($rg)->update(['city' => 'C']));
        RecEmployee::find($rg)->update(['city' => 'D']);

        $this->assertSame(['portal', 'zas', 'system'], array_column($this->verlauf($rg), 'source'));
    }

    public function test_personenspiegel_schreibt_die_andere_akte_in_den_verlauf(): void
    {
        $p = $this->person();
        $rg = $this->akte(['rec_person_id' => $p, 'city' => 'Alt']);
        $ma = $this->akte(['rec_person_id' => $p, 'city' => 'Alt']);

        RecEmployee::find($rg)->update(['city' => 'Neu']);

        $v = $this->verlauf($ma);
        $this->assertCount(1, $v);
        $this->assertSame(['city', 'Alt', 'Neu', 'spiegel'], [$v[0]->field, $v[0]->old_value, $v[0]->new_value, $v[0]->source]);
        $this->assertStringContainsString('#' . $rg, (string) $v[0]->note);
    }

    public function test_gleicher_wert_in_anderer_schreibweise_ist_keine_aenderung(): void
    {
        $this->assertSame(0, AktenVerlauf::schreibe($this->akte(), ['birth_date' => ['old' => '1990-01-01 00:00:00', 'new' => '1990-01-01'], 'city' => ['old' => '', 'new' => null]]));
    }

    public function test_anzeige_zeigt_lesbare_namen_datum_weg_und_neueste_zuerst(): void
    {
        $rg = $this->akte(['work_permit_valid_until' => '2026-11-21', 'city' => 'Alt', 'fiktionsbescheinigung_back_file_id' => null]);
        RecEmployee::find($rg)->update(['work_permit_valid_until' => '2026-12-21']);
        AktenVerlauf::als(AktenVerlauf::PORTAL, fn () => RecEmployee::find($rg)->update(['city' => 'Neu', 'fiktionsbescheinigung_back_file_id' => 9759]));

        $z = \Platform\Recruiting\Support\AktenVerlaufAnzeige::zeilen($rg, ['city' => 'Ort']);

        $nachFeld = array_column($z, null, 'feld');
        $this->assertSame(['21.11.2026', '21.12.2026', 'System'], [$nachFeld['Arbeitsgenehmigung bis']['alt'], $nachFeld['Arbeitsgenehmigung bis']['neu'], $nachFeld['Arbeitsgenehmigung bis']['weg']]);
        $this->assertSame(['Alt', 'Neu', 'Mitarbeiter (Portal)'], [$nachFeld['Ort']['alt'], $nachFeld['Ort']['neu'], $nachFeld['Ort']['weg']]);
        $datei = array_values(array_filter($z, fn ($e) => str_contains($e['feld'], '(Datei)')))[0];
        $this->assertSame(['leer', 'Datei #9759'], [$datei['alt'], $datei['neu']]);
        $this->assertSame('Arbeitsgenehmigung bis', $z[count($z) - 1]['feld'], 'aelteste Aenderung steht zuletzt');
        $this->assertSame([], \Platform\Recruiting\Support\AktenVerlaufAnzeige::zeilen($this->akte()));
    }

    // ---- Spiegel der Nachweis-Spalten -------------------------------------

    public function test_fall_konde_verlaengerung_landet_in_der_anderen_akte_ohne_marker(): void
    {
        $p = $this->person();
        $rg = $this->akte(['rec_person_id' => $p, 'residence_permit_valid_until' => '2026-11-21', 'work_permit_valid_until' => '2026-11-21']);
        $ma = $this->akte(['rec_person_id' => $p, 'residence_permit_valid_until' => '2026-11-21', 'work_permit_valid_until' => '2026-11-21']);

        $akte = RecEmployee::find($rg);
        $vorher = array_intersect_key($akte->getRawOriginal(), array_flip(NachweisSpaltenSpiegel::spalten()));
        $akte->update(['residence_permit_valid_until' => '2026-12-21', 'work_permit_valid_until' => '2026-12-21']);
        $ergebnis = (new NachweisSpaltenSpiegel())->nachAenderung($akte, $vorher);

        $this->assertSame([$ma], $ergebnis['geschrieben']);
        $this->assertSame([], $ergebnis['abweichend']);
        $this->assertStringStartsWith('2026-12-21', (string) $this->zeile($ma)->work_permit_valid_until);
        $this->assertStringStartsWith('2026-12-21', (string) $this->zeile($ma)->residence_permit_valid_until);
        $this->assertNull($this->zeile($ma)->zas_changed_at, 'die andere Akte geht nicht als ganze Zeile zu ZAS');
        $this->assertNotNull($this->zeile($rg)->zas_changed_at, 'die geaenderte Akte geht zu ZAS');
        $this->assertSame(['spiegel', 'spiegel'], array_column($this->verlauf($ma), 'source'));
    }

    public function test_leere_andere_akte_wird_gefuellt(): void
    {
        $p = $this->person();
        $rg = $this->akte(['rec_person_id' => $p]);
        $ma = $this->akte(['rec_person_id' => $p]);

        $akte = RecEmployee::find($rg);
        $akte->update(['fiktionsbescheinigung_back_file_id' => 9759]);
        $ergebnis = (new NachweisSpaltenSpiegel())->nachAenderung($akte, ['fiktionsbescheinigung_back_file_id' => null]);

        $this->assertSame([$ma], $ergebnis['geschrieben']);
        $this->assertSame(9759, (int) $this->zeile($ma)->fiktionsbescheinigung_back_file_id);
    }

    public function test_abweichende_andere_akte_wird_nicht_ueberschrieben_sondern_gemeldet(): void
    {
        $p = $this->person();
        $rg = $this->akte(['rec_person_id' => $p, 'school_certificate_valid_until' => '2026-09-30']);
        $ma = $this->akte(['rec_person_id' => $p, 'school_certificate_valid_until' => '2027-07-31']);

        $akte = RecEmployee::find($rg);
        $akte->update(['school_certificate_valid_until' => '2027-03-31']);
        $ergebnis = (new NachweisSpaltenSpiegel())->nachAenderung($akte, ['school_certificate_valid_until' => '2026-09-30']);

        $this->assertSame([], $ergebnis['geschrieben']);
        $this->assertSame([$ma => ['school_certificate_valid_until']], $ergebnis['abweichend']);
        $this->assertStringStartsWith('2027-07-31', (string) $this->zeile($ma)->school_certificate_valid_until);
        $this->assertStringContainsString('nicht überschrieben', NachweisSpaltenSpiegel::hinweis($ergebnis));
    }

    public function test_leeren_wird_nicht_gespiegelt(): void
    {
        $p = $this->person();
        $rg = $this->akte(['rec_person_id' => $p, 'work_permit_valid_until' => '2026-12-21']);
        $ma = $this->akte(['rec_person_id' => $p, 'work_permit_valid_until' => '2026-12-21']);

        $akte = RecEmployee::find($rg);
        $akte->update(['work_permit_valid_until' => null]);
        $ergebnis = (new NachweisSpaltenSpiegel())->nachAenderung($akte, ['work_permit_valid_until' => '2026-12-21']);

        $this->assertSame([], $ergebnis['geschrieben']);
        $this->assertStringStartsWith('2026-12-21', (string) $this->zeile($ma)->work_permit_valid_until);
    }

    public function test_fremde_person_bleibt_unberuehrt(): void
    {
        $rg = $this->akte(['rec_person_id' => $this->person(), 'work_permit_valid_until' => '2026-11-21']);
        $fremd = $this->akte(['rec_person_id' => $this->person(), 'work_permit_valid_until' => '2026-11-21']);

        $akte = RecEmployee::find($rg);
        $akte->update(['work_permit_valid_until' => '2026-12-21']);
        (new NachweisSpaltenSpiegel())->nachAenderung($akte, ['work_permit_valid_until' => '2026-11-21']);

        $this->assertStringStartsWith('2026-11-21', (string) $this->zeile($fremd)->work_permit_valid_until);
    }

    // ---- Abgleich-Kommando -------------------------------------------------

    public function test_abgleich_ohne_schreiben_listet_nur(): void
    {
        $p = $this->person();
        $rg = $this->akte(['rec_person_id' => $p, 'work_permit_valid_until' => '2026-12-21', 'personnel_number' => 'RG18818', 'last_name' => 'Konde']);
        $ma = $this->akte(['rec_person_id' => $p, 'work_permit_valid_until' => '2026-11-21', 'personnel_number' => 'MA18845', 'last_name' => 'Konde']);

        [$code, $aus] = $this->abgleich([]);

        $this->assertSame(0, $code);
        $this->assertStringContainsString('späteres Datum gewinnt: 2026-12-21', $aus);
        $this->assertStringContainsString('Nur Liste', $aus);
        $this->assertStringStartsWith('2026-11-21', (string) $this->zeile($ma)->work_permit_valid_until);
        $this->assertSame([], $this->verlauf($ma));
    }

    public function test_abgleich_schreibt_das_spaetere_datum_und_fuellt_leere_auf(): void
    {
        $p = $this->person();
        $rg = $this->akte(['rec_person_id' => $p, 'work_permit_valid_until' => '2026-12-21', 'school_certificate_valid_until' => '2027-03-31', 'fiktionsbescheinigung_back_file_id' => 9759]);
        $ma = $this->akte(['rec_person_id' => $p, 'work_permit_valid_until' => '2026-11-21']);

        [$code, $aus] = $this->abgleich(['--schreiben' => true]);

        $this->assertSame(0, $code);
        $z = $this->zeile($ma);
        $this->assertStringStartsWith('2026-12-21', (string) $z->work_permit_valid_until);
        $this->assertStringStartsWith('2027-03-31', (string) $z->school_certificate_valid_until);
        $this->assertSame(9759, (int) $z->fiktionsbescheinigung_back_file_id);
        $this->assertNull($z->zas_changed_at, 'ohne --mit-marker kein Export');
        $this->assertStringStartsWith('2026-12-21', (string) $this->zeile($rg)->work_permit_valid_until, 'die Akte mit dem spaeteren Datum bleibt');
        $this->assertSame(['abgleich', 'abgleich', 'abgleich'], array_column($this->verlauf($ma), 'source'));
        $this->assertStringContainsString('Geschrieben.', $aus);
    }

    public function test_abgleich_spaeteres_datum_gewinnt_auch_wenn_es_in_der_ma_akte_steht(): void
    {
        $p = $this->person();
        $rg = $this->akte(['rec_person_id' => $p, 'school_certificate_valid_until' => '2026-07-31']);
        $ma = $this->akte(['rec_person_id' => $p, 'school_certificate_valid_until' => '2027-07-31']);

        $this->abgleich(['--schreiben' => true]);

        $this->assertStringStartsWith('2027-07-31', (string) $this->zeile($rg)->school_certificate_valid_until);
        $this->assertStringStartsWith('2027-07-31', (string) $this->zeile($ma)->school_certificate_valid_until);
    }

    public function test_abgleich_marker_nur_mit_option_und_nur_bei_ersetztem_datum(): void
    {
        $p = $this->person();
        $rg = $this->akte(['rec_person_id' => $p, 'work_permit_valid_until' => '2026-12-21']);
        $ma = $this->akte(['rec_person_id' => $p, 'work_permit_valid_until' => '2026-11-21']);
        $q = $this->person();
        $rg2 = $this->akte(['rec_person_id' => $q, 'school_certificate_valid_until' => '2027-03-31']);
        $ma2 = $this->akte(['rec_person_id' => $q]);

        $this->abgleich(['--schreiben' => true, '--mit-marker' => true]);

        $this->assertNotNull($this->zeile($ma)->zas_changed_at, 'ersetztes Datum: ZAS kann den alten Stand haben');
        $this->assertNull($this->zeile($rg)->zas_changed_at);
        $this->assertNull($this->zeile($ma2)->zas_changed_at, 'nur aufgefuellt: kein Marker');
    }

    public function test_abgleich_verschiedene_dateien_bleiben_und_werden_gemeldet(): void
    {
        $p = $this->person();
        $rg = $this->akte(['rec_person_id' => $p, 'aufenthaltstitel_front_file_id' => 11]);
        $ma = $this->akte(['rec_person_id' => $p, 'aufenthaltstitel_front_file_id' => 22]);

        [, $aus] = $this->abgleich(['--schreiben' => true]);

        $this->assertStringContainsString('verschiedene Dateien', $aus);
        $this->assertSame(11, (int) $this->zeile($rg)->aufenthaltstitel_front_file_id);
        $this->assertSame(22, (int) $this->zeile($ma)->aufenthaltstitel_front_file_id);
    }

    public function test_abgleich_laesst_ausgenommene_personen_inaktive_und_test_akten_in_ruhe(): void
    {
        $p = $this->person();
        $this->akte(['rec_person_id' => $p, 'work_permit_valid_until' => '2026-12-21']);
        $ausgenommen = $this->akte(['rec_person_id' => $p, 'work_permit_valid_until' => '2026-11-21']);
        $q = $this->person();
        $this->akte(['rec_person_id' => $q, 'work_permit_valid_until' => '2026-12-21']);
        $inaktiv = $this->akte(['rec_person_id' => $q, 'work_permit_valid_until' => '2026-11-21', 'is_active' => 0]);
        $r = $this->person();
        $this->akte(['rec_person_id' => $r, 'work_permit_valid_until' => '2026-12-21']);
        $test = $this->akte(['rec_person_id' => $r, 'work_permit_valid_until' => '2026-11-21', 'is_test' => 1]);

        $this->abgleich(['--schreiben' => true, '--ohne' => (string) $p]);

        foreach ([$ausgenommen, $inaktiv, $test] as $id) {
            $this->assertStringStartsWith('2026-11-21', (string) $this->zeile($id)->work_permit_valid_until);
        }
    }

    public function test_abgleich_datei_auffuellen_markiert_und_zaehlt_die_quelle_nicht(): void
    {
        // Review 03.12.: Ziffern-Schluessel wurden zu Zahlen, die Quelle galt als abweichend.
        $p = $this->person();
        $rg = $this->akte(['rec_person_id' => $p, 'selfie_file_id' => 9759]);
        $ma = $this->akte(['rec_person_id' => $p]);

        [, $aus] = $this->abgleich(['--schreiben' => true, '--mit-marker' => true]);

        $this->assertSame(9759, (int) $this->zeile($ma)->selfie_file_id);
        $this->assertNull($this->zeile($rg)->zas_changed_at, 'die Quelle wurde nicht geaendert');
        $this->assertNull($this->zeile($ma)->zas_changed_at, 'nur aufgefuellt: kein Marker');
        $this->assertSame([], $this->verlauf($rg));
        $this->assertStringContainsString('Personen: 1 · Akten: 1 ·', $aus);
        $this->assertStringContainsString('Akten mit ersetztem Datum (für --mit-marker): 0', $aus);
    }

    public function test_abgleich_mischt_keine_seiten_verschiedener_dokumente(): void
    {
        $p = $this->person();
        $rg = $this->akte(['rec_person_id' => $p, 'aufenthaltstitel_front_file_id' => 11, 'aufenthaltstitel_back_file_id' => 12]);
        $ma = $this->akte(['rec_person_id' => $p, 'aufenthaltstitel_front_file_id' => 22]);

        [, $aus] = $this->abgleich(['--schreiben' => true]);

        $this->assertNull($this->zeile($ma)->aufenthaltstitel_back_file_id, 'Rueckseite des anderen Dokuments bleibt draussen');
        $this->assertStringContainsString('andere Seite des Dokuments ist verschieden', $aus);
    }

    public function test_abgleich_fuellt_keine_datei_auf_wenn_das_gueltig_bis_verschieden_ist(): void
    {
        $p = $this->person();
        $rg = $this->akte(['rec_person_id' => $p, 'residence_permit_valid_until' => '2026-11-21', 'aufenthaltstitel_front_file_id' => 11]);
        $ma = $this->akte(['rec_person_id' => $p, 'residence_permit_valid_until' => '2026-12-21']);

        [, $aus] = $this->abgleich(['--schreiben' => true]);

        $this->assertNull($this->zeile($ma)->aufenthaltstitel_front_file_id, 'die alte Datei haengt nicht am neuen Datum');
        $this->assertStringStartsWith('2026-12-21', (string) $this->zeile($rg)->residence_permit_valid_until);
        $this->assertStringContainsString('Gültig-bis ist verschieden', $aus);
    }

    public function test_abgleich_ausschluss_greift_auch_wenn_die_gruppe_ueber_eine_akte_ohne_person_entsteht(): void
    {
        // Review 03.12.: Akte mit Person + Akte ohne (gleicher person_key, gleiche Nummer).
        $p = $this->person();
        $a = $this->akte(['rec_person_id' => $p, 'person_key' => 'k-1', 'phone' => '+4917012345678', 'work_permit_valid_until' => '2026-11-21']);
        $b = $this->akte(['person_key' => 'k-1', 'phone' => '+4917012345678', 'work_permit_valid_until' => '2026-12-21']);

        [, $liste] = $this->abgleich([]);
        $this->assertStringContainsString('späteres Datum gewinnt', $liste, 'die Gruppe entsteht ueber person_key + Nummer');

        $this->abgleich(['--schreiben' => true, '--ohne' => (string) $p]);
        $this->assertStringStartsWith('2026-11-21', (string) $this->zeile($a)->work_permit_valid_until);

        $this->abgleich(['--schreiben' => true, '--ohne-akten' => (string) $b]);
        $this->assertStringStartsWith('2026-11-21', (string) $this->zeile($a)->work_permit_valid_until);

        $this->abgleich(['--schreiben' => true, '--person' => (string) $p]);
        $this->assertStringStartsWith('2026-12-21', (string) $this->zeile($a)->work_permit_valid_until, '--person findet die Gruppe ueber die Mitgliedschaft');
    }

    public function test_gueltig_bis_der_nachweise_ist_bei_offenem_marker_vor_zas_geschuetzt(): void
    {
        foreach (\Platform\Recruiting\Support\ProofTypes::legacyExpiryColumnsAll() as $spalte) {
            $this->assertContains($spalte, \Platform\Recruiting\Support\PersonenFelder::MARKER_GESCHUETZT, $spalte);
        }
    }

    public function test_verlauf_schreibt_wieder_sobald_die_tabelle_da_ist(): void
    {
        // Review 03.12.: ein vor migrate gestarteter Dauerprozess blieb stumm.
        $rg = $this->akte(['city' => 'A']);
        Capsule::schema()->rename('rec_employee_field_changes', 'rec_employee_field_changes_weg');
        try {
            RecEmployee::find($rg)->update(['city' => 'B']);
        } finally {
            Capsule::schema()->rename('rec_employee_field_changes_weg', 'rec_employee_field_changes');
        }
        $this->assertSame('B', $this->zeile($rg)->city, 'ohne Tabelle scheitert das Speichern nicht');

        RecEmployee::find($rg)->update(['city' => 'C']);

        $this->assertSame(['C'], array_column($this->verlauf($rg), 'new_value'));
    }

    public function test_abgleich_marker_ohne_schreiben_und_unsinnige_ids_brechen_ab(): void
    {
        [$code] = $this->abgleich(['--mit-marker' => true]);
        $this->assertSame(1, $code);
        [$code] = $this->abgleich(['--ohne' => 'abc', '--schreiben' => true]);
        $this->assertSame(1, $code);
    }

    // ---- Geschlecht zuruecksetzen (Vorfall 04.12.2026) -------------------------

    /** @return array{0: int, 1: string} */
    private function geschlecht(array $options): array
    {
        $command = new \Platform\Recruiting\Console\Commands\GeschlechtZuruecksetzen();
        $command->setLaravel(new AktenGleichlaufFakeLaravel());
        $output = new BufferedOutput();
        $code = $command->run(new ArrayInput($options, $command->getDefinition()), $output);

        return [$code, $output->fetch()];
    }

    private function kippe(int $akte, string $alt, string $neu, string $quelle, string $wann): void
    {
        Capsule::table('rec_employee_field_changes')->insert([
            'rec_employee_id' => $akte, 'field' => 'gender', 'old_value' => $alt, 'new_value' => $neu,
            'source' => $quelle, 'created_at' => $wann,
        ]);
        Capsule::table('rec_employees')->where('id', $akte)->update(['gender' => $neu]);
    }

    public function test_geschlecht_geht_auf_den_stand_vor_dem_ersten_kippen_zurueck(): void
    {
        $einmal = $this->akte(['gender' => 'weiblich']);       // einmal gekippt: steht jetzt falsch
        $this->kippe($einmal, 'weiblich', 'maennlich', 'zas', '2026-12-04 10:08:25');
        $zweimal = $this->akte(['gender' => 'weiblich']);      // hin und zurueck: steht schon richtig
        $this->kippe($zweimal, 'weiblich', 'maennlich', 'spiegel', '2026-12-04 10:08:25');
        $this->kippe($zweimal, 'maennlich', 'weiblich', 'zas', '2026-12-04 13:31:40');
        $vonHand = $this->akte(['gender' => 'weiblich']);      // danach hat HR korrigiert: bleibt
        $this->kippe($vonHand, 'weiblich', 'maennlich', 'zas', '2026-12-04 10:08:25');
        $this->kippe($vonHand, 'maennlich', 'divers', 'hr', '2026-12-04 11:00:00');
        $nachtrag = $this->akte(['gender' => null]);           // ZAS hat nur ein leeres Feld gefuellt: bleibt
        $this->kippe($nachtrag, '', 'weiblich', 'zas', '2026-12-04 10:08:25');
        $frueher = $this->akte(['gender' => 'weiblich']);      // vor --seit: nicht betroffen
        $this->kippe($frueher, 'weiblich', 'maennlich', 'zas', '2026-12-01 10:00:00');

        [$code, $liste] = $this->geschlecht(['--seit' => '2026-12-04']);
        $this->assertSame(0, $code);
        $this->assertStringContainsString('Akten, die zurueckgesetzt wuerden: 1', $liste);
        $this->assertSame('maennlich', $this->zeile($einmal)->gender, 'ohne --schreiben nichts');

        [, $aus] = $this->geschlecht(['--seit' => '2026-12-04', '--schreiben' => true]);

        $this->assertSame('weiblich', $this->zeile($einmal)->gender);
        $this->assertSame('weiblich', $this->zeile($zweimal)->gender);
        $this->assertSame('divers', $this->zeile($vonHand)->gender);
        $this->assertSame('weiblich', $this->zeile($nachtrag)->gender);
        $this->assertSame('maennlich', $this->zeile($frueher)->gender);
        $this->assertNull($this->zeile($einmal)->zas_changed_at, 'kein Export-Marker');
        $this->assertStringContainsString('Akten zurueckgesetzt: 1', $aus);
        $this->assertStringContainsString('Stehen schon auf dem alten Wert: 1', $aus);
        $this->assertStringContainsString('Von Hand geaendert, nicht angefasst: 1', $aus);
        $this->assertStringContainsString('Nur Nachtrag in ein leeres Feld, bleibt: 1', $aus);
        $letzter = Capsule::table('rec_employee_field_changes')->where('rec_employee_id', $einmal)->orderByDesc('id')->first();
        $this->assertSame('abgleich', $letzter->source);
        $this->assertSame('weiblich', $letzter->new_value);
    }

    /** HR aendert EINE Akte, die andere bekommt nur den Spiegel-Eintrag — beide bleiben. */
    public function test_geschlecht_von_hr_in_der_anderen_akte_bleibt_in_beiden(): void
    {
        $a = $this->akte(['gender' => 'weiblich']);
        $b = $this->akte(['gender' => 'weiblich']);
        $this->kippe($a, 'weiblich', 'maennlich', 'hr', '2026-12-04 11:00:00');
        Capsule::table('rec_employee_field_changes')->insert([
            'rec_employee_id' => $b, 'field' => 'gender', 'old_value' => 'weiblich', 'new_value' => 'maennlich',
            'source' => 'spiegel', 'note' => 'aus Akte #' . $a, 'created_at' => '2026-12-04 11:00:00',
        ]);
        Capsule::table('rec_employees')->where('id', $b)->update(['gender' => 'maennlich']);

        [, $aus] = $this->geschlecht(['--seit' => '2026-12-04', '--schreiben' => true]);

        $this->assertSame('maennlich', $this->zeile($a)->gender);
        $this->assertSame('maennlich', $this->zeile($b)->gender, 'der Spiegel kam von HR, nicht von ZAS');
        $this->assertStringContainsString('Von Hand geaendert, nicht angefasst: 2', $aus);
    }

    /** Kippt eine Akte nach dem ersten Lauf noch einmal, repariert ein zweiter Lauf sie wieder. */
    public function test_geschlecht_zuruecksetzen_ist_wiederholbar(): void
    {
        $akte = $this->akte(['gender' => 'weiblich']);
        $this->kippe($akte, 'weiblich', 'maennlich', 'zas', '2026-12-04 10:08:25');
        $this->geschlecht(['--seit' => '2026-12-04', '--schreiben' => true]);
        $this->assertSame('weiblich', $this->zeile($akte)->gender);

        $this->kippe($akte, 'weiblich', 'maennlich', 'spiegel', '2026-12-04 15:00:00');
        [, $aus] = $this->geschlecht(['--seit' => '2026-12-04', '--schreiben' => true]);

        $this->assertSame('weiblich', $this->zeile($akte)->gender);
        $this->assertStringContainsString('Akten zurueckgesetzt: 1', $aus);
    }

    public function test_geschlecht_zuruecksetzen_verlangt_seit(): void
    {
        [$code, $aus] = $this->geschlecht(['--schreiben' => true]);

        $this->assertSame(1, $code);
        $this->assertStringContainsString('nichts geschrieben', $aus);
    }
}

final class AktenGleichlaufFakeLaravel extends Container
{
    public function runningUnitTests(): bool
    {
        return true;
    }
}
