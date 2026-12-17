<?php

namespace Platform\Recruiting\Tests\Integration;

use Carbon\Carbon;
use Carbon\CarbonImmutable;
use Illuminate\Database\Capsule\Manager as Capsule;
use Platform\Recruiting\Models\RecDispoAssignment;
use Platform\Recruiting\Models\RecDispoEvent;
use Platform\Recruiting\Models\RecDispoFilialeSettings;
use Platform\Recruiting\Models\RecZeitNachmeldung;
use Platform\Recruiting\Services\Vorschuss\SicherheitsMail;
use Platform\Recruiting\Services\Zeit\DispoZeiten;
use Platform\Recruiting\Services\Zeit\NachmeldungSammelmeldung;
use Platform\Recruiting\Services\Zeit\ZeitNachmelden;
use Platform\Recruiting\Services\Zeit\ZeitSchalter;
use Platform\Recruiting\Zeit\Stempeluhr;
use Platform\Recruiting\Zeit\ZeitEintrag;

/**
 * Sammelmeldung „nachgemeldete Zeiten“ (Markus 16.12.2026): je Filiale EINE Mail am Morgen an die dort
 * hinterlegte Adresse, jede Nachmeldung einmal, nach drei Tagen noch einmal unter „Noch offen“.
 * Echte Tabellen; die Mail ist eine Attrappe, die mitschreibt.
 */
class NachmeldungSammelmeldungTest extends ZeitTestCase
{
    private object $schalter;
    private object $mail;

    public static function setUpBeforeClass(): void
    {
        parent::setUpBeforeClass();
        $own = dirname(__DIR__, 2) . '/database/migrations/';
        if (!Capsule::schema()->hasTable('rec_applicant_settings')) {
            (require $own . '2026_02_09_000008_create_rec_applicant_settings_table.php')->up();
        }
        if (!Capsule::schema()->hasTable('rec_dispo_filiale_settings')) {
            (require $own . '2026_08_24_000001_create_rec_dispo_filiale_settings_table.php')->up();
            (require $own . '2026_10_08_000002_add_decline_check_to_rec_dispo_filiale_settings.php')->up();
        }
        (require $own . '2026_12_17_000003_add_zeit_meldung_email_to_rec_dispo_filiale_settings.php')->up();
    }

    protected function setUp(): void
    {
        parent::setUp();
        Capsule::table('rec_dispo_filiale_settings')->delete();
        Capsule::table('rec_applicant_settings')->delete();
        Capsule::table('rec_applicant_settings')->insert(['team_id' => self::TEAM, 'settings' => json_encode([ZeitNachmelden::SETTING_AKTIV => true])]);
        $this->schalter = new class extends ZeitSchalter {
            public bool $an = true;

            public function aktiv(): bool
            {
                return $this->an;
            }

            public function teamId(): int
            {
                return 1101;
            }
        };
        $this->mail = new class extends SicherheitsMail {
            /** @var list<array{team:int, an:list<string>, betreff:string, text:string, tag:string}> */
            public array $gesendet = [];
            public bool $scheitert = false;

            public function senden(int $teamId, array $an, string $betreff, string $text, string $tag): int
            {
                $this->gesendet[] = ['team' => $teamId, 'an' => $an, 'betreff' => $betreff, 'text' => $text, 'tag' => $tag];

                return $this->scheitert ? 0 : count($an);
            }
        };
        $this->filiale(100, 'dus@rg.test');
        $this->filiale(400, 'mgl@rg.test');
    }

    private function filiale(int $nr, ?string $mail): void
    {
        RecDispoFilialeSettings::updateOrCreate(['team_id' => self::TEAM, 'filial_nr' => $nr], ['zeit_meldung_email' => $mail]);
    }

    private function nachmelden(): ZeitNachmelden
    {
        return new ZeitNachmelden($this->schalter);
    }

    private function dienst(): NachmeldungSammelmeldung
    {
        return new class($this->nachmelden(), $this->mail) extends NachmeldungSammelmeldung {
            protected function url(int $eventId): string
            {
                return 'https://hcm.test/va/' . $eventId;
            }
        };
    }

    private function va(int $filiale, string $projekt): RecDispoEvent
    {
        return $this->event(['einsatz_ref' => $projekt, 'name' => 'Feier ' . $projekt, 'filial_nr' => $filiale, 'starts_on' => '2026-10-01']);
    }

    /** Eingecheckt am 01.10. 14:00, am 02.10. 07:00 Ende 22:15 nachgemeldet. */
    private function nachgemeldet(RecDispoEvent $event, int $person): RecDispoAssignment
    {
        Carbon::setTestNow('2026-10-01 12:00:00');
        $a = $this->assignment($event, ['rec_employee_id' => $person, 'von' => '14:00', 'bis' => '22:00']);
        $zeiten = new DispoZeiten(new Stempeluhr($this->regeln()), $this->schalter, $this->regeln(), null, $this->nachmelden());
        $this->assertSame('ok', $zeiten->jetztKommen($a, $this->akteur()));
        $e = ZeitEintrag::finde('rec_employee', $person, 'rec_dispo_assignment', (int) $a->id);
        $this->assertSame('ok', $this->nachmelden()->melden(
            $e, $a, $this->akteur('rec_employee', $person, 'Geheim Name' . $person),
            CarbonImmutable::parse('2026-10-01 22:15', 'Europe/Berlin'), CarbonImmutable::parse('2026-10-02 07:00', 'Europe/Berlin'),
        ));

        return $a;
    }

    private function lauf(string $ortszeit): array
    {
        Carbon::setTestNow(Carbon::parse($ortszeit, 'Europe/Berlin'));

        return $this->dienst()->lauf(self::TEAM, CarbonImmutable::parse($ortszeit, 'Europe/Berlin'));
    }

    public function test_buendelt_je_filiale_und_meldet_jede_nachmeldung_einmal(): void
    {
        $dus1 = $this->va(100, 'RG20660');
        $dus2 = $this->va(100, 'RG20700');
        $mgl = $this->va(400, 'RG20800');
        $this->nachgemeldet($dus1, 951);
        $this->nachgemeldet($dus1, 952);
        $this->nachgemeldet($dus2, 953);
        $this->nachgemeldet($mgl, 954);

        $this->assertSame([100 => 3, 400 => 1], $this->lauf('2026-10-02 08:00'));

        $this->assertCount(2, $this->mail->gesendet, 'eine Mail je Filiale');
        $nach = array_column($this->mail->gesendet, null, 'betreff');
        $d = $nach['3 nachgemeldete Zeiten warten auf Freigabe'];
        $this->assertSame([['dus@rg.test'], self::TEAM, 'zeit-nachmeldungen'], [$d['an'], $d['team'], $d['tag']]);
        $this->assertStringContainsString('RG20660 Feier RG20660, 01.10.2026: 2 Zeiten – https://hcm.test/va/' . $dus1->id, $d['text']);
        $this->assertStringContainsString('RG20700 Feier RG20700, 01.10.2026: 1 Zeit – https://hcm.test/va/' . $dus2->id, $d['text']);
        $this->assertStringNotContainsString('RG20800', $d['text'], 'andere Filiale');
        $this->assertStringNotContainsString('Geheim', $d['text'], 'keine Namen von Mitarbeitern');
        $this->assertSame(['mgl@rg.test'], $nach['1 nachgemeldete Zeit wartet auf Freigabe']['an']);
        $this->assertSame(0, RecZeitNachmeldung::query()->whereNull('gemeldet_tagesmeldung_at')->count());

        // Zweiter Lauf am selben Tag und am naechsten: nichts Neues.
        $this->assertSame([], $this->lauf('2026-10-02 08:10'));
        $this->assertSame([], $this->lauf('2026-10-03 08:00'));
        $this->assertCount(2, $this->mail->gesendet);
    }

    public function test_filiale_ohne_adresse_bleibt_ungemeldet(): void
    {
        $this->filiale(100, null);
        $this->nachgemeldet($this->va(100, 'RG20660'), 951);
        $this->nachgemeldet($this->va(700, 'RG20900'), 952); // Filiale ganz ohne Zeile
        $this->nachgemeldet($this->event(['einsatz_ref' => 'RG1', 'filial_nr' => null]), 953); // Veranstaltung ohne Filiale

        $this->assertSame([], $this->lauf('2026-10-02 08:00'));

        $this->assertSame([], $this->mail->gesendet);
        $this->assertSame(3, RecZeitNachmeldung::query()->whereNull('gemeldet_tagesmeldung_at')->count());

        // Adresse nachgetragen: die Meldung kommt am naechsten Morgen nach.
        $this->filiale(100, 'dus@rg.test');
        $this->assertSame([100 => 1], $this->lauf('2026-10-03 08:00'));
    }

    public function test_versandfehler_laesst_stempel_leer(): void
    {
        $this->nachgemeldet($this->va(100, 'RG20660'), 951);
        $this->mail->scheitert = true;

        $this->assertSame([], $this->lauf('2026-10-02 08:00'));
        $this->assertNull(RecZeitNachmeldung::query()->sole()->gemeldet_tagesmeldung_at);

        $this->mail->scheitert = false;
        $this->assertSame([100 => 1], $this->lauf('2026-10-03 08:00'));
        $this->assertNotNull(RecZeitNachmeldung::query()->sole()->gemeldet_tagesmeldung_at);
    }

    public function test_nach_drei_tagen_einmal_erneut(): void
    {
        $this->assertSame(3, NachmeldungSammelmeldung::ERNEUT_NACH_TAGEN);
        $this->nachgemeldet($this->va(100, 'RG20660'), 951);
        $this->lauf('2026-10-02 08:00');

        $this->assertSame([], $this->lauf('2026-10-04 08:00'), 'zwei Tage: noch nicht');
        $this->assertSame([100 => 1], $this->lauf('2026-10-05 08:00'), 'drei Tage: einmal erneut');

        $letzte = end($this->mail->gesendet);
        $this->assertStringContainsString("Noch offen:\nRG20660", $letzte['text']);
        $this->assertNotNull(RecZeitNachmeldung::query()->sole()->erneut_gemeldet_at);

        $this->assertSame([], $this->lauf('2026-10-09 08:00'), 'danach nicht mehr');
        $this->assertCount(2, $this->mail->gesendet);
    }

    public function test_neue_und_noch_offene_in_einer_mail(): void
    {
        $va = $this->va(100, 'RG20660');
        $this->nachgemeldet($va, 951);
        $this->lauf('2026-10-02 08:00');
        $this->nachgemeldet($this->va(100, 'RG20700'), 952);

        $this->assertSame([100 => 2], $this->lauf('2026-10-05 08:00'));

        $letzte = end($this->mail->gesendet);
        $this->assertSame('2 nachgemeldete Zeiten warten auf Freigabe', $letzte['betreff']);
        $this->assertLessThan(strpos($letzte['text'], 'Noch offen:'), strpos($letzte['text'], 'RG20700'));
        $this->assertGreaterThan(strpos($letzte['text'], 'Noch offen:'), strpos($letzte['text'], 'RG20660'));
    }

    public function test_entschiedene_und_verwaiste_werden_nicht_gemeldet(): void
    {
        $va = $this->va(100, 'RG20660');
        $a1 = $this->nachgemeldet($va, 951);
        $a2 = $this->nachgemeldet($va, 952);
        $a3 = $this->nachgemeldet($va, 953);
        $this->nachgemeldet($va, 954);
        RecZeitNachmeldung::query()->where('rec_dispo_assignment_id', $a1->id)->update(['entscheidung' => RecZeitNachmeldung::UEBERNOMMEN]);
        RecZeitNachmeldung::query()->where('rec_dispo_assignment_id', $a2->id)->update(['entscheidung' => RecZeitNachmeldung::ERSETZT]);
        // Zeile haengt inzwischen an jemand anderem: der Projektleiter saehe dort nichts zum Freigeben.
        $a3->forceFill(['rec_employee_id' => 999])->save();

        $this->assertSame([100 => 1], $this->lauf('2026-10-02 08:00'));
        $this->assertStringContainsString(': 1 Zeit –', $this->mail->gesendet[0]['text']);
    }

    public function test_schalter_aus_sendet_nichts(): void
    {
        $this->nachgemeldet($this->va(100, 'RG20660'), 951);
        Capsule::table('rec_applicant_settings')->update(['settings' => json_encode([ZeitNachmelden::SETTING_AKTIV => false])]);

        $this->assertSame([], $this->lauf('2026-10-02 08:00'));
        $this->assertSame([], $this->mail->gesendet);
    }

    public function test_anderes_team_wird_nicht_mitgemeldet(): void
    {
        $this->nachgemeldet($this->va(100, 'RG20660'), 951);
        RecZeitNachmeldung::query()->update(['team_id' => 9999]);

        $this->assertSame([], $this->lauf('2026-10-02 08:00'));
    }

    public function test_kommando_und_zeitplan(): void
    {
        $provider = file_get_contents(dirname(__DIR__, 2) . '/src/RecruitingServiceProvider.php');
        $this->assertStringContainsString('\\Platform\\Recruiting\\Console\\Commands\\ZeitNachmeldungenMelden::class', $provider);
        $this->assertMatchesRegularExpression("/Schedule::command\\('recruiting:zeit-nachmeldungen-melden'\\)\\s*->dailyAt\\('08:00'\\)\\s*->timezone\\('Europe\\/Berlin'\\)/", $provider);
        $this->assertSame('recruiting:zeit-nachmeldungen-melden', (new \Platform\Recruiting\Console\Commands\ZeitNachmeldungenMelden())->getName());
    }

    public function test_adresse_der_filiale_laesst_sich_speichern(): void
    {
        $this->assertContains('zeit_meldung_email', (new RecDispoFilialeSettings())->getFillable());
        $this->assertSame('dus@rg.test', RecDispoFilialeSettings::where('team_id', self::TEAM)->where('filial_nr', 100)->value('zeit_meldung_email'));

        $this->assertSame('janine@rg.test', \Platform\Recruiting\Livewire\Dispo\Settings::zeitMeldungEmail('  Janine@RG.test '));
        $this->assertNull(\Platform\Recruiting\Livewire\Dispo\Settings::zeitMeldungEmail(''));
        $this->assertNull(\Platform\Recruiting\Livewire\Dispo\Settings::zeitMeldungEmail('   '));
        $this->assertFalse(\Platform\Recruiting\Livewire\Dispo\Settings::zeitMeldungEmail('janine'));
        $this->assertFalse(\Platform\Recruiting\Livewire\Dispo\Settings::zeitMeldungEmail('a@b.de, c@d.de'));
        $this->assertFalse(\Platform\Recruiting\Livewire\Dispo\Settings::zeitMeldungEmail(str_repeat('a', 190) . '@rg.test'));

        $view = file_get_contents(dirname(__DIR__, 2) . '/resources/views/livewire/dispo/settings.blade.php');
        $this->assertStringContainsString('wire:model="filialeZeitMeldungEmail.{{ $nr }}"', $view);
        $this->assertStringContainsString('E-Mail für Zeit-Meldungen', $view);
    }
    /** Fund des Pruef-Laufs 17.12.: der Lauf startet nie auf die Sekunde gleich — gezaehlt wird nach Kalendertagen. */
    public function test_erneut_nach_drei_kalendertagen_auch_wenn_der_lauf_frueher_startet(): void
    {
        $this->nachgemeldet($this->va(100, 'RG20660'), 951);
        $this->lauf('2026-10-02 08:00:03');

        $this->assertSame([], $this->lauf('2026-10-04 08:00:01'));
        $this->assertSame([100 => 1], $this->lauf('2026-10-05 08:00:01'));
    }

    /** Die Zeit hat inzwischen ein Gehen (selbst ausgecheckt oder eingetragen): es gibt nichts mehr freizugeben, also keine Mail. */
    public function test_zeit_mit_gehen_wird_nicht_gemeldet(): void
    {
        $a = $this->nachgemeldet($this->va(100, 'RG20660'), 951);
        Capsule::table('rec_zeit_eintraege')->where('bezug_id', $a->id)->update(['gehen_at' => '2026-10-02 05:00:00']);

        $this->assertSame([], $this->lauf('2026-10-02 08:00'));
        $this->assertSame([], $this->mail->gesendet);
    }
}
