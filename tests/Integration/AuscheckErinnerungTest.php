<?php

namespace Platform\Recruiting\Tests\Integration;

use Carbon\Carbon;
use Carbon\CarbonImmutable;
use Illuminate\Container\Container;
use Illuminate\Database\Capsule\Manager as Capsule;
use Platform\Recruiting\Models\RecDispoAssignment;
use Platform\Recruiting\Services\Push\PortalPush;
use Platform\Recruiting\Services\Zeit\AuscheckErinnerung;
use Platform\Recruiting\Services\Zeit\DispoZeiten;
use Platform\Recruiting\Services\Zeit\RheingedeckZeitRegeln;
use Platform\Recruiting\Services\Zeit\ZeitSchalter;
use Platform\Recruiting\Zeit\Stempeluhr;
use Platform\Recruiting\Zeit\ZeitEintrag;

/**
 * Erinnerung ans Auschecken (Markus 16.12.2026 nach dem ersten Check-in-Test): wer nach Schichtende noch
 * eingecheckt ist, bekommt eine Benachrichtigung — 30 Minuten nach Ende und 60 Minuten vor Fensterschluss,
 * jede genau einmal. Echte Regeln (Fenster 4 Stunden), echte Tabellen; der Push-Dienst ist eine Attrappe,
 * die nur mitschreibt.
 */
class AuscheckErinnerungTest extends ZeitTestCase
{
    private object $schalter;
    private object $push;

    public static function setUpBeforeClass(): void
    {
        parent::setUpBeforeClass();
        if (!Capsule::schema()->hasTable('rec_applicant_settings')) {
            (require dirname(__DIR__, 2) . '/database/migrations/2026_02_09_000008_create_rec_applicant_settings_table.php')->up();
        }
    }

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-10-01 12:00:00'); // 14:00 Ortszeit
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
        Container::getInstance()->instance(ZeitSchalter::class, $this->schalter);
        $this->push = new class implements PortalPush {
            /** @var list<array{0:list<int>,1:string}> */
            public array $hinweise = [];

            public function aktiv(): bool
            {
                return true;
            }

            public function neueAngebote(array $employeeIds): void
            {
            }

            public function hinweis(array $employeeIds, string $art): void
            {
                $this->hinweise[] = [$employeeIds, $art];
            }

            public function probe(int $employeeId): void
            {
            }
        };
        Container::getInstance()->instance(PortalPush::class, $this->push);
        $this->eigenerSchalter(true);
    }

    protected function tearDown(): void
    {
        $c = Container::getInstance();
        foreach ([ZeitSchalter::class, PortalPush::class] as $k) {
            $c->forgetInstance($k);
            unset($c[$k]);
        }
        parent::tearDown();
    }

    private function eigenerSchalter(bool $an): void
    {
        Capsule::table('rec_applicant_settings')->delete();
        Capsule::table('rec_applicant_settings')->insert([
            'team_id' => self::TEAM,
            'settings' => json_encode([AuscheckErinnerung::SETTING_AKTIV => $an]),
        ]);
    }

    private function dienst(): AuscheckErinnerung
    {
        return new AuscheckErinnerung($this->schalter, new RheingedeckZeitRegeln());
    }

    private function zeiten(): DispoZeiten
    {
        return new DispoZeiten(new Stempeluhr(new RheingedeckZeitRegeln()), $this->schalter, new RheingedeckZeitRegeln());
    }

    /** Schicht 14:00–22:00 Ortszeit am 01.10., eingecheckt um 14:00. */
    private function eingecheckt(int $person = 931, array $event = [], array $attrs = []): RecDispoAssignment
    {
        $a = $this->assignment($this->event($event), array_merge(['rec_employee_id' => $person, 'von' => '14:00', 'bis' => '22:00'], $attrs));
        $this->assertSame('ok', $this->zeiten()->jetztKommen($a, $this->akteur()));

        return $a;
    }

    private function eintrag(RecDispoAssignment $a): ZeitEintrag
    {
        return ZeitEintrag::finde('rec_employee', (int) $a->rec_employee_id, 'rec_dispo_assignment', (int) $a->id);
    }

    /** Lauf zu einer Ortszeit. */
    private function lauf(string $ortszeit): array
    {
        return $this->dienst()->lauf(CarbonImmutable::parse($ortszeit, 'Europe/Berlin'));
    }

    public function test_erste_erinnerung_30_minuten_nach_ende_genau_einmal(): void
    {
        $a = $this->eingecheckt();

        $this->assertSame(['stufe1' => 0, 'stufe2' => 0], $this->lauf('2026-10-01 22:29'));
        $this->assertSame([], $this->push->hinweise);

        $this->assertSame(['stufe1' => 1, 'stufe2' => 0], $this->lauf('2026-10-01 22:30'));
        $this->assertSame(['stufe1' => 0, 'stufe2' => 0], $this->lauf('2026-10-01 22:40'));

        $this->assertSame([[[931], 'noch_eingecheckt']], $this->push->hinweise);
        $this->assertNotNull($this->eintrag($a)->getAttribute('erinnert_1_at'));
        $this->assertNull($this->eintrag($a)->getAttribute('erinnert_2_at'));
    }

    public function test_zweite_erinnerung_eine_stunde_vor_fensterschluss(): void
    {
        $a = $this->eingecheckt();
        $this->lauf('2026-10-01 22:30');

        $this->assertSame(['stufe1' => 0, 'stufe2' => 0], $this->lauf('2026-10-02 00:59'));
        $this->assertSame(['stufe1' => 0, 'stufe2' => 1], $this->lauf('2026-10-02 01:00'));
        $this->assertSame(['stufe1' => 0, 'stufe2' => 0], $this->lauf('2026-10-02 01:10'));

        $this->assertSame(['noch_eingecheckt', 'auscheck_frist'], array_column($this->push->hinweise, 1));
        $this->assertNotNull($this->eintrag($a)->getAttribute('erinnert_2_at'));
    }

    public function test_keine_erinnerung_wenn_ausgecheckt_oder_gesperrt(): void
    {
        $a = $this->eingecheckt(931);
        Carbon::setTestNow('2026-10-01 20:00:00'); // 22:00 Ortszeit
        $this->assertSame('ok', $this->zeiten()->jetztGehen($a, $this->akteur()));

        $b = $this->eingecheckt(932);
        Capsule::table('rec_zeit_eintraege')->where('id', $this->eintrag($b)->id)->update(['gesperrt_at' => '2026-10-01 20:00:00']);

        $this->assertSame(['stufe1' => 0, 'stufe2' => 0], $this->lauf('2026-10-01 23:00'));
        $this->assertSame([], $this->push->hinweise);
    }

    public function test_keine_erinnerung_bei_zeit_nur_teamleiter(): void
    {
        $this->eingecheckt(931, ['zeit_nur_teamleiter' => true]);

        $this->assertSame(['stufe1' => 0, 'stufe2' => 0], $this->lauf('2026-10-01 23:00'));
        $this->assertSame([], $this->push->hinweise);
    }

    public function test_keine_erinnerung_bei_schalter_aus(): void
    {
        $a = $this->eingecheckt();

        $this->eigenerSchalter(false);
        $this->assertFalse($this->dienst()->aktiv());
        $this->assertSame(['stufe1' => 0, 'stufe2' => 0], $this->lauf('2026-10-01 23:00'));

        $this->eigenerSchalter(true);
        $this->schalter->an = false;
        $this->assertFalse($this->dienst()->aktiv());
        $this->assertSame(['stufe1' => 0, 'stufe2' => 0], $this->lauf('2026-10-01 23:00'));

        $this->assertSame([], $this->push->hinweise);
        $this->assertNull($this->eintrag($a)->getAttribute('erinnert_1_at'));
    }

    /** Die Schicht wurde nach dem Einchecken in ZAS verlaengert: gezaehlt wird ab dem neuen Ende. */
    public function test_verschobene_schicht_zaehlt_nach_aktueller_einbuchung(): void
    {
        $a = $this->eingecheckt();
        $a->forceFill(['bis' => '23:00'])->save();

        $this->assertSame(['stufe1' => 0, 'stufe2' => 0], $this->lauf('2026-10-01 22:45'));
        $this->assertSame(['stufe1' => 1, 'stufe2' => 0], $this->lauf('2026-10-01 23:30'));
    }

    /** Einbuchung haengt inzwischen an jemand anderem: es gilt das Ende, das am Stempel steht. */
    public function test_umgehaengte_einbuchung_zaehlt_nach_dem_stempel(): void
    {
        $a = $this->eingecheckt();
        $a->forceFill(['rec_employee_id' => 999, 'bis' => '23:59'])->save();

        $this->assertSame(['stufe1' => 1, 'stufe2' => 0], $this->lauf('2026-10-01 22:30'));
        $this->assertSame([[[931], 'noch_eingecheckt']], $this->push->hinweise);
    }

    public function test_schicht_ueber_mitternacht(): void
    {
        $this->eingecheckt(931, [], ['von' => '14:00', 'bis' => '02:00']);

        $this->assertSame(['stufe1' => 0, 'stufe2' => 0], $this->lauf('2026-10-02 02:29'));
        $this->assertSame(['stufe1' => 1, 'stufe2' => 0], $this->lauf('2026-10-02 02:30'));
        $this->assertSame(['stufe1' => 0, 'stufe2' => 1], $this->lauf('2026-10-02 05:00'));
    }

    public function test_push_fehler_haelt_den_lauf_nicht_auf_und_wiederholt_nicht(): void
    {
        $this->eingecheckt(931);
        $this->eingecheckt(932);
        $werfend = new class implements PortalPush {
            public int $n = 0;

            public function aktiv(): bool
            {
                return true;
            }

            public function neueAngebote(array $employeeIds): void
            {
            }

            public function hinweis(array $employeeIds, string $art): void
            {
                $this->n++;
                throw new \RuntimeException('kaputt');
            }

            public function probe(int $employeeId): void
            {
            }
        };
        Container::getInstance()->instance(PortalPush::class, $werfend);

        $this->assertSame(['stufe1' => 2, 'stufe2' => 0], $this->lauf('2026-10-01 22:30'));
        $this->assertSame(['stufe1' => 0, 'stufe2' => 0], $this->lauf('2026-10-01 22:40'));
        $this->assertSame(2, $werfend->n);
    }

    public function test_ohne_spalten_ist_der_dienst_aus(): void
    {
        $this->eingecheckt();
        Capsule::schema()->table('rec_zeit_eintraege', fn ($t) => $t->dropColumn(['erinnert_1_at', 'erinnert_2_at']));
        try {
            $this->assertFalse($this->dienst()->aktiv());
            $this->assertSame(['stufe1' => 0, 'stufe2' => 0], $this->lauf('2026-10-01 23:00'));
            $this->assertSame([], $this->push->hinweise);
        } finally {
            (require dirname(__DIR__, 2) . '/database/migrations/2026_12_17_000001_add_erinnert_to_rec_zeit_eintraege.php')->up();
        }
    }
}
