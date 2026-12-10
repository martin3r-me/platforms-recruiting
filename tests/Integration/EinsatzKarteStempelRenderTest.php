<?php

namespace Platform\Recruiting\Tests\Integration;

use Illuminate\Filesystem\Filesystem;
use Illuminate\View\Compilers\BladeCompiler;
use PHPUnit\Framework\TestCase;

/**
 * Die Einsatz-Karte WIRKLICH gerendert (Sebastian 10.12.2026: Ein-/Auschecken in der Karte).
 *
 * Dieselbe Vorlage ist die Seite hinter dem WhatsApp-Link — ein Laufzeitfehler darin träfe jeden Mitarbeiter.
 * blade-check übersetzt nur; hier läuft die übersetzte Vorlage mit echten Werten, einmal wie hinter dem Link
 * (kein Stempel-Stand) und einmal wie im Portal eingebettet.
 *
 * Ohne View-Fabrik: `$this` ist ein Ersatz mit genau den drei Werten, die die Vorlage von der Komponente liest;
 * `@include` löst der Ersatz für `_einsatz-stempel` echt auf, alles andere (Stil) bleibt leer.
 */
final class EinsatzKarteStempelRenderTest extends TestCase
{
    private static function uebersetzt(string $name): string
    {
        $compiler = new BladeCompiler(new Filesystem(), sys_get_temp_dir());

        return $compiler->compileString((string) file_get_contents(dirname(__DIR__, 2) . '/resources/views/livewire/public/' . $name . '.blade.php'));
    }

    /** @param array<int, array<string, mixed>> $stempel */
    private function seite(array $groups, array $stempel, bool $eingebettet, ?string $meldung = null, ?int $meldungFuer = null): string
    {
        $env = new class {
            public function addLoop($data): void {}
            public function incrementLoopIndices(): void {}
            public function popLoop(): void {}
            public function getLastLoop() { return null; }

            public function make(string $view, array $data = [], array $merge = []): object
            {
                $php = str_ends_with($view, '._einsatz-stempel') ? EinsatzKarteStempelRenderTest::teil('_einsatz-stempel') : '';

                return new class($php, $data, $this) {
                    public function __construct(private string $php, private array $data, private object $env) {}

                    public function render(): string
                    {
                        if ($this->php === '') {
                            return '';
                        }
                        $__env = $this->env;
                        extract($this->data);
                        ob_start();
                        try {
                            eval('?>' . $this->php);
                        } finally {
                            $html = ob_get_clean();
                        }

                        return $html;
                    }
                };
            }
        };

        $komponente = new class {
            public array $eventGroups = [];
            public array $stempel = [];
            public array $pastEventGroups = [];
        };
        $komponente->eventGroups = $groups;
        $komponente->stempel = $stempel;

        $vars = [
            '__env' => $env, 'eingebettet' => $eingebettet, 'firstName' => 'Erika', 'token' => 'tok-test', 'tokenInvalid' => false,
            'portalLocked' => false, 'showPast' => false, 'stempelMeldung' => $meldung, 'stempelMeldungFuer' => $meldungFuer,
        ];
        $php = self::uebersetzt('employee-assignments');
        $lauf = \Closure::bind(function () use ($php, $vars) {
            extract($vars);
            ob_start();
            try {
                eval('?>' . $php);
            } finally {
                $html = ob_get_clean();
            }

            return $html;
        }, $komponente, $komponente::class);

        return $lauf();
    }

    public static function teil(string $name): string
    {
        return self::uebersetzt($name);
    }

    /** @param list<array<string, mixed>> $tage */
    private function gruppe(int $eventId, array $tage): array
    {
        return [
            'event_id' => $eventId, 'name' => 'Gala Nacht', 'adresse' => 'Messe Düsseldorf', 'zusatz_ort' => 'Eingang Nord',
            'kleidung' => null, 'hinweis' => null, 'dress_group' => null, 'dress_hinweis' => null,
            'contact_line' => 'Sheran', 'vorlauf_minuten' => 30, 'attachments' => [],
            'all_confirmed' => true, 'has_reconfirm' => false, 'days' => $tage,
        ];
    }

    private function tag(int $assignmentId, string $datum = '01.10.2026'): array
    {
        return [
            'datum' => $datum, 'von' => '14:00', 'bis' => '22:00', 'taetigkeit' => 'Service', 'assignment_id' => $assignmentId,
            'dress' => null, 'dress_text' => null, 'arrival' => null, 'confirmed' => true, 'individual_note' => null,
            'note_new' => false, 'reconfirm' => false, 'previous_label' => null,
        ];
    }

    private function zeile(int $assignmentId, array $attr = []): array
    {
        return array_merge([
            'assignment_id' => $assignmentId, 'event_id' => 77, 'name' => 'Gala Nacht', 'tag' => '01.10.2026', 'soll' => '14:00–22:00',
            'zustand' => 'offen', 'kommen' => null, 'gehen' => null, 'pause' => null, 'arbeitszeit' => null,
            'kann_kommen' => true, 'kann_gehen' => false, 'heute' => true, 'fenster_vorbei' => false,
            'nur_teamleiter' => false, 'ende_vorbei' => false,
        ], $attr);
    }

    public function test_hinter_dem_link_ohne_ein_und_auschecken(): void
    {
        $html = $this->seite([$this->gruppe(77, [$this->tag(5)])], [], false);

        $this->assertStringContainsString('id="einsatz-77"', $html);
        $this->assertStringContainsString('Messe Düsseldorf', $html);
        $this->assertStringContainsString('✓ Bestätigt — danke!', $html);
        $this->assertStringNotContainsString('checken', $html);
        $this->assertStringNotContainsString('$parent', $html);
    }

    public function test_im_portal_steht_einchecken_in_der_karte_des_einsatzes(): void
    {
        $html = $this->seite(
            [$this->gruppe(77, [$this->tag(5)]), $this->gruppe(78, [$this->tag(6, '02.10.2026')])],
            [5 => $this->zeile(5)],
            true,
        );

        $this->assertSame(1, substr_count($html, 'wire:click="$parent.stempelKommen(5)"'));
        $this->assertStringNotContainsString('stempelKommen(6)', $html, 'der andere Einsatz hat kein offenes Fenster');
        // In der Karte 77, vor der Karte 78 — und in der Karte NACH Ort/Adresse.
        $k77 = strpos($html, 'id="einsatz-77"');
        $k78 = strpos($html, 'id="einsatz-78"');
        $knopf = strpos($html, 'stempelKommen(5)');
        $this->assertTrue($k77 < $knopf && $knopf < $k78);
        // Jede Karte trägt ihren eigenen Kalender-Knopf (Sebastian 10.12.2026).
        $this->assertSame(1, substr_count($html, 'href="/recruiting/einsaetze/tok-test/kalender/77.ics"'));
        $this->assertSame(1, substr_count($html, 'href="/recruiting/einsaetze/tok-test/kalender/78.ics"'));
        $this->assertSame(2, substr_count($html, 'In meinen Kalender legen'));
        $this->assertTrue(strpos($html, 'Messe Düsseldorf') < $knopf);
    }

    public function test_mehrere_tage_jeder_tag_mit_eigenem_stand(): void
    {
        $html = $this->seite(
            [$this->gruppe(77, [$this->tag(5), $this->tag(6, '02.10.2026')])],
            [
                5 => $this->zeile(5, ['zustand' => 'eingecheckt', 'kommen' => '13:52', 'kann_kommen' => false, 'kann_gehen' => true]),
                6 => $this->zeile(6, ['tag' => '02.10.2026']),
            ],
            true,
        );

        $this->assertStringContainsString('01.10.2026 · 14:00–22:00 Uhr', $html);
        $this->assertStringContainsString('Eingecheckt um 13:52', $html);
        $this->assertStringContainsString('$parent.stempelGehen(5)', $html);
        $this->assertStringContainsString('02.10.2026 · 14:00–22:00 Uhr', $html);
        $this->assertStringContainsString('$parent.stempelKommen(6)', $html);
    }

    public function test_meldung_steht_an_der_betroffenen_einbuchung(): void
    {
        $html = $this->seite([$this->gruppe(77, [$this->tag(5)])], [5 => $this->zeile(5)], true, 'Einchecken geht ab 13:30 Uhr.', 5);
        $this->assertSame(1, substr_count($html, 'Einchecken geht ab 13:30 Uhr.'));
        $this->assertStringContainsString('class="st-meldung"', $html);

        // Die Einbuchung hat keine Zeile mehr (Fenster abgelaufen): die Meldung geht trotzdem nicht verloren.
        $ohne = $this->seite([$this->gruppe(77, [$this->tag(5)])], [], true, 'Das geht gerade nicht.', 5);
        $this->assertSame(1, substr_count($ohne, 'Das geht gerade nicht.'));
        $this->assertStringContainsString('class="stempel-hinweis"', $ohne);
    }

    /** Noch eingecheckt, der Einsatz steht aber nicht mehr in der Liste: Auschecken bleibt erreichbar. */
    public function test_offener_stempel_ohne_karte_bleibt_bedienbar(): void
    {
        $html = $this->seite([], [9 => $this->zeile(9, ['zustand' => 'eingecheckt', 'kommen' => '13:52', 'kann_kommen' => false, 'kann_gehen' => true, 'heute' => false])], true);

        $this->assertStringContainsString('Gala Nacht', $html);
        $this->assertStringContainsString('$parent.stempelGehen(9)', $html);
        $this->assertStringContainsString('01.10.2026 · 14:00–22:00 Uhr', $html);
    }
}
