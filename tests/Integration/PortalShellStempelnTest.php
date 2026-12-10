<?php

namespace Platform\Recruiting\Tests\Integration;

use Carbon\Carbon;
use Illuminate\Container\Container;
use Illuminate\Database\Capsule\Manager as Capsule;
use Illuminate\Session\ArraySessionHandler;
use Illuminate\Session\Store;
use Illuminate\Support\Facades\Facade;
use Platform\Recruiting\Livewire\Public\PortalShell;
use Platform\Recruiting\Models\RecEmployee;
use Platform\Recruiting\Services\Zeit\ZeitSchalter;
use Platform\Recruiting\Zeit\ZeitEintrag;

/** Die Stempel-Aktionen der PortalShell: ohne gueltige Sitzung passiert nichts (Spec §7.2). */
class PortalShellStempelnTest extends ZeitTestCase
{
    public static function setUpBeforeClass(): void
    {
        parent::setUpBeforeClass();
        if (!Capsule::schema()->hasTable('rec_employees')) {
            Capsule::schema()->create('rec_employees', function ($t) {
                $t->increments('id');
                $t->unsignedBigInteger('team_id')->nullable();
                $t->string('uuid', 64)->nullable();
                $t->string('portal_token', 64)->nullable();
                $t->string('first_name')->nullable();
                $t->string('last_name')->nullable();
                $t->boolean('is_active')->default(true);
                $t->boolean('is_test')->default(false);
                $t->integer('rec_person_id')->nullable();
                $t->timestamp('portal_locked_at')->nullable();
                $t->timestamp('portal_v2_since')->nullable();
                $t->softDeletes();
                $t->timestamps();
            });
        }
    }

    protected function setUp(): void
    {
        parent::setUp();
        Capsule::table('rec_employees')->delete();
        $container = Container::getInstance();
        $container->instance('session', new Store('test', new ArraySessionHandler(60)));
        Facade::clearResolvedInstance('session');
        $container->instance(ZeitSchalter::class, new class extends ZeitSchalter {
            public function aktiv(): bool
            {
                return true;
            }

            public function teamId(): int
            {
                return 1101;
            }
        });
        Carbon::setTestNow(Carbon::parse('2026-10-01 13:30', 'Europe/Berlin'));
    }

    protected function tearDown(): void
    {
        TestPortalSitzung::aufraeumen();
        $container = Container::getInstance();
        $container->forgetInstance(ZeitSchalter::class);
        unset($container[ZeitSchalter::class]);
        unset($container[\Livewire\Mechanisms\DataStore::class]);
        $container->forgetInstance('session');
        unset($container['session']);
        Facade::clearResolvedInstance('session');
        parent::tearDown();
    }

    private function shell(RecEmployee $ma): PortalShell
    {
        $s = new PortalShell();
        $s->employeeId = $ma->id;
        $s->state = 'verified';

        return $s;
    }

    private function ma(): RecEmployee
    {
        return RecEmployee::create(['id' => 901, 'team_id' => self::TEAM, 'first_name' => 'Erika', 'last_name' => 'Muster', 'is_active' => true, 'portal_v2_since' => '2026-09-24 08:00:00']);
    }

    private function einsatz(): int
    {
        return $this->assignment($this->event(), [
            'rec_employee_id' => 901, 'datum' => '2026-10-01', 'von' => '14:00', 'bis' => '22:00',
            'confirmed_at' => '2026-09-30 10:00:00', 'reminder_sent_at' => '2026-09-29 10:00:00',
        ])->id;
    }

    public function test_ohne_sitzung_passiert_nichts(): void
    {
        $ma = $this->ma();
        $id = $this->einsatz();
        $shell = $this->shell($ma);

        $shell->stempelKommen($id);

        $this->assertSame(0, ZeitEintrag::query()->count());
        $this->assertSame('unverified', $shell->state);

        $shell->state = 'verified';
        $shell->stempelGehen($id);
        $this->assertSame(0, ZeitEintrag::query()->count());
        $this->assertSame('unverified', $shell->state);
    }

    public function test_mit_sitzung_wird_gestempelt(): void
    {
        $ma = $this->ma();
        $id = $this->einsatz();
        TestPortalSitzung::oeffne(901);
        $shell = $this->shell($ma);

        $shell->stempelKommen($id);
        $e = ZeitEintrag::query()->first();
        $this->assertNotNull($e);
        $this->assertNotNull($e->kommen_at);
        $this->assertSame('verified', $shell->state);
        $this->assertNull($shell->stempelMeldung);

        $shell->stempelGehen($id);
        $this->assertNotNull(ZeitEintrag::query()->first()->gehen_at);

        // Zweiter Klick: schon, nichts Neues.
        $shell->stempelGehen($id);
        $this->assertSame(1, ZeitEintrag::query()->count());
    }

    public function test_gesperrt_zwischen_aufrufen_verweigert(): void
    {
        $ma = $this->ma();
        $id = $this->einsatz();
        TestPortalSitzung::oeffne(901);
        Capsule::table('rec_employees')->where('id', 901)->update(['portal_locked_at' => '2026-10-01 10:00:00']);
        $shell = $this->shell($ma);

        $shell->stempelKommen($id);

        $this->assertSame(0, ZeitEintrag::query()->count());
        $this->assertSame('gesperrt', $shell->state);
    }

    public function test_fremde_einbuchung_ueber_die_shell_verweigert(): void
    {
        $ma = $this->ma();
        $fremd = $this->assignment($this->event(), [
            'rec_employee_id' => 950, 'datum' => '2026-10-01', 'von' => '14:00', 'bis' => '22:00',
            'confirmed_at' => '2026-09-30 10:00:00', 'reminder_sent_at' => '2026-09-29 10:00:00',
        ])->id;
        TestPortalSitzung::oeffne(901);
        $shell = $this->shell($ma);

        $shell->stempelKommen($fremd);

        $this->assertSame(0, ZeitEintrag::query()->count());
        $this->assertSame('Das geht gerade nicht.', $shell->stempelMeldung);
    }

    /**
     * Die Einsatz-Seite hinter dem WhatsApp-Link ist ohne Anmeldung erreichbar und bekommt NIE Ein-/Auschecken
     * (Spec 2026-11-16). Seit 10.12.2026 ZEIGT dieselbe Komponente den Stempel-Stand, aber nur im Portal
     * eingebettet — und sie bucht nie selbst: keine Aktion, kein Zugriff auf Stempeluhr oder Zeitdatensatz.
     */
    public function test_einsatz_seite_bucht_nie_selbst(): void
    {
        $root = dirname(__DIR__, 2);
        $klasse = strtolower((string) file_get_contents($root . '/src/Livewire/Public/EmployeeAssignments.php'));
        foreach (['stempeluhr', 'zeiteintrag', '->kommen(', '->gehen(', 'function stempelkommen', 'function stempelgehen'] as $wort) {
            $this->assertStringNotContainsString($wort, $klasse, $wort);
        }
        $this->assertSame(1, substr_count($klasse, 'portalstempeln::class'), 'genau ein Zugriff: die Anzeige in stempel()');
        $this->assertStringContainsString('portalstempeln::class)->zeilen(', $klasse);
    }

    private function einsatzSeite(bool $eingebettet): \Platform\Recruiting\Livewire\Public\EmployeeAssignments
    {
        $c = new \Platform\Recruiting\Livewire\Public\EmployeeAssignments();
        $c->employeeId = 901;
        $c->employeeIds = [901];
        $c->eingebettet = $eingebettet;

        return $c;
    }

    public function test_einsatz_seite_hinter_dem_link_zeigt_keinen_stempel_stand(): void
    {
        $this->ma();
        $id = $this->einsatz();

        $this->assertSame([], $this->einsatzSeite(false)->stempel(), 'hinter dem WhatsApp-Link: nichts');
        $this->assertSame([], $this->einsatzSeite(true)->stempel(), 'eingebettet, aber ohne Portal-Sitzung (abgemeldet): nichts');

        TestPortalSitzung::oeffne(901);
        $this->assertSame([], $this->einsatzSeite(false)->stempel(), 'hinter dem Link auch mit Sitzung: nichts');
        $imPortal = $this->einsatzSeite(true)->stempel();
        $this->assertSame([$id], array_keys($imPortal), 'Gegenprobe: im Portal eingebettet steht die Zeile da');
        $this->assertTrue($imPortal[$id]['kann_kommen']);
        $this->assertSame((int) Capsule::table('rec_dispo_assignments')->where('id', $id)->value('rec_dispo_event_id'), $imPortal[$id]['event_id']);
    }

    public function test_einsatz_seite_gesperrt_zeigt_keinen_stempel_stand(): void
    {
        $this->ma();
        $this->einsatz();
        TestPortalSitzung::oeffne(901);
        $this->assertNotSame([], $this->einsatzSeite(true)->stempel(), 'Vorflug: ohne Sperre steht die Zeile da');
        $c = $this->einsatzSeite(true);
        $c->portalLocked = true;

        $this->assertSame([], $c->stempel());
    }

    public function test_meldung_kommt_nur_eingebettet_an_und_ist_gekuerzt(): void
    {
        $link = $this->einsatzSeite(false);
        $link->stempelGeaendert('Das geht gerade nicht.', 5);
        $this->assertNull($link->stempelMeldung);
        $this->assertNull($link->stempelMeldungFuer);

        $portal = $this->einsatzSeite(true);
        $portal->stempelGeaendert('  ' . str_repeat('x', 400) . '  ', 5);
        $this->assertSame(300, mb_strlen((string) $portal->stempelMeldung));
        $this->assertSame(5, $portal->stempelMeldungFuer);

        $portal->stempelGeaendert(null, 5);
        $this->assertNull($portal->stempelMeldung);
    }

    /** Nach dem Buchen sagt das Portal der Einsatz-Karte Bescheid — sonst zeigte sie weiter „Einchecken“. */
    public function test_portal_meldet_das_stempeln_an_die_einsatz_karte(): void
    {
        $ma = $this->ma();
        $id = $this->einsatz();
        TestPortalSitzung::oeffne(901);
        // Livewire merkt sich Ereignisse im DataStore; ohne Bindung gaebe der nackte Container je Aufruf einen neuen.
        Container::getInstance()->singleton(\Livewire\Mechanisms\DataStore::class);
        $shell = $this->shell($ma);

        $shell->stempelKommen($id);

        $ereignisse = array_map(fn ($e) => $e->serialize(), \Livewire\store($shell)->get('dispatched', []));
        $this->assertCount(1, $ereignisse);
        $this->assertSame('stempel-geaendert', $ereignisse[0]['name']);
        $this->assertSame(['meldung' => null, 'assignmentId' => $id], $ereignisse[0]['params']);

        // Ohne Sitzung: nichts gebucht, also auch nichts zu melden.
        TestPortalSitzung::aufraeumen();
        $ohne = $this->shell($ma);
        $ohne->stempelGehen($id);
        $this->assertSame([], \Livewire\store($ohne)->get('dispatched', []));
    }

    /**
     * Sebastian 10.12.2026: angezeigt wird die echte Uhrzeit des Eincheckens, gerundet wird im Hintergrund.
     * Gespeichert, gerechnet und an ZAS uebergeben wird weiter die gerundete Zeit.
     */
    public function test_eingecheckt_zeigt_die_echte_uhrzeit_gespeichert_bleibt_gerundet(): void
    {
        $ma = $this->ma();
        $id = $this->einsatz();
        TestPortalSitzung::oeffne(901);
        // Die echten Rheingedeck-Regeln (Viertelstunde) — die Test-Regeln der Basisklasse runden nicht.
        Container::getInstance()->instance(\Platform\Recruiting\Zeit\ZeitRegeln::class, new \Platform\Recruiting\Services\Zeit\RheingedeckZeitRegeln());
        Carbon::setTestNow(Carbon::parse('2026-10-01 13:37', 'Europe/Berlin'));
        $shell = $this->shell($ma);
        $shell->stempelKommen($id);

        $dienst = Container::getInstance()->make(\Platform\Recruiting\Services\Zeit\PortalStempeln::class);
        $zeile = $dienst->zeilen($ma, now())[0];
        $this->assertSame('13:30', $zeile['kommen'], 'gespeichert und gerechnet: gerundet');
        $this->assertSame('13:37', $zeile['kommen_echt'], 'angezeigt: die Uhrzeit des Tipps');
        $this->assertSame('13:30', \Platform\Recruiting\Services\Zeit\ZeitAnzeige::uhrzeit(ZeitEintrag::query()->first()->kommen_at));

        $html = $this->kachel(['stempelZeilen' => [$zeile], 'stempelMeldung' => null, 'duzen' => true]);
        $this->assertStringContainsString('Eingecheckt um 13:37', $html);
        $this->assertStringContainsString('wire:confirm="Jetzt auschecken? Danach kannst du dich für diesen Einsatz nicht wieder einchecken."', $html);
        $sie = $this->kachel(['stempelZeilen' => [$zeile], 'stempelMeldung' => null, 'duzen' => false]);
        $this->assertStringContainsString('Danach können Sie sich für diesen Einsatz nicht wieder einchecken.', $sie);

        // Das Büro trägt das Kommen später von Hand nach: der alte Tipp gilt nicht mehr, gezeigt wird die gespeicherte Zeit.
        $e = ZeitEintrag::query()->first();
        $e->kommen_at = Carbon::parse('2026-10-01 14:00', 'Europe/Berlin')->utc();
        $e->save();
        \Platform\Recruiting\Zeit\ZeitVerlauf::create([
            'rec_zeit_eintrag_id' => $e->id, 'feld' => 'kommen_at', 'alt' => 'x', 'neu' => 'y',
            'art' => 'korrektur', 'akteur_typ' => 'user', 'akteur_id' => 1, 'akteur_name' => 'Büro', 'grund' => 'Test',
        ]);
        $nach = $dienst->zeilen($ma, now())[0];
        $this->assertSame('14:00', $nach['kommen']);
        $this->assertNull($nach['kommen_echt']);
        $this->assertStringContainsString('Eingecheckt um 14:00', $this->kachel(['stempelZeilen' => [$nach], 'stempelMeldung' => null, 'duzen' => true]));
    }

    /** Passt die Verlaufszeile nicht zur gespeicherten Zeit, wird nichts geraten. */
    public function test_echte_uhrzeit_nur_wenn_sie_zur_gespeicherten_passt(): void
    {
        $ma = $this->ma();
        $id = $this->einsatz();
        TestPortalSitzung::oeffne(901);
        // Die echten Rheingedeck-Regeln (Viertelstunde) — die Test-Regeln der Basisklasse runden nicht.
        Container::getInstance()->instance(\Platform\Recruiting\Zeit\ZeitRegeln::class, new \Platform\Recruiting\Services\Zeit\RheingedeckZeitRegeln());
        Carbon::setTestNow(Carbon::parse('2026-10-01 13:37', 'Europe/Berlin'));
        $this->shell($ma)->stempelKommen($id);
        // Gespeicherte Zeit am Verlauf vorbei verändert (z. B. Umzug/Altbestand).
        ZeitEintrag::query()->update(['kommen_at' => Carbon::parse('2026-10-01 13:45', 'Europe/Berlin')->utc()]);

        $zeile = Container::getInstance()->make(\Platform\Recruiting\Services\Zeit\PortalStempeln::class)->zeilen($ma, now())[0];
        $this->assertSame('13:45', $zeile['kommen']);
        $this->assertNull($zeile['kommen_echt']);

        // Von Hand gesetzt, zufällig zur selben Minute: eine Korrektur ist kein Tipp des Mitarbeiters.
        ZeitEintrag::query()->update(['kommen_at' => Carbon::parse('2026-10-01 13:30', 'Europe/Berlin')->utc()]);
        $dienst = Container::getInstance()->make(\Platform\Recruiting\Services\Zeit\PortalStempeln::class);
        $this->assertSame('13:37', $dienst->zeilen($ma, now())[0]['kommen_echt'], 'Vorflug: ohne Korrektur gilt der Tipp');
        \Platform\Recruiting\Zeit\ZeitVerlauf::create([
            'rec_zeit_eintrag_id' => ZeitEintrag::query()->first()->id, 'feld' => 'kommen_at', 'alt' => 'x', 'neu' => 'y',
            'art' => 'korrektur', 'akteur_typ' => 'user', 'akteur_id' => 1, 'akteur_name' => 'Büro', 'grund' => 'Test',
        ]);
        $this->assertNull($dienst->zeilen($ma, now())[0]['kommen_echt']);
    }

    /** Der Block in der Einsatz-Karte, ohne View-Fabrik gerendert (reine Variablen-Vorlage). */
    private function einsatzBlock(array $zeile, bool $mitTag = false, ?string $meldung = null): string
    {
        $compiler = new \Illuminate\View\Compilers\BladeCompiler(new \Illuminate\Filesystem\Filesystem(), sys_get_temp_dir());
        $php = $compiler->compileString((string) file_get_contents(dirname(__DIR__, 2) . '/resources/views/livewire/public/_einsatz-stempel.blade.php'));
        ob_start();
        try {
            eval('?>' . $php);
        } finally {
            $html = ob_get_clean();
        }

        return $html;
    }

    public function test_block_in_der_einsatz_karte(): void
    {
        $offen = $this->einsatzBlock($this->zeile(['zustand' => 'offen', 'kommen' => null, 'kann_kommen' => true]));
        $this->assertStringContainsString('wire:click="$parent.stempelKommen(5)"', $offen);
        $this->assertStringContainsString(':disabled="gesperrt"', $offen, 'Sperre gegen Doppeltipp');
        $this->assertStringContainsString('>Einchecken</button>', $offen);
        $this->assertStringNotContainsString('Auschecken', $offen);
        $this->assertStringNotContainsString('01.10.2026', $offen, 'ein Tag: das Datum steht schon in der Karte');

        $drin = $this->einsatzBlock($this->zeile(['kann_gehen' => true]), true, 'Hat geklappt.');
        $this->assertStringContainsString('Eingecheckt um 13:52', $drin);
        $this->assertStringContainsString('$wire.$parent.stempelGehen(5) }"', $drin);
        $this->assertStringContainsString("@click=\"if (confirm('Jetzt auschecken? Danach kannst du dich für diesen Einsatz nicht wieder einchecken.')) {", $drin);
        $echt = $this->einsatzBlock($this->zeile(['kommen' => '13:30', 'kommen_echt' => '13:37']));
        $this->assertStringContainsString('Eingecheckt um 13:37', $echt);
        $this->assertStringNotContainsString('13:30', $echt);
        $this->assertStringContainsString('01.10.2026 · 14:00–22:00 Uhr', $drin, 'mehrere Tage: Tag und Schicht davor');
        $this->assertStringContainsString('Hat geklappt.', $drin);

        $fertig = $this->einsatzBlock($this->zeile(['zustand' => 'ausgecheckt', 'gehen' => '22:00', 'pause' => 45, 'arbeitszeit' => '7,25']));
        $this->assertStringContainsString('13:52 – 22:00, Pause 45 Min, Arbeitszeit 7,25 Std', $fertig);
        $this->assertStringNotContainsString('<button', $fertig);

        $tl = $this->einsatzBlock($this->zeile(['nur_teamleiter' => true]));
        $this->assertStringContainsString('erfasst bei diesem Einsatz die Teamleitung', $tl);
        $this->assertStringNotContainsString('<button', $tl);

        $vorbei = $this->einsatzBlock($this->zeile(['fenster_vorbei' => true]));
        $this->assertStringContainsString('Zeitfenster vorbei – bitte melde dich bei der Disposition.', $vorbei);
        $this->assertStringNotContainsString('<button', $vorbei);
    }

    /** Das Partial ohne View-Fabrik uebersetzen und rendern (reine Variablen-Vorlage). */
    private function kachel(array $vars): string
    {
        $compiler = new \Illuminate\View\Compilers\BladeCompiler(new \Illuminate\Filesystem\Filesystem(), sys_get_temp_dir());
        $php = $compiler->compileString((string) file_get_contents(dirname(__DIR__, 2) . '/resources/views/livewire/public/_stempel-kachel.blade.php'));
        extract($vars);
        // @foreach ruft die Schleifen-Buchfuehrung der View-Fabrik; hier ein stummer Ersatz.
        $__env = new class {
            public function addLoop($data): void {}
            public function incrementLoopIndices(): void {}
            public function popLoop(): void {}
            public function getLastLoop() { return null; }
        };
        ob_start();
        try {
            eval('?>' . $php);
        } finally {
            $html = ob_get_clean();
        }

        return $html;
    }

    /** Offener Stempel vorbereiten: mit gueltiger Sitzung kommen. */
    private function offenerStempel(): array
    {
        $ma = $this->ma();
        $id = $this->einsatz();
        TestPortalSitzung::oeffne(901);
        $shell = $this->shell($ma);
        $shell->stempelKommen($id);
        $this->assertNotNull(ZeitEintrag::query()->first()?->kommen_at, 'Vorflug: gekommen');

        return [$shell, $id];
    }

    public function test_gehen_ohne_sitzung_bleibt_offen(): void
    {
        [$shell, $id] = $this->offenerStempel();
        TestPortalSitzung::aufraeumen();
        Container::getInstance()->instance('session', new Store('leer', new ArraySessionHandler(60)));
        Facade::clearResolvedInstance('session');

        $shell->stempelGehen($id);

        $this->assertNull(ZeitEintrag::query()->first()->gehen_at);
        $this->assertSame('unverified', $shell->state);
    }

    public function test_gehen_bei_gesperrtem_portal_bleibt_offen(): void
    {
        [$shell, $id] = $this->offenerStempel();
        Capsule::table('rec_employees')->where('id', 901)->update(['portal_locked_at' => '2026-10-01 12:00:00']);

        $shell->stempelGehen($id);

        $this->assertNull(ZeitEintrag::query()->first()->gehen_at);
        $this->assertSame('gesperrt', $shell->state);
    }

    public function test_gehen_bei_inaktivem_mitarbeiter_bleibt_offen(): void
    {
        [$shell, $id] = $this->offenerStempel();
        Capsule::table('rec_employees')->where('id', 901)->update(['is_active' => 0]);

        $shell->stempelGehen($id);

        $this->assertNull(ZeitEintrag::query()->first()->gehen_at);
        $this->assertSame('weg', $shell->state);
    }

    public function test_gehen_mit_gueltiger_sitzung_gegenprobe(): void
    {
        [$shell, $id] = $this->offenerStempel();

        $shell->stempelGehen($id);

        $this->assertNotNull(ZeitEintrag::query()->first()->gehen_at);
    }

    public function test_meldung_steht_in_der_kachel_auch_ohne_zeilen(): void
    {
        $ma = $this->ma();
        $id = $this->einsatz();
        TestPortalSitzung::oeffne(901);
        $shell = $this->shell($ma);
        // Fenster ist inzwischen zu: kein Eintrag, keine Zeile.
        Carbon::setTestNow(Carbon::parse('2026-10-01 23:30', 'Europe/Berlin'));

        $shell->stempelKommen($id);

        $this->assertSame('Das geht gerade nicht.', $shell->stempelMeldung);
        $html = $this->kachel(['stempelZeilen' => [], 'stempelMeldung' => $shell->stempelMeldung, 'duzen' => true]);
        $this->assertStringContainsString('Das geht gerade nicht.', $html);
        $leer = $this->kachel(['stempelZeilen' => [], 'stempelMeldung' => null, 'duzen' => true]);
        $this->assertSame('', trim($leer));
    }

    private function zeile(array $attr = []): array
    {
        return array_merge([
            'assignment_id' => 5, 'name' => 'Gala Nacht', 'tag' => '01.10.2026', 'soll' => '14:00–22:00',
            'zustand' => 'eingecheckt', 'kommen' => '13:52', 'gehen' => null, 'pause' => null, 'arbeitszeit' => null,
            'kann_kommen' => false, 'kann_gehen' => false, 'heute' => true, 'fenster_vorbei' => false,
        ], $attr);
    }

    public function test_kachel_fensterhinweis_und_ueberschrift(): void
    {
        $vergessen = $this->zeile(['heute' => false, 'fenster_vorbei' => true]);
        $du = $this->kachel(['stempelZeilen' => [$vergessen], 'stempelMeldung' => null, 'duzen' => true]);
        $this->assertStringContainsString('Zeitfenster vorbei – bitte melde dich bei der Disposition.', $du);
        $this->assertStringContainsString('Dein Einsatz</', $du);
        $this->assertStringNotContainsString('Gehen</button>', $du);
        $sie = $this->kachel(['stempelZeilen' => [$vergessen], 'stempelMeldung' => null, 'duzen' => false]);
        $this->assertStringContainsString('Zeitfenster vorbei – bitte melden Sie sich bei der Disposition.', $sie);
        $this->assertStringContainsString('Ihr Einsatz</', $sie);

        $heute = $this->kachel(['stempelZeilen' => [$this->zeile(['kann_gehen' => true])], 'stempelMeldung' => null, 'duzen' => true]);
        $this->assertStringContainsString('Dein Einsatz heute</', $heute);
        $gemischt = $this->kachel(['stempelZeilen' => [$this->zeile(), $vergessen], 'stempelMeldung' => null, 'duzen' => false]);
        $this->assertStringContainsString('Ihr Einsatz</', $gemischt);
    }
}
