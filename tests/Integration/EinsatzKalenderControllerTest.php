<?php

namespace Platform\Recruiting\Tests\Integration;

use Illuminate\Config\Repository as ConfigRepository;
use Illuminate\Container\Container;
use Illuminate\Database\Capsule\Manager as Capsule;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Events\Dispatcher;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Facade;
use PHPUnit\Framework\TestCase;
use Platform\Recruiting\Http\Controllers\EinsatzKalenderController;
use Platform\Recruiting\Models\RecDispoAssignment;
use Platform\Recruiting\Models\RecDispoEvent;
use Platform\Recruiting\Models\RecEmployee;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * „In meinen Kalender legen“ (Sebastian 10.12.2026): die Kalender-Datei gibt es nur mit dem Portal-Token
 * der Person und nur für das, was ihre Einsatz-Seite gerade zeigt.
 */
final class EinsatzKalenderControllerTest extends TestCase
{
    public static function setUpBeforeClass(): void
    {
        $container = Container::getInstance();
        $capsule = new Capsule();
        $capsule->addConnection(['driver' => 'sqlite', 'database' => ':memory:']);
        $capsule->setEventDispatcher(new Dispatcher($container));
        $capsule->setAsGlobal();
        $capsule->bootEloquent();
        Model::unguard();
        Model::clearBootedModels();
        $container->instance('db', $capsule->getDatabaseManager());
        $container->instance('db.schema', $capsule->getConnection()->getSchemaBuilder());
        Facade::setFacadeApplication($container);
        // Ohne Team-Anker gruppiert der Identitäts-Dienst nicht: jede Akte steht für sich.
        $container->instance('config', new ConfigRepository(['recruiting' => ['zas' => ['inbound_team_id' => 0]]]));

        $own = dirname(__DIR__, 2);
        $dateien = [
            'database/migrations/2026_05_20_000001_create_rec_employees_table.php',
            'database/migrations/2026_10_21_000001_add_is_test_to_rec_employees.php',
            'database/migrations/2026_05_22_000001_add_personnel_number_to_rec_employees.php',
            'database/migrations/2026_08_24_000004_add_portal_lock_to_rec_employees.php',
        ];
        $dispo = array_merge(glob($own . '/database/migrations/*rec_dispo_events*.php') ?: [], glob($own . '/database/migrations/*rec_dispo_assignments*.php') ?: []);
        usort($dispo, fn ($a, $b) => strcmp(basename($a), basename($b)));
        foreach (array_merge(array_map(fn ($d) => $own . '/' . $d, $dateien), $dispo) as $pfad) {
            (require $pfad)->up();
        }
    }

    public static function tearDownAfterClass(): void
    {
        Container::getInstance()->forgetInstance('config');
        Facade::clearResolvedInstances();
        Carbon::setTestNow();
    }

    protected function setUp(): void
    {
        foreach (['rec_dispo_assignments', 'rec_dispo_events', 'rec_employees'] as $t) {
            Capsule::table($t)->delete();
        }
        Carbon::setTestNow(Carbon::parse('2026-12-10 13:00:00', 'Europe/Berlin'));
    }

    private function ma(string $pnr): RecEmployee
    {
        return RecEmployee::create([
            'team_id' => 3, 'first_name' => 'Anna', 'last_name' => 'Muster', 'personnel_number' => $pnr,
            'phone' => '+49 172 1', 'portal_token' => 'tok-' . $pnr, 'is_active' => true,
        ]);
    }

    private function einsatz(RecDispoEvent $event, RecEmployee $ma, string $datum, array $mehr = []): RecDispoAssignment
    {
        static $n = 0;

        return RecDispoAssignment::create($mehr + [
            'ds_ref' => 'K-' . (++$n), 'rec_dispo_event_id' => $event->id, 'pnr_raw' => (string) $ma->personnel_number,
            'rec_employee_id' => $ma->id, 'datum' => $datum, 'von' => '10:00', 'bis' => '18:00',
            'status_id' => RecDispoAssignment::STATUS_AUFTRAG, 'taetigkeit' => 'Service', 'reminder_sent_at' => now(),
        ]);
    }

    private function ruf(string $token, int $eventId): \Illuminate\Http\Response
    {
        return (new EinsatzKalenderController())($token, $eventId);
    }

    public function test_liefert_die_eigenen_sichtbaren_tage_dieses_einsatzes(): void
    {
        $anna = $this->ma('RG1');
        $bert = $this->ma('RG2');
        $messe = RecDispoEvent::create(['einsatz_ref' => 'MA1', 'name' => 'Messe Köln', 'venue_text' => 'Messeplatz 1', 'vorlauf_minuten' => 30]);
        $gala = RecDispoEvent::create(['einsatz_ref' => 'MA2', 'name' => 'Gala']);

        $a1 = $this->einsatz($messe, $anna, '2026-12-15');
        $a2 = $this->einsatz($messe, $anna, '2026-12-16');
        $this->einsatz($messe, $anna, '2026-12-17', ['declined_at' => now()]);                       // abgesagt
        $this->einsatz($messe, $anna, '2026-12-18', ['reminder_sent_at' => null]);                   // noch nicht versendet
        $this->einsatz($messe, $anna, '2026-12-01');                                                 // vorbei
        $this->einsatz($messe, $bert, '2026-12-15');                                                 // fremd
        $this->einsatz($gala, $anna, '2026-12-20');                                                  // anderer Einsatz

        $antwort = $this->ruf('tok-RG1', (int) $messe->id);
        $ics = (string) $antwort->getContent();

        $this->assertSame('text/calendar; charset=utf-8', $antwort->headers->get('Content-Type'));
        $this->assertStringContainsString('filename="einsatz.ics"', (string) $antwort->headers->get('Content-Disposition'));
        $this->assertStringContainsString('no-store', (string) $antwort->headers->get('Cache-Control'));
        preg_match_all('/^UID:einsatz-(\d+)@/m', $ics, $m);
        $this->assertSame([(string) $a1->id, (string) $a2->id], $m[1]);
        $this->assertStringContainsString("DTSTART:20261215T090000Z\r\n", $ics, '10:00 Ortszeit = Schichtbeginn');
        $this->assertStringContainsString('Bitte sei 30 Minuten vor Dienstbeginn vor Ort!', str_replace("\r\n ", '', $ics));
        $this->assertStringContainsString("SUMMARY:Einsatz: Messe Köln\r\n", $ics);
        $this->assertStringContainsString("LOCATION:Messeplatz 1\r\n", $ics);
        $this->assertStringNotContainsString('tok-RG1', $ics, 'der Token steht nie im Termin');
    }

    public function test_ohne_gueltigen_token_fremden_oder_leeren_einsatz_gibt_es_nichts(): void
    {
        $anna = $this->ma('RG1');
        $bert = $this->ma('RG2');
        $messe = RecDispoEvent::create(['einsatz_ref' => 'MA1', 'name' => 'Messe']);
        $this->einsatz($messe, $bert, '2026-12-15');

        foreach ([['gibt-es-nicht', (int) $messe->id], ['', (int) $messe->id], ['tok-RG1', (int) $messe->id], ['tok-RG2', 999999]] as [$token, $id]) {
            try {
                $this->ruf($token, $id);
                $this->fail("ausgeliefert für {$token}/{$id}");
            } catch (NotFoundHttpException) {
                $this->addToAssertionCount(1);
            }
        }
        // Gegenprobe: mit dem richtigen Token kommt die Datei.
        $this->assertSame(200, $this->ruf('tok-RG2', (int) $messe->id)->getStatusCode());
    }

    public function test_gesperrtes_portal_bekommt_keine_datei(): void
    {
        $anna = $this->ma('RG1');
        $messe = RecDispoEvent::create(['einsatz_ref' => 'MA1', 'name' => 'Messe']);
        $this->einsatz($messe, $anna, '2026-12-15');
        Capsule::table('rec_employees')->where('id', $anna->id)->update(['portal_locked_at' => '2026-12-01 10:00:00']);

        try {
            $this->ruf('tok-RG1', (int) $messe->id);
            $this->fail('ausgeliefert trotz Sperre');
        } catch (HttpException $e) {
            $this->assertSame(403, $e->getStatusCode());
        }
    }

    public function test_karte_traegt_den_knopf_und_die_route_nimmt_nur_zahlen(): void
    {
        $blade = (string) file_get_contents(dirname(__DIR__, 2) . '/resources/views/livewire/public/employee-assignments.blade.php');
        $this->assertSame(1, substr_count($blade, 'href="/recruiting/einsaetze/{{ rawurlencode($token) }}/kalender/{{ (int) $group[\'event_id\'] }}.ics"'));
        $this->assertStringContainsString('In meinen Kalender legen', $blade);
        $stil = (string) file_get_contents(dirname(__DIR__, 2) . '/resources/views/livewire/public/_crew-stil.blade.php');
        $this->assertStringContainsString('.rg-crew .btn-kalender{margin-top:10px;', $stil, 'Abstand zum Bestätigen-Knopf darüber');
        $this->assertDoesNotMatchRegularExpression('/btn-kalender"[^>]*target=/', $blade, 'kein neues Fenster — das Handy bietet den Kalender selbst an');

        $routen = (string) file_get_contents(dirname(__DIR__, 2) . '/routes/public.php');
        $this->assertStringContainsString("Route::get('/einsaetze/{token}/kalender/{eventId}.ics', \\Platform\\Recruiting\\Http\\Controllers\\EinsatzKalenderController::class)", $routen);
        $this->assertStringContainsString("->where('eventId', '[0-9]{1,18}')", $routen);
    }
}
