<?php

namespace Platform\Recruiting\Tests\Integration;

use Illuminate\Container\Container;
use Illuminate\Database\Capsule\Manager as Capsule;
use PHPUnit\Framework\TestCase;
use Platform\Recruiting\Livewire\Public\InterviewBooking;
use Platform\Recruiting\Models\RecInterviewBooking;

/**
 * Terminseite des Bewerbers bei Einzelgespraechen: erst Tag, dann Uhrzeit
 * (Messe, 17.12.2026). Schulungen behalten ihre Karten.
 */
class ZeitslotTerminseiteTest extends TestCase
{
    use MesseHarness;

    private int $stelle;
    private int $einzel;
    private int $schulung;
    private int $bewerber;
    private int $p2;

    public static function setUpBeforeClass(): void
    {
        self::starteMesse('2026-12-17 15:00:00', 3, true);
        Container::getInstance()->instance('url', new class {
            public function asset($p, $s = null) { return '/' . $p; }
            public function route($n, $p = [], $a = true) { return '/' . $n; }
        });
    }

    public static function tearDownAfterClass(): void
    {
        Container::getInstance()->forgetInstance('url');
        self::beendeMesse();
    }

    protected function setUp(): void
    {
        foreach (['rec_interviews', 'rec_interview_bookings', 'rec_interview_waitlist'] as $t) {
            Capsule::table($t)->delete();
        }
        $this->stelle = self::stelle(['beschaftigungsort_lookup_value' => 'messe_duesseldorf']);
        self::phase($this->stelle, 1);
        $this->p2 = self::phase($this->stelle, 2, ['completion_type' => 'booking', 'completion_config' => json_encode(['waitlist_enabled' => true])]);
        $this->einzel = self::zeile('rec_interview_types', ['name' => 'Einzelgespräch', 'genus' => 'n', 'is_active' => 1, 'als_zeitslots' => 1]);
        $this->schulung = self::zeile('rec_interview_types', ['name' => 'Schulung', 'genus' => 'f', 'is_active' => 1]);
        $this->bewerber = self::bewerber($this->stelle, $this->p2, [])->id;
    }

    private function termin(string $start, array $daten = []): int
    {
        return self::zeile('rec_interviews', $daten + [
            'rec_position_id' => $this->stelle, 'interview_type_id' => $this->einzel, 'title' => 'Gespräch boot',
            'location' => 'Messeplatz 1', 'starts_at' => $start . ':00', 'ends_at' => date('Y-m-d H:i:s', strtotime($start) + 1800),
            'max_participants' => 1, 'status' => 'planned', 'is_active' => 1,
        ]);
    }

    private function belege(int $termin): void
    {
        self::zeile('rec_interview_bookings', ['rec_interview_id' => $termin, 'rec_applicant_id' => self::bewerber($this->stelle, $this->p2, [])->id, 'status' => 'booked', 'is_active' => 1]);
    }

    private function seite(): TerminseiteProbe
    {
        $s = new TerminseiteProbe();
        $s->applicantId = $this->bewerber;
        $s->teamId = 3;
        $s->state = 'selection';
        $s->duzen = true;

        return $s;
    }

    private function html(TerminseiteProbe $s): string
    {
        $blade = (string) file_get_contents(dirname(__DIR__, 2) . '/resources/views/livewire/public/interview-booking.blade.php');
        // Hintergrundbild: public_path() braucht eine gebootete App.
        $blade = (string) preg_replace('/\$bgFiles = .*?;\n/', "\$bgFiles = [];\n", $blade, 1);

        return $this->rendere($blade, $s->neu(), ['slotGruppenJeStelle' => $s->slotGruppenJeStelle()] + get_object_vars($s));
    }

    private function text(string $html): string
    {
        return trim((string) preg_replace('/\s+/', ' ', html_entity_decode(strip_tags($html))));
    }

    public function testErstTagDannFreieUhrzeit(): void
    {
        $a = $this->termin('2027-01-14 10:00');
        $voll = $this->termin('2027-01-14 10:30');
        $this->belege($voll);
        $b = $this->termin('2027-01-15 11:00');

        $s = $this->seite();
        $html = $this->html($s);
        $this->assertSame(1, substr_count($html, 'Gespräch boot'), 'Titel nur einmal');
        $this->assertStringContainsString('Donnerstag, 14.01.', $html);
        $this->assertStringContainsString('Freitag, 15.01.', $html);
        $this->assertStringNotContainsString('slotWaehlen(', $html, 'vor der Tageswahl keine Uhrzeiten');

        $key = $s->slotGruppen()[0]['key'];
        $s->tagWaehlen($key, '2027-01-14');
        $html = $this->html($s);
        $this->assertStringContainsString("slotWaehlen({$a})", $html);
        $this->assertStringNotContainsString((string) "slotWaehlen({$voll})", $html, 'ausgebucht erscheint nicht');
        $this->assertStringNotContainsString("slotWaehlen({$b})", $html, 'anderer Tag');
        $this->assertStringNotContainsString('bookSlot', $html);

        $s->slotWaehlen($a);
        $html = $this->html($s);
        $this->assertStringContainsString('bookSlot', $html);
        $this->assertStringContainsString('Donnerstag, 14.01. um 10:00 Uhr', $this->text($html));

        $s->tagWaehlen($key, '2027-01-15');
        $this->assertNull($s->slotId, 'Tageswechsel verwirft die Uhrzeit');
    }

    public function testEinzigerTagIstSchonGewaehlt(): void
    {
        $a = $this->termin('2027-01-14 10:00');
        $this->assertStringContainsString("slotWaehlen({$a})", $this->html($this->seite()));
    }

    public function testBuchenUndBestaetigung(): void
    {
        $a = $this->termin('2027-01-14 10:00');
        $s = $this->seite();
        $s->slotWaehlen($a);
        $s->bookSlot();

        $this->assertSame('booked', $s->state);
        $this->assertSame(1, RecInterviewBooking::where('rec_interview_id', $a)->where('rec_applicant_id', $this->bewerber)->where('status', 'booked')->count());
        $this->assertSame('Einzelgespräch gebucht!', $s->terminGebuchtTitel);
    }

    public function testWegGeschnappteUhrzeitGibtHinweisStattStille(): void
    {
        $a = $this->termin('2027-01-14 10:00');
        $b = $this->termin('2027-01-14 10:30');
        $s = $this->seite();
        $s->slotWaehlen($a);
        $this->belege($a);
        $s->bookSlot();

        $this->assertSame('selection', $s->state);
        $this->assertNull($s->slotId);
        $html = $this->html($s);
        $this->assertStringContainsString('gerade vergeben', $html);
        $this->assertStringContainsString("slotWaehlen({$b})", $html);
        $this->assertSame(0, RecInterviewBooking::where('rec_applicant_id', $this->bewerber)->count());

        $s->slotWaehlen($b);
        $this->assertStringNotContainsString('gerade vergeben', $this->html($s));
    }

    public function testAbgesagteZeitGibtAuchHinweis(): void
    {
        $a = $this->termin('2027-01-14 10:00');
        $s = $this->seite();
        $s->slotWaehlen($a);
        Capsule::table('rec_interviews')->where('id', $a)->update(['status' => 'cancelled']);
        $s->bookSlot();
        $this->assertNotNull($s->slotVergeben);
        $this->assertNull($s->slotId);
    }

    public function testSchonGebuchtImZweitenTabZeigtDieBuchung(): void
    {
        $a = $this->termin('2027-01-14 10:00');
        $b = $this->termin('2027-01-14 10:30');
        $s = $this->seite();
        $s->slotWaehlen($a);
        self::zeile('rec_interview_bookings', ['rec_interview_id' => $b, 'rec_applicant_id' => $this->bewerber, 'status' => 'booked', 'is_active' => 1]);
        $s->bookSlot();

        $this->assertSame('booked', $s->state);
        $this->assertNull($s->slotVergeben);
        $this->assertSame(1, RecInterviewBooking::where('rec_applicant_id', $this->bewerber)->count());
    }

    public function testHinweisNurAufDerBetroffenenKarte(): void
    {
        $a = $this->termin('2027-01-14 10:00');
        $this->termin('2027-01-14 10:30');
        $this->termin('2027-02-01 10:00', ['title' => 'Gespräch ProWein']);
        $s = $this->seite();
        $s->slotWaehlen($a);
        $this->belege($a);
        $s->bookSlot();
        $this->assertSame(1, substr_count($this->html($s), 'gerade vergeben'));
    }

    public function testNachVerpassterBenachrichtigungErklaertDieKarteDasErneuteEintragen(): void
    {
        $this->belege($this->termin('2027-01-14 10:00'));
        self::zeile('rec_interview_waitlist', ['rec_applicant_id' => $this->bewerber, 'wunschorte' => '["messe_duesseldorf"]', 'armed' => 1, 'enrolled_at' => now(), 'notified_at' => now()]);
        $html = $this->html($this->seite());
        $this->assertStringContainsString('schon wieder weg', $html);
        $this->assertStringContainsString('wire:click="joinWaitlist"', $html);
    }

    public function testVonAussenNichtAufrufbarUndNichtVerstellbar(): void
    {
        foreach (['slotGruppen', 'slotGruppenJeStelle'] as $m) {
            $this->assertFalse((new \ReflectionMethod(InterviewBooking::class, $m))->isPublic(), $m . ' gaebe ganze Modelle an den Browser');
        }
        foreach (['applicantId', 'teamId'] as $p) {
            $this->assertNotEmpty((new \ReflectionProperty(InterviewBooking::class, $p))->getAttributes(\Livewire\Attributes\Locked::class), $p);
        }
    }

    public function testGleicheUhrzeitErscheintEinmal(): void
    {
        $a = $this->termin('2027-01-14 10:00');
        $this->termin('2027-01-14 10:00');
        $this->assertSame(1, substr_count($this->html($this->seite()), 'wire:click="slotWaehlen('));

        $this->belege($a);
        $this->assertSame(1, substr_count($this->html($this->seite()), 'wire:click="slotWaehlen('), 'der zweite Platz zur selben Zeit bleibt');
    }

    public function testAllesVollBietetDieWarteliste(): void
    {
        $this->belege($this->termin('2027-01-14 10:00'));
        $s = $this->seite();
        $html = $this->html($s);
        $this->assertStringContainsString('Alle Uhrzeiten sind vergeben', $html);
        $this->assertSame(1, substr_count($html, 'wire:click="joinWaitlist"'));

        $s->joinWaitlist();
        $html = $this->html($s);
        $this->assertStringContainsString('Du stehst auf der Warteliste', $html);
        $this->assertStringNotContainsString('wire:click="joinWaitlist"', $html);
    }

    public function testZweiMessenSindZweiKartenMitEigenemTag(): void
    {
        $this->termin('2027-01-14 10:00');
        $this->termin('2027-01-15 10:00');
        $this->termin('2027-02-01 10:00', ['title' => 'Gespräch ProWein']);
        $this->termin('2027-02-02 10:00', ['title' => 'Gespräch ProWein']);

        $s = $this->seite();
        [$boot, $prowein] = $s->slotGruppen();
        $this->assertSame(['Gespräch boot', 'Gespräch ProWein'], [$boot['titel'], $prowein['titel']]);
        $s->tagWaehlen($boot['key'], '2027-01-15');
        [$boot, $prowein] = $s->slotGruppen();
        $this->assertSame('2027-01-15', $boot['aktiverTag']);
        $this->assertNull($prowein['aktiverTag']);
    }

    public function testSchulungenBehaltenIhreKarten(): void
    {
        $s1 = $this->termin('2027-01-14 10:00', ['interview_type_id' => $this->schulung, 'title' => 'Schulung Service', 'max_participants' => 10]);
        $s2 = $this->termin('2027-01-15 10:00', ['interview_type_id' => null, 'title' => 'Ohne Art', 'max_participants' => 1]);
        $this->belege($s2);

        $html = $this->html($this->seite());
        $this->assertStringContainsString("bookInterview({$s1})", $html);
        $this->assertStringContainsString("joinInterviewWaitlist({$s2})", $html);
        $this->assertStringContainsString('Nimm den Ort', $html);
        $this->assertStringNotContainsString('slotWaehlen', $html);
        $this->assertStringNotContainsString('tagWaehlen', $html);
    }

    public function testSchulungUndEinzelgespraechNebeneinander(): void
    {
        $s1 = $this->termin('2027-01-14 10:00', ['interview_type_id' => $this->schulung, 'title' => 'Schulung Service', 'max_participants' => 10]);
        $e1 = $this->termin('2027-01-14 12:00');

        $html = $this->html($this->seite());
        $this->assertStringContainsString("bookInterview({$s1})", $html);
        $this->assertStringContainsString("slotWaehlen({$e1})", $html);
        $this->assertStringNotContainsString("bookInterview({$e1})", $html);
    }

    public function testMigrationStelltNurDasEinzelgespraechUm(): void
    {
        $m = require dirname(__DIR__, 2) . '/database/migrations/2026_12_17_000006_add_als_zeitslots_to_rec_interview_types.php';
        $m->down();
        $m->up();

        $this->assertSame(1, (int) Capsule::table('rec_interview_types')->where('id', $this->einzel)->value('als_zeitslots'));
        $this->assertSame(0, (int) Capsule::table('rec_interview_types')->where('id', $this->schulung)->value('als_zeitslots'));
    }
}

/** #[Computed] gibt es nur im Livewire-Lebenszyklus — hier als echte Properties, vor jedem Rendern frisch. */
final class TerminseiteProbe extends InterviewBooking
{
    public $visibleInterviews;
    public $existingBooking;
    public $waitlistEnabled;
    public $waitlistEntry;
    public $interviewWaitlistEntries;
    public $ortResolvable;

    public function slotGruppen(?iterable $termine = null): array
    {
        return parent::slotGruppen($termine);
    }

    public function slotGruppenJeStelle(): array
    {
        $this->neu();

        return parent::slotGruppenJeStelle();
    }

    public function neu(): self
    {
        foreach (['visibleInterviews', 'existingBooking', 'waitlistEnabled', 'waitlistEntry', 'interviewWaitlistEntries', 'ortResolvable'] as $c) {
            $this->{$c} = $this->{$c}();
        }

        return $this;
    }

    public function joinWaitlist(): void
    {
        $this->neu();
        parent::joinWaitlist();
    }
}
