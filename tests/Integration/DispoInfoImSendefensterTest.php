<?php

namespace Platform\Recruiting\Tests\Integration;

use Illuminate\Container\Container;
use Illuminate\Support\Carbon;
use Platform\Recruiting\Models\RecDispoAssignment;
use Platform\Recruiting\Services\Zas\Dispo\DispoEmployeeGateway;

/**
 * Sheran 15.11.2026: die Mitarbeiter-Auswahl fuer Ticket/Hinweis steht direkt
 * im Fenster „Bestätigungen senden“ (kein zweites Fenster mehr). Die Auswahl
 * gilt NUR fuer die Infos — wer die Bestaetigung bekommt, bleibt unberuehrt.
 */
class DispoInfoImSendefensterTest extends DressTestCase
{
    public static function setUpBeforeClass(): void
    {
        parent::setUpBeforeClass();

        // Hinweis-Spalten der Einbuchung: ohne sie waere „Abgewaehlte bleiben
        // unberuehrt“ ein gruenes Nichts (SQLite-Spaltenluecke).
        $own = dirname(__DIR__, 2);
        foreach ([
            'database/migrations/2026_08_20_000002_add_individual_note_to_rec_dispo_assignments.php',
            'database/migrations/2026_09_03_000002_add_note_timestamp_to_rec_dispo_assignments.php',
        ] as $relative) {
            (require $own . '/' . $relative)->up();
        }
        // event() laedt die Mitarbeiter der Einbuchungen mit — leere Tabelle reicht,
        // die Kontakte liefert die Gateway-Attrappe in setUp().
        $schema = Container::getInstance()->make('db.schema');
        if (!$schema->hasTable('rec_employees')) {
            $schema->create('rec_employees', function ($t) {
                $t->id();
                $t->string('first_name')->nullable();
                $t->string('last_name')->nullable();
                $t->softDeletes();
                $t->timestamps();
            });
        }

        // addError()/resetErrorBag() brauchen die View-Schicht und einen
        // gemeinsamen DataStore — gleiches Muster wie DispoDressSendFormTest.
        Container::getInstance()->instance('view', new class {
            public function getShared(): array
            {
                return [];
            }
        });
        Container::getInstance()->singleton(\Livewire\Mechanisms\DataStore::class);
    }

    public static function tearDownAfterClass(): void
    {
        Container::getInstance()->forgetInstance('view');
        Container::getInstance()->forgetInstance(\Livewire\Mechanisms\DataStore::class);
        parent::tearDownAfterClass();
    }

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-09-30 10:00:00');

        // Kontakte ohne rec_employees-Tabelle: Name = „MA <id>“, alle mit Nummer.
        Container::getInstance()->instance(DispoEmployeeGateway::class, new class extends DispoEmployeeGateway {
            public function contacts(array $employeeIds): array
            {
                $out = [];
                foreach ($employeeIds as $id) {
                    $out[(int) $id] = ['name' => 'MA ' . $id, 'first_name' => 'MA', 'phone' => '+4915100000' . $id, 'portal_token' => 'tok-' . $id];
                }

                return $out;
            }

            public function qualifications(array $employeeIds): array
            {
                return ['byEmployee' => [], 'labels' => []];
            }
        });
    }

    protected function tearDown(): void
    {
        Container::getInstance()->forgetInstance(DispoEmployeeGateway::class);
        Carbon::setTestNow();
        parent::tearDown();
    }

    /** @return list<int> kanonische ids der Angehakten */
    private function angehakt(object $c): array
    {
        return array_values(array_map(
            fn ($p) => $p['canonical'],
            array_filter($c->infoPreview['persons'], fn ($p) => $p['selected'])
        ));
    }

    public function test_keine_dann_eine_person_und_alle_wieder_zurueck(): void
    {
        $event = $this->event();
        $a = $this->assignment($event);
        $b = $this->assignment($event);
        $this->assignment($event);

        $c = $this->dispoComponent($event->id);
        $this->assertCount(3, $this->angehakt($c), 'Ausgangslage: alle angehakt');

        $c->infoKeine();
        $this->assertSame([], $this->angehakt($c));

        $c->toggleInfoPerson((int) $b->rec_employee_id);
        $this->assertSame([(int) $b->rec_employee_id], $this->angehakt($c), 'nur die eine Person');
        $this->assertNotContains((int) $a->rec_employee_id, $this->angehakt($c));

        $c->infoAlle();
        $this->assertCount(3, $this->angehakt($c));
    }

    /**
     * Review 15.11.: nach „Keine“ gilt eine Positivliste. Wer bis zum Senden neu
     * eingebucht wird, darf ein persoenliches Ticket nicht automatisch mitbekommen.
     */
    public function test_nach_keine_ist_ein_neu_eingebuchter_nicht_automatisch_dabei(): void
    {
        $event = $this->event();
        $a = $this->assignment($event);
        $this->assignment($event);

        $c = $this->dispoComponent($event->id);
        $c->infoKeine();
        $c->toggleInfoPerson((int) $a->rec_employee_id);

        $this->assignment($event); // kommt waehrend das Fenster offen ist dazu
        $frisch = $this->dispoComponent($event->id);
        $frisch->infoNur = $c->infoNur;
        $frisch->infoExcluded = $c->infoExcluded;

        $this->assertCount(3, $frisch->infoPreview['persons']);
        $this->assertSame([(int) $a->rec_employee_id], $this->angehakt($frisch));

        // Abwahl-Modus (ohne „Keine“) bleibt wie bisher: Neue sind dabei.
        $frisch->infoAlle();
        $this->assertCount(3, $this->angehakt($frisch));
    }

    /** Aus dem Bestaetigungs-Fenster nie die Info-WhatsApp — auch nicht per direktem Aufruf. */
    public function test_send_crew_info_ist_im_sende_fenster_gesperrt(): void
    {
        $event = $this->event();
        $a = $this->assignment($event);

        $c = $this->dispoComponent($event->id);
        $c->infoImSendenUmschalten();
        $c->infoNote = 'Ticket';
        $c->infoSendWhatsApp = true;

        $c->sendCrewInfo();

        $this->assertNull($c->infoResult);
        $this->assertNull(RecDispoAssignment::find($a->id)->individual_note, 'nichts hinterlegt, nichts gesendet');
    }

    public function test_aufklappen_und_zuklappen_verwirft_die_eingaben(): void
    {
        $event = $this->event();
        $a = $this->assignment($event);

        $c = $this->dispoComponent($event->id);
        $this->assertFalse($c->infoImSenden);
        $this->assertFalse($this->callPrivate($c, 'infoStehtAn'));

        $c->infoImSendenUmschalten();
        $this->assertTrue($c->infoImSenden);
        $this->assertFalse($this->callPrivate($c, 'infoStehtAn'), 'aufgeklappt, aber leer: nichts steht an');

        $c->infoNote = 'Ticket liegt am Eingang Nord';
        $c->toggleInfoPerson((int) $a->rec_employee_id);
        $this->assertTrue($this->callPrivate($c, 'infoStehtAn'));

        $c->infoImSendenUmschalten();
        $this->assertFalse($c->infoImSenden);
        $this->assertSame('', $c->infoNote, 'Zuklappen verwirft — sonst ginge Unsichtbares mit');
        $this->assertSame([], $c->infoExcluded);
        $this->assertNull($c->infoNur);
        $this->assertFalse($this->callPrivate($c, 'infoStehtAn'));
    }

    /** Eingaben bei zugeklapptem Kasten (z. B. Reste aus „Info an Crew“) gehen nie mit der Bestaetigung mit. */
    public function test_zugeklappt_steht_nie_etwas_an(): void
    {
        $c = $this->dispoComponent($this->event()->id);
        $c->infoNote = 'Rest aus einem anderen Fenster';

        $this->assertFalse($this->callPrivate($c, 'infoStehtAn'));
    }

    public function test_hinterlegen_trifft_nur_die_angehakten(): void
    {
        $event = $this->event();
        $a = $this->assignment($event);
        $b = $this->assignment($event, ['individual_note' => '15 Min früher']);
        $x = $this->assignment($event);

        $c = $this->dispoComponent($event->id);
        $c->infoImSendenUmschalten();
        $c->infoKeine();
        $c->toggleInfoPerson((int) $a->rec_employee_id);
        $c->toggleInfoPerson((int) $b->rec_employee_id);

        $personen = array_values(array_filter($c->infoPreview['persons'], fn ($p) => $p['selected']));
        $ergebnis = $this->callPrivate($c, 'infoHinterlegen', [$personen, 'Ticket am Eingang Nord']);

        $this->assertSame(['attached' => 0, 'noted' => 2], $ergebnis);
        $this->assertSame('Ticket am Eingang Nord', RecDispoAssignment::find($a->id)->individual_note);
        $this->assertSame("15 Min früher\nTicket am Eingang Nord", RecDispoAssignment::find($b->id)->individual_note, 'bestehender Hinweis wird ergaenzt');
        $this->assertNull(RecDispoAssignment::find($x->id)->individual_note, 'Abgewaehlte bleiben unberuehrt');

        // Zweiter Lauf (z. B. Versand gescheitert, erneut geklickt): nichts doppelt.
        $nochmal = $this->callPrivate($c, 'infoHinterlegen', [$personen, 'Ticket am Eingang Nord']);
        $this->assertSame(0, $nochmal['noted']);
    }

    /**
     * Sebastian 10.12.2026: „Info an Crew“ OHNE WhatsApp erzeugte keine Benachrichtigung im Portal. Jetzt
     * kommt sie — aber nur bei denen, die den Einsatz schon sehen (angeschrieben oder bestätigt).
     */
    public function test_info_ohne_whatsapp_benachrichtigt_im_portal_nur_wer_den_einsatz_schon_sieht(): void
    {
        $push = new class implements \Platform\Recruiting\Services\Push\PortalPush {
            public array $hinweise = [];
            public function aktiv(): bool { return true; }
            public function neueAngebote(array $employeeIds): void {}
            public function hinweis(array $employeeIds, string $art): void { $this->hinweise[] = [$employeeIds, $art]; }
            public function probe(int $employeeId): void {}
        };
        Container::getInstance()->instance(\Platform\Recruiting\Services\Push\PortalPush::class, $push);
        try {
            $event = $this->event();
            $angeschrieben = $this->assignment($event, ['reminder_sent_at' => now()]);
            $bestaetigt = $this->assignment($event, ['confirmed_at' => now()]);
            $unsichtbar = $this->assignment($event);                                   // noch nicht versendet
            $abgewaehlt = $this->assignment($event, ['reminder_sent_at' => now()]);

            $c = $this->dispoComponent($event->id);
            $c->openInfoModal();
            $c->toggleInfoPerson((int) $abgewaehlt->rec_employee_id);
            $personen = array_values(array_filter($c->infoPreview['persons'], fn ($p) => $p['selected']));
            $this->assertCount(3, $personen);
            $this->callPrivate($c, 'infoPortalHinweis', [$personen]);

            $this->assertCount(1, $push->hinweise, 'EIN Auftrag');
            [$ids, $art] = $push->hinweise[0];
            sort($ids);
            $erwartet = [(int) $angeschrieben->rec_employee_id, (int) $bestaetigt->rec_employee_id];
            sort($erwartet);
            $this->assertSame($erwartet, $ids);
            $this->assertSame('einsatz_info', $art);
            $this->assertNotContains((int) $unsichtbar->rec_employee_id, $ids);

            // Niemand sieht den Einsatz: gar kein Auftrag.
            $push->hinweise = [];
            $this->callPrivate($c, 'infoPortalHinweis', [array_values(array_filter($personen, fn ($p) => empty($p['sichtbar'])))]);
            $this->assertSame([], $push->hinweise);

            // An der Quelle (der volle Versand ist in dieser Suite nicht zu booten): der Aufruf steht NUR im
            // Zweig ohne WhatsApp, nach dem Hinterlegen — mit WhatsApp käme die Benachrichtigung sonst doppelt.
            $src = (string) file_get_contents(dirname(__DIR__, 2) . '/src/Livewire/Dispo/Events/Show.php');
            $a = strpos($src, 'public function sendCrewInfo(): void');
            $methode = substr($src, $a, strpos($src, "\n    }\n", $a) - $a);
            $this->assertSame(1, substr_count($methode, '$this->infoPortalHinweis($persons);'));
            $this->assertSame(2, substr_count($src, 'infoPortalHinweis('), 'nirgends sonst aufgerufen');
            $hinterlegt = strpos($methode, '$this->infoHinterlegen($persons, $note)');
            $ohne = strpos($methode, 'if (!$sendWhatsApp) {');
            $hinweis = strpos($methode, '$this->infoPortalHinweis($persons);');
            $versand = strpos($methode, 'app(DispoInfoSender::class)->send(');
            $this->assertTrue($hinterlegt < $ohne && $ohne < $hinweis && $hinweis < $versand);
            // … und zwar IM Zweig ohne WhatsApp: vor dessen return, nicht dahinter.
            $zweigEnde = strpos($methode, 'return;', $ohne);
            $this->assertTrue($hinweis < $zweigEnde, 'Aufruf liegt vor dem return des Zweigs ohne WhatsApp');
            // Nichts Neues hinterlegt (z. B. zweiter Klick mit demselben Hinweis): keine Benachrichtigung.
            $this->assertStringContainsString("if (\$attached + (int) \$noted > 0) {\n                    \$this->infoPortalHinweis(\$persons);", $methode);
        } finally {
            Container::getInstance()->forgetInstance(\Platform\Recruiting\Services\Push\PortalPush::class);
            unset(Container::getInstance()[\Platform\Recruiting\Services\Push\PortalPush::class]);
        }
    }

    /**
     * Sebastian 10.12.2026: Schreibt die Dispo direkt an der Veranstaltung einen Hinweis (nicht über „Info an
     * Crew“), stand er bisher nur mit „NEU“ im Portal. Jetzt kommt die Benachrichtigung — nur bei echter
     * Änderung, nur wer den Einsatz schon sieht, und höchstens eine in 10 Minuten je Person.
     */
    public function test_hinweis_direkt_an_der_veranstaltung_benachrichtigt_im_portal(): void
    {
        $push = new class implements \Platform\Recruiting\Services\Push\PortalPush {
            public array $hinweise = [];
            public function aktiv(): bool { return true; }
            public function neueAngebote(array $employeeIds): void {}
            public function hinweis(array $employeeIds, string $art): void { $this->hinweise[] = [$employeeIds, $art]; }
            public function probe(int $employeeId): void {}
        };
        $c0 = Container::getInstance();
        $c0->instance(\Platform\Recruiting\Services\Push\PortalPush::class, $push);
        $c0->instance('cache', new \Illuminate\Cache\Repository(new \Illuminate\Cache\ArrayStore()));
        \Illuminate\Support\Facades\Cache::clearResolvedInstance('cache');
        try {
            $event = $this->event();
            $sieht = $this->assignment($event, ['reminder_sent_at' => now()]);
            $siehtNicht = $this->assignment($event);
            $abgesagt = $this->assignment($event, ['confirmed_at' => now(), 'declined_at' => now()]);
            $c = $this->dispoComponent($event->id);
            $id = (int) $sieht->rec_employee_id;

            $c->notes[$id] = 'Bitte 15 Min früher';
            $c->saveNote($id);
            $this->assertSame([[[$id], 'einsatz_info']], $push->hinweise);
            $this->assertSame('Bitte 15 Min früher', RecDispoAssignment::find($sieht->id)->individual_note);

            // Unverändert gespeichert (Feld nur verlassen): nichts.
            $c->saveNote($id);
            // Gleich danach nachgebessert: gespeichert, aber innerhalb von 10 Minuten keine zweite.
            $c->notes[$id] = 'Bitte 20 Min früher';
            $c->saveNote($id);
            $this->assertCount(1, $push->hinweise);
            $this->assertSame('Bitte 20 Min früher', RecDispoAssignment::find($sieht->id)->individual_note);

            // Nach 10 Minuten wieder; Leeren benachrichtigt nie.
            Carbon::setTestNow(now()->addMinutes(11));
            $c->notes[$id] = 'Eingang Nord';
            $c->saveNote($id);
            $this->assertCount(2, $push->hinweise);
            // Später unverändert gespeichert (die Sperre ist längst abgelaufen): trotzdem nichts.
            Carbon::setTestNow(now()->addMinutes(11));
            $c->saveNote($id);
            $this->assertCount(2, $push->hinweise, 'ohne Änderung keine Benachrichtigung');
            Carbon::setTestNow(now()->addMinutes(11));
            $c->notes[$id] = '';
            $c->saveNote($id);
            $this->assertCount(2, $push->hinweise);

            // Wer den Einsatz nicht sieht oder abgesagt hat: Hinweis wird gespeichert, keine Benachrichtigung.
            foreach ([$siehtNicht, $abgesagt] as $a) {
                $c->notes[(int) $a->rec_employee_id] = 'Hinweis';
                $c->saveNote((int) $a->rec_employee_id);
                $this->assertSame('Hinweis', RecDispoAssignment::find($a->id)->individual_note);
            }
            $this->assertCount(2, $push->hinweise);

            // Jede Regel der Einsatz-Seite einzeln: was das Portal nicht zeigt, wird nicht gemeldet.
            Carbon::setTestNow('2026-09-30 10:00:00');
            $faelle = [
                'falscher Status' => ['reminder_sent_at' => now(), 'status_id' => 999],
                'aus der Lieferung gefallen' => ['reminder_sent_at' => now(), 'missing_since' => now()],
                'zur Löschung gemeldet' => ['reminder_sent_at' => now(), 'deletion_marked_at' => now()],
                'Schicht längst vorbei' => ['reminder_sent_at' => now(), 'datum' => '2026-09-20'],
            ];
            foreach ($faelle as $name => $felder) {
                $a = $this->assignment($event, $felder);
                $c->notes[(int) $a->rec_employee_id] = 'Hinweis';
                $c->saveNote((int) $a->rec_employee_id);
                $this->assertCount(2, $push->hinweise, $name);
            }
            // Gegenprobe im selben Aufbau: ein sichtbarer Einsatz wird gemeldet.
            $ok = $this->assignment($event, ['confirmed_at' => now()]);
            $c->notes[(int) $ok->rec_employee_id] = 'Hinweis';
            $c->saveNote((int) $ok->rec_employee_id);
            $this->assertSame([[(int) $ok->rec_employee_id], 'einsatz_info'], $push->hinweise[2] ?? null);

            // Anhang direkt an der Person und bearbeitete Hinweis-Fassung nutzen denselben Weg (an der Quelle).
            $src = (string) file_get_contents(dirname(__DIR__, 2) . '/src/Livewire/Dispo/Events/Show.php');
            $this->assertMatchesRegularExpression('/->putUpload\(\$this->eventId, \$this->attachmentEmployeeId, \$file, auth\(\)->id\(\)\);\s+\}\s+\$this->einsatzInfoHinweis\(\[\(int\) \$this->attachmentEmployeeId\]\);/', $src);
            $this->assertStringContainsString("if (!\$this->noteVariantSilent && trim((string) \$this->noteVariantDraft) !== '') {\n            \$this->einsatzInfoHinweis(", $src, '„still“ = ohne Benachrichtigung');
            $this->assertSame(4, substr_count($src, 'einsatzInfoHinweis('), 'Definition + genau drei Aufrufer');
        } finally {
            $c0->forgetInstance(\Platform\Recruiting\Services\Push\PortalPush::class);
            unset($c0[\Platform\Recruiting\Services\Push\PortalPush::class]);
            $c0->forgetInstance('cache');
            unset($c0['cache']);
            \Illuminate\Support\Facades\Cache::clearResolvedInstance('cache');
        }
    }

    public function test_info_an_crew_von_der_seite_bleibt_wie_bisher(): void
    {
        $event = $this->event();
        $this->assignment($event);

        $c = $this->dispoComponent($event->id);
        $c->infoImSenden = true;
        $c->openInfoModal();

        $this->assertTrue($c->showInfoModal);
        $this->assertTrue((bool) $c->infoSendWhatsApp, 'von der VA-Seite: WhatsApp wie bisher vorbelegt');
        $this->assertFalse($c->infoImSenden);

        $c->closeInfoModal();
        $this->assertFalse($c->showInfoModal);
        $this->assertFalse($c->showSendModal, 'kein Sprung ins Bestaetigungs-Fenster');
    }

    /**
     * Vertrag an der Quelle (der volle Versand braucht Vorlagen, Kanal und Meta —
     * in dieser Suite nicht zu booten): geprueft wird vor allem Speichern,
     * hinterlegt wird vor dem Versand, und die Empfaenger der Bestaetigung
     * kommen ausschliesslich aus sendPreview — nie aus der Info-Auswahl.
     */
    public function test_reihenfolge_und_trennung_im_versand(): void
    {
        $src = (string) file_get_contents(dirname(__DIR__, 2) . '/src/Livewire/Dispo/Events/Show.php');
        $a = strpos($src, 'private function doSendConfirmations(): void');
        $methode = substr($src, $a, strpos($src, 'public function render()', $a) - $a);

        $pruefen = strpos($methode, '$this->infoStehtAn()');
        $eskalation = strpos($methode, '$this->persistEscalation()');
        $hinterlegen = strpos($methode, '$this->infoHinterlegen($infoPersonen');
        // Seit 19.11.2026 geht der Versand ueber die Warteschlange (versandImHintergrund).
        $senden = strpos($methode, '$this->versandImHintergrund($recipients, (int) $templateId, $escDue)');
        $this->assertStringContainsString('$recipients = array_values($preview[\'recipients\']);', $methode, 'Empfaenger nur aus sendPreview');

        $this->assertNotFalse($pruefen);
        $this->assertNotFalse($hinterlegen);
        $this->assertNotFalse($senden);
        $this->assertLessThan($eskalation, $pruefen, 'Infos pruefen, bevor irgendetwas gespeichert wird');
        $this->assertLessThan($senden, $hinterlegen, 'erst hinterlegen, dann senden');
        $this->assertSame(1, substr_count($methode, '$this->versandImHintergrund('), 'genau ein Versand');
        $this->assertSame(0, substr_count($methode, '->send('), 'kein Versand mehr im Seitenaufruf');
        $this->assertStringNotContainsString('infoSendWhatsApp', $methode, 'aus dem Bestaetigungs-Fenster nie die WhatsApp „Neue Infos“');

        $blade = (string) file_get_contents(dirname(__DIR__, 2) . '/resources/views/livewire/dispo/events/show.blade.php');
        $this->assertSame(2, substr_count($blade, "@include('recruiting::livewire.dispo.events._info-felder')"), 'gleiche Felder in beiden Fenstern');
        $this->assertStringContainsString('nur für Datei und Hinweis', $blade);
    }
}
