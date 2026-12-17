<?php

namespace Platform\Recruiting\Tests\Integration;

use Illuminate\Container\Container;
use Illuminate\Contracts\Bus\Dispatcher as BusDispatcher;
use Illuminate\Database\Capsule\Manager as Capsule;
use PHPUnit\Framework\TestCase;
use Platform\Recruiting\Livewire\InterviewSchedule\Index;
use Platform\Recruiting\Models\RecInterview;
use Platform\Recruiting\Observers\RecInterviewWaitlistObserver;

/** Mehrere Einzeltermine auf einmal anlegen (Messe, Clara 17.12.2026). */
class SlotAnlageTest extends TestCase
{
    use MesseHarness;

    private int $stelle;
    private int $typ;
    private object $bus;

    public static function setUpBeforeClass(): void
    {
        self::starteMesse('2026-12-17 15:00:00', 3, true);
        RecInterviewWaitlistObserver::register();
    }

    public static function tearDownAfterClass(): void
    {
        self::beendeMesse();
        Container::getInstance()->forgetInstance(BusDispatcher::class);
        Container::getInstance()->forgetInstance('session');
    }

    protected function setUp(): void
    {
        Capsule::table('rec_interviews')->delete();
        Capsule::table('rec_interview_user')->delete();
        $this->stelle = self::stelle();
        $this->typ = self::zeile('rec_interview_types', ['name' => 'Einzelgespräch', 'is_active' => 1, 'als_zeitslots' => 1]);
        $this->bus = new class implements BusDispatcher {
            public array $jobs = [];
            public function dispatch($command) { $this->jobs[] = $command; }
            public function dispatchSync($command, $handler = null) { $this->jobs[] = $command; }
            public function dispatchNow($command, $handler = null) { $this->jobs[] = $command; }
            public function hasCommandHandler($command) { return false; }
            public function getCommandHandler($command) { return false; }
            public function pipeThrough(array $pipes) { return $this; }
            public function map(array $map) { return $this; }
        };
        Container::getInstance()->instance(BusDispatcher::class, $this->bus);
        Container::getInstance()->instance('session', new class {
            public array $flash = [];
            public function flash($k, $v) { $this->flash[$k] = $v; }
            public function has($k) { return isset($this->flash[$k]); }
            public function get($k, $d = null) { return $this->flash[$k] ?? $d; }
        });
    }

    private function seite(): SlotProbe
    {
        $s = new SlotProbe();
        $s->openSlotModal();
        $s->title = 'Bewerbungsgespräch boot';
        $s->rec_position_id = (string) $this->stelle;
        $s->location = 'Messeplatz 1';
        $s->slotTage = ['2027-01-14'];
        $s->slotVon = '10:00';
        $s->slotBis = '12:00';

        return $s;
    }

    public function testStandardIst30MinutenEinPlatzUndEinzelgespraech(): void
    {
        $s = $this->seite();
        $this->assertSame(30, (int) $s->slotDauer);
        $this->assertSame(1, (int) $s->slotPlaetze);
        $this->assertSame((string) $this->typ, (string) $s->interview_type_id);

        $s->reminder_wa_template_id = '12';
        $s->reminder_hours_before = 24;
        $s->reminder_wa_template_variables = ['body_1' => 'name', 'body_2' => ''];
        $s->selectedInterviewers = ['77'];
        $s->saveSlots();

        $this->assertFalse($s->showSlotModal);
        $alle = RecInterview::orderBy('starts_at')->get();
        $this->assertSame(['10:00', '10:30', '11:00', '11:30'], $alle->map(fn ($i) => $i->starts_at->format('H:i'))->all());
        $t = $alle->first();
        $this->assertSame('10:30', $t->ends_at->format('H:i'));
        $this->assertSame(1, $t->max_participants);
        $this->assertSame('planned', $t->status);
        $this->assertSame('Messeplatz 1', $t->location);
        $this->assertSame(3, (int) $t->team_id);
        $this->assertSame(24, $t->reminder_hours_before);
        $this->assertSame(['body_1' => 'name'], $t->reminder_wa_template_variables);
        $this->assertSame(4, Capsule::table('rec_interview_user')->where('user_id', 77)->count());
    }

    public function testAbgewaehlteZeitenEntstehenNicht(): void
    {
        $s = $this->seite();
        $s->slotUmschalten('2027-01-14 10:30');
        $s->slotUmschalten('2027-01-14 11:00');
        $s->slotUmschalten('2027-01-14 11:00'); // wieder an
        $s->saveSlots();

        $this->assertSame(['10:00', '11:00', '11:30'], RecInterview::orderBy('starts_at')->get()->map(fn ($i) => $i->starts_at->format('H:i'))->all());
    }

    public function testVorhandeneTermineSindAbgewaehltAberWaehlbar(): void
    {
        $basis = ['rec_position_id' => $this->stelle, 'is_active' => 1, 'status' => 'planned'];
        self::zeile('rec_interviews', $basis + ['starts_at' => '2027-01-14 10:00:00', 'ends_at' => '2027-01-14 10:30:00']);
        self::zeile('rec_interviews', ['status' => 'cancelled'] + $basis + ['starts_at' => '2027-01-14 10:30:00', 'ends_at' => '2027-01-14 11:00:00']);
        self::zeile('rec_interviews', ['rec_position_id' => self::stelle(['title' => 'Köln'])] + $basis + ['starts_at' => '2027-01-14 11:00:00', 'ends_at' => '2027-01-14 11:30:00']);
        self::zeile('rec_interviews', ['team_id' => 99] + $basis + ['starts_at' => '2027-01-14 11:30:00', 'ends_at' => '2027-01-14 12:00:00']);

        $s = $this->seite();
        $this->assertSame([false, true, true, true], array_column($s->slotPlan(), 'gewaehlt'));
        $s->slotUmschalten('2027-01-14 10:00');
        $this->assertSame([true, true, true, true], array_column($s->slotPlan(), 'gewaehlt'));
    }

    public function testZweiterKlickVerdoppeltNichts(): void
    {
        $s = $this->seite();
        $s->saveSlots();
        $s->saveSlots();
        $this->assertSame(4, RecInterview::count());

        // Und wer dasselbe Fenster noch einmal oeffnet, hat nichts ausgewaehlt.
        $neu = $this->seite();
        $neu->saveSlots();
        $this->assertSame(4, RecInterview::count());
        $this->assertTrue($neu->getErrorBag()->has('slotTage'));
        $this->assertTrue($neu->showSlotModal);
    }

    public function testNeuGeoeffnetOhneAlteFehler(): void
    {
        $s = $this->seite();
        $s->addError('title', 'alt');
        $s->openSlotModal();
        $this->assertTrue($s->getErrorBag()->isEmpty());
    }

    public function testWartelisteWirdEinmalAngestossenNichtProSlot(): void
    {
        $this->seite()->saveSlots();
        $this->assertCount(1, $this->bus->jobs);

        // Der normale Einzeltermin stoesst weiter selbst an.
        RecInterview::create(['team_id' => 3, 'rec_position_id' => $this->stelle, 'starts_at' => '2027-02-01 10:00', 'status' => 'planned', 'is_active' => true]);
        $this->assertCount(2, $this->bus->jobs);
    }

    public function testPflichtangabenUndFremdeStelle(): void
    {
        $s = $this->seite();
        $s->rec_position_id = (string) self::stelle(['team_id' => 99]);
        try {
            $s->saveSlots();
            $this->fail('fremde Stelle muss scheitern');
        } catch (\Illuminate\Validation\ValidationException $e) {
            $this->assertArrayHasKey('rec_position_id', $e->errors());
        }

        foreach (['rec_position_id' => '', 'title' => '', 'slotBis' => '09:00', 'slotPlaetze' => 0, 'slotDauer' => 2, 'slotTage' => ['']] as $feld => $wert) {
            $s = $this->seite();
            $s->{$feld} = $wert;
            try {
                $s->saveSlots();
                $this->assertTrue($s->getErrorBag()->isNotEmpty(), $feld);
            } catch (\Illuminate\Validation\ValidationException $e) {
                $this->assertNotEmpty($e->errors(), $feld);
            }
        }
        $this->assertSame(0, RecInterview::count());
    }

    public function testVorlageZeigtZeitenUndAnzahl(): void
    {
        $s = $this->seite();
        self::zeile('rec_interviews', ['rec_position_id' => $this->stelle, 'is_active' => 1, 'status' => 'planned', 'starts_at' => '2027-01-14 10:00:00', 'ends_at' => '2027-01-14 10:30:00']);
        $html = $this->rendere("@include('recruiting::livewire.interview-schedule._slot-modal')", $s);

        $this->assertStringContainsString('Donnerstag, 14.01.2027', $html);
        $this->assertStringContainsString("slotUmschalten('2027-01-14 10:30')", $html);
        $this->assertStringContainsString('schon ein Termin', $html);
        $this->assertStringContainsString('3 Termine anlegen', $html);

        $index = (string) file_get_contents(dirname(__DIR__, 2) . '/resources/views/livewire/interview-schedule/index.blade.php');
        $this->assertStringContainsString("@include('recruiting::livewire.interview-schedule._slot-modal')", $index);
        $this->assertStringContainsString('openSlotModal', $index);
    }
}

/** #[Computed] gibt es nur im Livewire-Lebenszyklus — hier als echte Properties. */
final class SlotProbe extends Index
{
    public array $teamUsers = [];
    public $availableWhatsAppTemplates;
    public $selectedTemplateInfo = null;
    public $interviewTypes;
    public $positions;
    public $availableEventLocations;
    public array $postingOptions = [];

    public function __construct()
    {
        $this->availableWhatsAppTemplates = collect();
        $this->interviewTypes = $this->interviewTypes();
        $this->positions = $this->positions();
        $this->availableEventLocations = collect();
    }
}
