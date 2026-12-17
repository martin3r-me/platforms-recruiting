<?php

namespace Platform\Recruiting\Tests\Integration;

use Illuminate\Database\Capsule\Manager as Capsule;
use PHPUnit\Framework\TestCase;
use Platform\Recruiting\Livewire\Posting\Show;
use Platform\Recruiting\Models\RecPosting;
use Platform\Recruiting\Services\PostingQuestions;

/** Abschnitt „Zusatzfragen“ auf der Ausschreibungsseite: Bedienung und echte Vorlage. */
class PostingQuestionsPageTest extends TestCase
{
    use MesseHarness;

    private int $stelle;
    private RecPosting $medica;
    private PostingQuestions $fragen;

    public static function setUpBeforeClass(): void
    {
        self::starteMesse('2026-12-17 15:00:00');
    }

    public static function tearDownAfterClass(): void
    {
        self::beendeMesse();
    }

    protected function setUp(): void
    {
        Capsule::table('core_extra_field_values')->delete();
        Capsule::table('core_extra_field_definitions')->delete();
        $this->stelle = self::stelle(['zusatzfragen_aktiv' => 1]);
        $this->medica = RecPosting::find(self::anzeige($this->stelle, 'Medica'));
        $this->fragen = new PostingQuestions();
    }

    private function seite(RecPosting $p): ZusatzfragenProbe
    {
        $s = new ZusatzfragenProbe();
        $s->posting = $p->fresh('position');

        return $s;
    }

    private function html(ZusatzfragenProbe $s): string
    {
        return $this->rendere("@include('recruiting::livewire.posting._zusatzfragen')", $s);
    }

    public function testAbschnittNurBeiFreigeschalteterStelle(): void
    {
        $this->assertStringContainsString('Zusatzfragen', $this->html($this->seite($this->medica)));

        $andere = RecPosting::find(self::anzeige(self::stelle(), 'Service'));
        $seite = $this->seite($andere);
        $this->assertSame('', trim($this->html($seite)));

        $seite->frageLabel = 'Trotzdem';
        $seite->frageHinzufuegen();
        $seite->frageVorlage('minijob');
        $this->assertCount(0, $this->fragen->fuer($andere), 'auch ein direkter Aufruf legt nichts an');
    }

    public function testFrageHinzufuegenStandardIstPflicht(): void
    {
        $s = $this->seite($this->medica);
        $s->frageLabel = 'Welche Schicht?';
        $s->frageTyp = 'select';
        $s->frageAuswahl = "Früh\n\n Spät \nFrüh";
        $s->frageHinzufuegen();

        $f = $this->fragen->fuer($this->medica)->first();
        $this->assertSame(['Früh', 'Spät'], $f->options['choices']);
        $this->assertTrue(PostingQuestions::istPflicht($f));
        $this->assertSame('', $s->frageLabel, 'Formular ist wieder leer');

        $html = $this->html($s);
        $this->assertStringContainsString('Welche Schicht?', $html);
        $this->assertStringContainsString('Früh, Spät', $html);
    }

    public function testAuswahlBrauchtZweiMoeglichkeiten(): void
    {
        $s = $this->seite($this->medica);
        $s->frageLabel = 'Welche Schicht?';
        $s->frageTyp = 'select';
        $s->frageAuswahl = 'Früh';
        $s->frageHinzufuegen();

        $this->assertTrue($s->getErrorBag()->has('frageAuswahl'));
        $this->assertCount(0, $this->fragen->fuer($this->medica));
    }

    /** Der Core baut aus den Antworten eine „in:“-Regel — ein Komma zerlegt sie, niemand koennte absenden. */
    public function testKommaInDerAuswahlWirdAbgelehnt(): void
    {
        foreach (["Ja, gerne\nNein", "\"Früh\"\nSpät"] as $auswahl) {
            $s = $this->seite($this->medica);
            $s->frageLabel = 'Lust?';
            $s->frageTyp = 'select';
            $s->frageAuswahl = $auswahl;
            $s->frageHinzufuegen();
            $this->assertTrue($s->getErrorBag()->has('frageAuswahl'), $auswahl);
        }
        $this->assertCount(0, $this->fragen->fuer($this->medica));
    }

    public function testFremdesTeamKannKeineFragenAendern(): void
    {
        $fremd = RecPosting::find(self::zeile('rec_postings', ['team_id' => 99, 'rec_position_id' => $this->stelle, 'title' => 'FREMD', 'status' => 'published']));
        $f = $this->fragen->anlegen($fremd, 'Geheim', 'text', [], true);
        $this->seite($fremd)->frageLoeschen($f->id);
        $this->assertNotNull($f->fresh());
    }

    public function testPflichtUmschaltenUndTextAendern(): void
    {
        $f = $this->fragen->anlegen($this->medica, 'Alt', 'text', [], true);
        $s = $this->seite($this->medica);

        $s->fragePflichtUmschalten($f->id);
        $this->assertFalse(PostingQuestions::istPflicht($f->fresh()));

        $s->frageBearbeiten($f->id);
        $this->assertSame('Alt', $s->frageBearbeitenLabel);
        $s->frageBearbeitenLabel = 'Neu';
        $s->frageSpeichern();
        $this->assertSame('Neu', $f->fresh()->label);
        $this->assertFalse(PostingQuestions::istPflicht($f->fresh()), 'freiwillig bleibt freiwillig');
        $this->assertNull($s->frageBearbeitenId);
    }

    public function testUebernehmenBietetNurEigeneTeamAusschreibungenMitFragen(): void
    {
        $this->fragen->vorlageUebernehmen($this->medica, 'messeerfahrung');
        $boot = RecPosting::find(self::anzeige($this->stelle, 'boot'));
        self::anzeige($this->stelle, 'Leer ohne Fragen');
        $fremd = RecPosting::find(self::zeile('rec_postings', ['team_id' => 99, 'rec_position_id' => $this->stelle, 'title' => 'FREMD', 'status' => 'published']));
        $this->fragen->anlegen($fremd, 'Geheim', 'text', [], true);

        $s = $this->seite($boot);
        $this->assertSame([$this->medica->id => 'Medica'], $s->frageQuellen());

        $s->frageQuelleId = (string) $fremd->id;
        $s->fragenUebernehmen();
        $this->assertCount(0, $this->fragen->fuer($boot));

        $s->frageQuelleId = (string) $this->medica->id;
        $s->fragenUebernehmen();
        $this->assertCount(2, $this->fragen->fuer($boot));
    }

    public function testLoeschenNenntDieZahlDerAntworten(): void
    {
        $f = $this->fragen->anlegen($this->medica, 'Tage', 'number', [], true);
        $p1 = self::phase($this->stelle, 1);
        self::bewerber($this->stelle, $p1, [$this->medica->id])->setExtraField($f->name, 2);
        $s = $this->seite($this->medica);

        $this->assertStringContainsString('1 Antwort', $this->html($s));
        $s->frageLoeschen($f->id);
        $this->assertCount(0, $this->fragen->fuer($this->medica));
    }

    public function testDieSeiteBindetDenAbschnittEin(): void
    {
        $this->assertStringContainsString(
            "@include('recruiting::livewire.posting._zusatzfragen')",
            (string) file_get_contents(dirname(__DIR__, 2) . '/resources/views/livewire/posting/show.blade.php')
        );
        $this->assertStringContainsString(
            'position.zusatzfragen_aktiv',
            (string) file_get_contents(dirname(__DIR__, 2) . '/resources/views/livewire/position/show.blade.php')
        );
        $this->assertArrayHasKey('position.zusatzfragen_aktiv', (new \Platform\Recruiting\Livewire\Position\Show())->rules());
    }
}

final class ZusatzfragenProbe extends Show
{
}
