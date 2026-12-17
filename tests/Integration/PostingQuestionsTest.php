<?php

namespace Platform\Recruiting\Tests\Integration;

use Illuminate\Database\Capsule\Manager as Capsule;
use PHPUnit\Framework\TestCase;
use Platform\Core\Models\CoreExtraFieldDefinition;
use Platform\Recruiting\Models\RecPosition;
use Platform\Recruiting\Models\RecPosting;
use Platform\Recruiting\Services\PostingQuestions;

/**
 * Zusatzfragen je Ausschreibung (Markus/Clara 17.12.2026, Messe-Einsaetze).
 *
 * Die Fragen haengen an der Ausschreibung, nicht an den Phasen der Stelle: nur
 * wer sich darauf beworben hat, bekommt sie — Pflicht allein im ersten Schritt.
 * Gegebene Antworten bleiben in der Akte, auch wenn Stelle oder Ausschreibung
 * danach wechseln.
 */
class PostingQuestionsTest extends TestCase
{
    use MesseHarness;

    private int $stelle;
    private int $p1;
    private int $p2;
    private int $p3;
    private RecPosting $medica;
    private RecPosting $boot;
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
        foreach (['core_extra_field_values', 'core_extra_field_definitions', 'rec_applicant_posting'] as $t) {
            Capsule::table($t)->delete();
        }
        $this->stelle = self::stelle(['zusatzfragen_aktiv' => 1]);
        $this->p1 = self::phase($this->stelle, 1);
        $this->p2 = self::phase($this->stelle, 2);
        $this->p3 = self::phase($this->stelle, 3);
        self::phasenFeld($this->p1, 'vorname', ['is_required' => true]);
        $this->medica = RecPosting::find(self::anzeige($this->stelle, 'Medica'));
        $this->boot = RecPosting::find(self::anzeige($this->stelle, 'boot'));
        $this->fragen = new PostingQuestions();
    }

    private static function namen($applicant): array
    {
        return $applicant->getExtraFieldDefinitions()->pluck('label')->all();
    }

    public function testNurWerSichDaraufBewirbtBekommtDieFrage(): void
    {
        $this->fragen->anlegen($this->medica, 'An wie vielen Tagen?', 'number', [], true);

        $this->assertSame(['Vorname', 'An wie vielen Tagen?'], self::namen(self::bewerber($this->stelle, $this->p1, [$this->medica->id])));
        $this->assertSame(['Vorname'], self::namen(self::bewerber($this->stelle, $this->p1, [$this->boot->id])));
    }

    public function testPflichtNurImErstenSchritt(): void
    {
        $this->fragen->anlegen($this->medica, 'An wie vielen Tagen?', 'number', [], true);
        $a = self::bewerber($this->stelle, $this->p1, [$this->medica->id]);
        $a->setExtraField('vorname', 'Ute');

        $this->assertSame(['An wie vielen Tagen?'], $a->fehlendePflichtfelder());
        $this->assertSame(50, self::frisch($a->id)->calculateProgress());

        Capsule::table('rec_applicants')->where('id', $a->id)->update(['rec_phase_id' => $this->p2]);
        $this->assertSame([], self::frisch($a->id)->fehlendePflichtfelder());
        $this->assertSame(100, self::frisch($a->id)->calculateProgress());
    }

    public function testNullTageIstEineAntwortUndSchliesstDenSchrittAb(): void
    {
        $def = $this->fragen->anlegen($this->medica, 'An wie vielen Tagen?', 'number', [], true);
        $a = self::bewerber($this->stelle, $this->p1, [$this->medica->id]);
        $a->setExtraField('vorname', 'Ute');
        $a->setExtraField($def->name, '0');

        $this->assertSame(100, self::frisch($a->id)->calculateProgress());
        $this->assertTrue(self::frisch($a->id)->isPhaseComplete());
    }

    public function testFreiwilligeFrageHaeltNiemandenAuf(): void
    {
        $def = $this->fragen->anlegen($this->medica, 'Noch etwas?', 'textarea', [], false);
        $a = self::bewerber($this->stelle, $this->p1, [$this->medica->id]);
        $a->setExtraField('vorname', 'Ute');
        $this->assertSame(100, $a->calculateProgress());

        $this->fragen->aendern($this->medica, $def->id, 'Noch etwas?', true);
        $this->assertSame(50, self::frisch($a->id)->calculateProgress());
    }

    public function testAbgeschalteteStelleFragtNichtMehrZeigtAberAntworten(): void
    {
        $def = $this->fragen->anlegen($this->medica, 'An wie vielen Tagen?', 'number', [], true);
        $mit = self::bewerber($this->stelle, $this->p1, [$this->medica->id]);
        $mit->setExtraField($def->name, 4);
        $ohne = self::bewerber($this->stelle, $this->p1, [$this->medica->id]);

        Capsule::table('rec_positions')->where('id', $this->stelle)->update(['zusatzfragen_aktiv' => 0]);

        $this->assertContains('An wie vielen Tagen?', self::namen(self::frisch($mit->id)));
        $this->assertSame(['Vorname'], self::namen(self::frisch($ohne->id)));
    }

    public function testAntwortBleibtWennDieAusschreibungGeloestWird(): void
    {
        $tage = $this->fragen->anlegen($this->medica, 'An wie vielen Tagen?', 'number', [], true);
        $this->fragen->anlegen($this->medica, 'Offen geblieben', 'text', [], false);
        $a = self::bewerber($this->stelle, $this->p1, [$this->medica->id]);
        $a->setExtraField($tage->name, 4);

        $a->postings()->detach($this->medica->id);

        $this->assertSame(['Vorname', 'An wie vielen Tagen?'], self::namen(self::frisch($a->id)), 'nur Beantwortetes bleibt');
        $this->assertSame(4.0, self::frisch($a->id)->getExtraField($tage->name));
    }

    /**
     * Beim Stellenwechsel haengt remapExtraFieldValuesToPosition() Werte ueber
     * den Namen um und verglich dabei nur die ID des Kontexts. Ausschreibung und
     * Phase zaehlen getrennt — gleiche Nummern sind normal, gleiche Namen nicht
     * auszuschliessen.
     */
    public function testAntwortUeberlebtDenStellenwechselAuchBeiGleichenNummernUndNamen(): void
    {
        $tage = $this->fragen->anlegen($this->medica, 'An wie vielen Tagen?', 'number', [], true);
        $a = self::bewerber($this->stelle, $this->p1, [$this->medica->id]);
        $a->setExtraField($tage->name, 4);
        $a->setExtraField('vorname', 'Ute');

        $neu = self::stelle(['title' => 'Köln']);
        $neuP1 = self::phase($neu, 1);
        self::phasenFeld($neuP1, 'vorname');
        self::phasenFeld($neuP1, $tage->name);

        self::frisch($a->id)->switchToPosition(RecPosition::find($neu));

        $wert = Capsule::table('core_extra_field_values')->where('definition_id', $tage->id)->first();
        $this->assertNotNull($wert, 'die Antwort bleibt an der Frage der Ausschreibung');
        $this->assertSame('Ute', self::frisch($a->id)->getExtraField('vorname'), 'Phasen-Felder ziehen weiter um');

        // ID-Kollision: ein Phasen-Feld der ALTEN Stelle, dessen Phasen-Nummer zufaellig
        // der Nummer einer Ausschreibung gleicht, wird weiter umgehaengt.
        $this->assertSame(0, Capsule::table('core_extra_field_values as v')
            ->join('core_extra_field_definitions as d', 'd.id', '=', 'v.definition_id')
            ->where('d.context_id', $this->p1)->where('d.name', 'vorname')->count());
    }

    public function testZweiAusschreibungenFragenVonBeidenGleicheFrageNurEinmal(): void
    {
        $this->fragen->anlegen($this->medica, 'An wie vielen Tagen?', 'number', [], true);
        $this->fragen->anlegen($this->medica, 'Hast du Messeschuhe?', 'ja_nein', [], true);
        $tageBoot = $this->fragen->anlegen($this->boot, 'An wie vielen Tagen?', 'number', [], true);
        $this->fragen->anlegen($this->boot, 'Segelschein?', 'ja_nein', [], true);

        $a = self::bewerber($this->stelle, $this->p1, [$this->medica->id, $this->boot->id]);
        $this->assertEqualsCanonicalizing(
            ['Vorname', 'An wie vielen Tagen?', 'Hast du Messeschuhe?', 'Segelschein?'],
            self::namen($a)
        );

        // Ist die zweite bereits beantwortet, gewinnt die beantwortete — sonst
        // verschwaende die Antwort hinter der leeren gleichnamigen Frage.
        $b = self::bewerber($this->stelle, $this->p1, [$this->boot->id]);
        $b->setExtraField($tageBoot->name, 6);
        Capsule::table('rec_applicant_posting')->insert(['rec_applicant_id' => $b->id, 'rec_posting_id' => $this->medica->id, 'applied_at' => '2026-12-02', 'created_at' => now(), 'updated_at' => now()]);
        $this->assertSame(6.0, self::frisch($b->id)->getExtraField($tageBoot->name));
    }

    public function testFragenStehenHinterDenFeldernDerStelle(): void
    {
        self::phasenFeld($this->p1, 'nachname', ['order' => 40]);
        $this->fragen->anlegen($this->medica, 'Erste', 'text', [], true);
        $this->fragen->anlegen($this->medica, 'Zweite', 'text', [], true);

        $this->assertSame(['Vorname', 'Nachname', 'Erste', 'Zweite'], self::namen(self::bewerber($this->stelle, $this->p1, [$this->medica->id])));
    }

    public function testVorlagenMitFolgefrageNurBeiJa(): void
    {
        foreach (array_keys(PostingQuestions::vorlagen()) as $key) {
            $this->fragen->vorlageUebernehmen($this->medica, $key);
            $this->fragen->vorlageUebernehmen($this->medica, $key); // zweiter Klick verdoppelt nichts
        }
        $labels = $this->fragen->fuer($this->medica)->pluck('label')->all();
        $this->assertSame([
            'An wie vielen Tagen kannst du tagsüber arbeiten?',
            'Hast du schon auf Messen gearbeitet?',
            'Wo und als was hast du auf Messen gearbeitet?',
            'Hast du zurzeit einen anderen Minijob?',
        ], $labels);

        $a = self::bewerber($this->stelle, $this->p1, [$this->medica->id]);
        $this->assertNotContains($labels[2], $a->fehlendePflichtfelder());

        $messe = $this->fragen->fuer($this->medica)->firstWhere('label', $labels[1]);
        $a->setExtraField($messe->name, 'Ja');
        $this->assertContains($labels[2], self::frisch($a->id)->fehlendePflichtfelder());

        $a->setExtraField($messe->name, 'Nein');
        $this->assertNotContains($labels[2], self::frisch($a->id)->fehlendePflichtfelder());
    }

    public function testUebernehmenVonFruehererAusschreibungOhneDoppelte(): void
    {
        $this->fragen->vorlageUebernehmen($this->medica, 'messeerfahrung');
        $this->fragen->anlegen($this->medica, 'Welche Hose?', 'select', ['Jeans', 'Anzug'], false);
        $this->fragen->anlegen($this->boot, 'Welche Hose?', 'select', ['Jeans'], true);

        $this->assertSame(2, $this->fragen->uebernehmen($this->medica, $this->boot));
        $this->assertSame(0, $this->fragen->uebernehmen($this->medica, $this->boot));

        $boot = $this->fragen->fuer($this->boot);
        $this->assertCount(3, $boot);
        $this->assertSame(['Jeans'], $boot->firstWhere('label', 'Welche Hose?')->options['choices'], 'Vorhandenes bleibt');
        $folge = $boot->firstWhere('label', 'Wo und als was hast du auf Messen gearbeitet?');
        $this->assertSame(
            $boot->firstWhere('label', 'Hast du schon auf Messen gearbeitet?')->name,
            $folge->visibility_config['groups'][0]['conditions'][0]['field']
        );
    }

    public function testLoeschenDerAusgangsfrageGibtDieFolgefrageFrei(): void
    {
        $this->fragen->vorlageUebernehmen($this->medica, 'messeerfahrung');
        $messe = $this->fragen->fuer($this->medica)->first();

        $this->fragen->loeschen($this->medica, $messe->id);

        $rest = $this->fragen->fuer($this->medica);
        $this->assertCount(1, $rest);
        $this->assertNull($rest->first()->visibility_config, 'sonst bliebe sie fuer immer unsichtbar');
    }

    public function testFremdeFrageIstUnantastbar(): void
    {
        $def = $this->fragen->anlegen($this->medica, 'Meine', 'text', [], true);
        $feld = self::phasenFeld($this->p1, 'email');

        $this->fragen->loeschen($this->boot, $def->id);
        $this->fragen->loeschen($this->medica, $feld->id);
        $this->fragen->aendern($this->medica, $feld->id, 'Kaputt', true);

        $this->assertSame(2, CoreExtraFieldDefinition::whereIn('id', [$def->id, $feld->id])->count());
        $this->assertSame('Email', $feld->fresh()->label);
    }

    public function testLangeUndGleicheFragetexte(): void
    {
        $a = $this->fragen->anlegen($this->medica, str_repeat('Überlänge ', 20), 'text', [], true);
        $b = $this->fragen->anlegen($this->medica, str_repeat('Überlänge ', 20), 'text', [], true);

        $this->assertLessThanOrEqual(64, strlen($a->name));
        $this->assertLessThanOrEqual(64, strlen($b->name));
        $this->assertNotSame($a->name, $b->name);
        $this->assertStringStartsWith('zf_', $a->name);
    }

    /**
     * Das Dashboard loest die Feldliste nur EINMAL je Phase auf. Mit Fragen an der
     * Ausschreibung haben zwei Bewerber derselben Phase verschiedene Listen.
     */
    public function testDashboardZaehltFragenNurBeiDenRichtigenBewerbern(): void
    {
        $tage = $this->fragen->anlegen($this->medica, 'An wie vielen Tagen?', 'number', [], true);
        $this->fragen->anlegen($this->boot, 'Segelschein?', 'ja_nein', [], true);
        $mitFrage = self::bewerber($this->stelle, $this->p1, [$this->medica->id]);
        $ohneAnzeige = self::bewerber($this->stelle, $this->p1, []);
        $beide = self::bewerber($this->stelle, $this->p1, [$this->medica->id, $this->boot->id]);
        $geloest = self::bewerber($this->stelle, $this->p1, [$this->medica->id]);
        $geloest->setExtraField($tage->name, 3);
        $geloest->postings()->detach();

        $alle = collect([$ohneAnzeige, $mitFrage, $beide, $geloest])->map(
            fn ($a) => self::frisch($a->id)->load(['phase', 'postings.position', 'extraFieldValues.definition'])
        );
        $dashboard = new class extends \Platform\Recruiting\Livewire\Dashboard\Dashboard {
            public $phasedApplicants;
            public $inboxApplicants = [];
            public $needsReviewApplicants = [];
        };
        $dashboard->phasedApplicants = [$alle->all()];

        $this->assertSame([
            $ohneAnzeige->id => ['filled' => 0, 'total' => 1],
            $mitFrage->id => ['filled' => 0, 'total' => 2],
            $beide->id => ['filled' => 0, 'total' => 3],
            $geloest->id => ['filled' => 1, 'total' => 2],
        ], $dashboard->extraFieldCountsMap());
    }

    /** Das echte Formular aus dem Core — ohne Core-Aenderung. */
    public function testBewerbungsformularFragtSpeichertUndFragtNichtNochmal(): void
    {
        foreach (array_keys(PostingQuestions::vorlagen()) as $key) {
            $this->fragen->vorlageUebernehmen($this->medica, $key);
        }
        $a = self::bewerber($this->stelle, $this->p1, [$this->medica->id]);
        $laden = function ($applicant) {
            $form = new \Platform\Core\Livewire\Public\PublicExtraFieldForm();
            (new \ReflectionMethod($form, 'loadFormFields'))->invoke($form, $applicant);

            return $form;
        };

        $form = $laden($a);
        $this->assertSame(
            ['Vorname', 'An wie vielen Tagen kannst du tagsüber arbeiten?', 'Hast du schon auf Messen gearbeitet?', 'Hast du zurzeit einen anderen Minijob?'],
            array_column($form->missingRequiredFields, 'label'),
            'die Folgefrage zaehlt erst nach „Ja“'
        );
        $this->assertCount(5, $form->openFieldIds, 'keine Frage landet im eingeklappten „freiwillig“-Teil');

        $ids = array_column($form->extraFieldDefinitions, 'id', 'label');
        $form->extraFieldValues[$ids['Vorname']] = 'Ute';
        $form->extraFieldValues[$ids['An wie vielen Tagen kannst du tagsüber arbeiten?']] = 0;
        $form->extraFieldValues[$ids['Hast du schon auf Messen gearbeitet?']] = 'Ja';
        $form->extraFieldValues[$ids['Wo und als was hast du auf Messen gearbeitet?']] = 'Medica, Garderobe';
        $form->extraFieldValues[$ids['Hast du zurzeit einen anderen Minijob?']] = 'Nein';
        $form->saveExtraFieldValues($a);

        $a = self::frisch($a->id);
        $this->assertTrue($a->isPhaseComplete());
        Capsule::table('rec_applicants')->where('id', $a->id)->update(['rec_phase_id' => $this->p2]);
        $a = self::frisch($a->id);
        $this->assertSame('completed', $laden($a)->state);
        $this->assertSame('Medica, Garderobe', $a->getExtraField('zf_wo_und_als_was_hast_du_auf_messen_gearbeitet'));
    }

    private static function formular($applicant): \Platform\Core\Livewire\Public\PublicExtraFieldForm
    {
        $form = new \Platform\Core\Livewire\Public\PublicExtraFieldForm();
        (new \ReflectionMethod($form, 'loadFormFields'))->invoke($form, $applicant);

        return $form;
    }

    /**
     * „Ja“ steht schon drin (Enrichment aus der Mail oder HR in der Akte): Das
     * Formular blendet Beantwortetes aus und hielte die Folgefrage dann fuer
     * versteckt — die Antwort ginge lautlos verloren.
     */
    public function testFolgefrageBleibtBeantwortbarWennJaSchonGespeichertIst(): void
    {
        $this->fragen->vorlageUebernehmen($this->medica, 'messeerfahrung');
        [$messe, $wo] = $this->fragen->fuer($this->medica)->all();
        $this->fragen->aendern($this->medica, $messe->id, 'Warst du schon auf Messen?', true);
        $a = self::bewerber($this->stelle, $this->p1, [$this->medica->id]);
        $a->setExtraField('vorname', 'Ute');
        $a->setExtraField($messe->name, 'Ja');

        $form = self::formular(self::frisch($a->id));
        $form->extraFieldValues[$wo->id] = 'Medica, Garderobe';
        $form->saveExtraFieldValues($a);

        $this->assertSame('Medica, Garderobe', self::frisch($a->id)->getExtraField($wo->name));
        $this->assertSame(100, self::frisch($a->id)->calculateProgress());
    }

    public function testNachNeinBleibtSpaeterKeinLeeresFormular(): void
    {
        $this->fragen->vorlageUebernehmen($this->medica, 'messeerfahrung');
        [$messe] = $this->fragen->fuer($this->medica)->all();
        $a = self::bewerber($this->stelle, $this->p2, [$this->medica->id]);
        $a->setExtraField('vorname', 'Ute');
        $a->setExtraField($messe->name, 'Nein');

        $this->assertSame('completed', self::formular(self::frisch($a->id))->state);
    }

    public function testOhneZusatzfragenHoechstensEineAbfrageMehr(): void
    {
        $a = self::bewerber($this->stelle, $this->p1, [$this->medica->id]);
        $a->setExtraField('vorname', 'Ute');
        $a = self::frisch($a->id);
        $b = self::frisch($a->id);
        $db = Capsule::connection();
        $db->flushQueryLog();
        $db->enableQueryLog();
        $dienst = new PostingQuestions();
        $dienst->fuerBewerber($a);
        $dienst->fuerBewerber($b);
        $anzahl = count($db->getQueryLog());
        $db->disableQueryLog();
        $this->assertSame(1, $anzahl, 'einmal je Request fuer das ganze Team');
    }
}
