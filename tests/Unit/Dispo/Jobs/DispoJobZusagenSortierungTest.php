<?php

namespace Platform\Recruiting\Tests\Unit\Dispo\Jobs;

use Illuminate\Support\Carbon;
use PHPUnit\Framework\TestCase;
use Platform\Recruiting\Models\RecDispoJobOffer;
use Platform\Recruiting\Models\RecDispoJobOfferShift;
use Platform\Recruiting\Services\Zas\Dispo\Jobs\DispoJobZusagenSortierung as S;

/** Sheran 07.12.2026: Zusagen je Schicht standardmäßig nach Nachname, per Spaltenkopf umsortierbar. */
final class DispoJobZusagenSortierungTest extends TestCase
{
    private array $info = [];

    private function zeile(int $id, int $ma, string $um, string $listenname, array $o = []): RecDispoJobOfferShift
    {
        $z = new RecDispoJobOfferShift();
        // Zeitstempel roh setzen — ein Datumswert würde ohne Datenbank nach dem Datumsformat fragen.
        $z->setRawAttributes(['id' => $id, 'accepted_at' => Carbon::parse('2026-12-06 ' . $um)->getTimestamp()]);
        $offer = new RecDispoJobOffer();
        $offer->forceFill(['rec_employee_id' => $ma]);
        $z->setRelation('offer', $offer);
        $this->info[$ma] = $o + ['name' => $listenname, 'listenname' => $listenname, 'einsaetze' => 0, 'absagen_60' => 0,
            'ratings' => [], 'taetigkeiten' => ['Service']];

        return $z;
    }

    /** @return list<string> */
    private function namen(array $zeilen): array
    {
        return array_map(fn ($z) => $this->info[(int) $z->offer->rec_employee_id]['listenname'], $zeilen);
    }

    private function beispiel(): array
    {
        return [
            $this->zeile(1, 11, '20:16', 'Yilmaz, Fatih', ['einsaetze' => 0, 'absagen_60' => 2, 'ratings' => ['a' => 3, 'b' => 3]]),
            $this->zeile(2, 12, '20:04', 'Arlt, Eva', ['einsaetze' => 0, 'absagen_60' => 3, 'ratings' => ['a' => 2, 'b' => 2]]),
            $this->zeile(3, 13, '00:13', 'Sbaiti, Chaimae', ['einsaetze' => 1, 'taetigkeiten' => []]),
            $this->zeile(4, 14, '04:07', 'Özdemir, Ben', ['einsaetze' => 2, 'absagen_60' => 1, 'ratings' => ['a' => 4, 'b' => 4], 'taetigkeiten' => ['Spüler']]),
        ];
    }

    public function test_standard_ist_nachname_umlaut_wie_grundbuchstabe(): void
    {
        $z = S::sortiere($this->beispiel(), $this->info, S::STANDARD, 'asc', 'Service');
        $this->assertSame(['Arlt, Eva', 'Özdemir, Ben', 'Sbaiti, Chaimae', 'Yilmaz, Fatih'], $this->namen($z));
    }

    public function test_nach_zusage_zeit_auf_und_ab(): void
    {
        $this->assertSame(['Sbaiti, Chaimae', 'Özdemir, Ben', 'Arlt, Eva', 'Yilmaz, Fatih'],
            $this->namen(S::sortiere($this->beispiel(), $this->info, 'zusage', 'asc')));
        $this->assertSame(['Yilmaz, Fatih', 'Arlt, Eva', 'Özdemir, Ben', 'Sbaiti, Chaimae'],
            $this->namen(S::sortiere($this->beispiel(), $this->info, 'zusage', 'desc')));
    }

    /** Gleichstand → wer zuerst zugesagt hat. */
    public function test_einsaetze_bei_gleichstand_nach_zusage(): void
    {
        $this->assertSame(['Arlt, Eva', 'Yilmaz, Fatih', 'Sbaiti, Chaimae', 'Özdemir, Ben'],
            $this->namen(S::sortiere($this->beispiel(), $this->info, 'einsaetze', 'asc')));
    }

    /** Ohne Bewertung / ohne Tätigkeit aus ZAS steht in beiden Richtungen unten. */
    public function test_ohne_wert_immer_unten(): void
    {
        $auf = $this->namen(S::sortiere($this->beispiel(), $this->info, 'bewertung', 'asc'));
        $ab = $this->namen(S::sortiere($this->beispiel(), $this->info, 'bewertung', 'desc'));
        $this->assertSame(['Arlt, Eva', 'Yilmaz, Fatih', 'Özdemir, Ben', 'Sbaiti, Chaimae'], $auf);
        $this->assertSame(['Özdemir, Ben', 'Yilmaz, Fatih', 'Arlt, Eva', 'Sbaiti, Chaimae'], $ab);

        $t = $this->namen(S::sortiere($this->beispiel(), $this->info, 'taetigkeit', 'asc', 'Service'));
        $this->assertSame(['Arlt, Eva', 'Yilmaz, Fatih', 'Özdemir, Ben', 'Sbaiti, Chaimae'], $t, 'passt, dann andere, dann keine');
    }

    public function test_absagen_absteigend(): void
    {
        $this->assertSame(['Arlt, Eva', 'Yilmaz, Fatih', 'Özdemir, Ben', 'Sbaiti, Chaimae'],
            $this->namen(S::sortiere($this->beispiel(), $this->info, 'absagen', 'desc')));
    }

    public function test_unbekannte_spalte_faellt_auf_standard(): void
    {
        $this->assertSame(['Arlt, Eva', 'Özdemir, Ben', 'Sbaiti, Chaimae', 'Yilmaz, Fatih'],
            $this->namen(S::sortiere($this->beispiel(), $this->info, 'telefon', 'asc')));
        $this->assertSame(['name', 'asc'], S::klick('name', 'asc', 'telefon'));
    }

    /** Wie auf der VA-Seite: auf → ab → zurück auf Name. */
    public function test_klick_folge(): void
    {
        $this->assertSame(['einsaetze', 'asc'], S::klick('name', 'asc', 'einsaetze'));
        $this->assertSame(['einsaetze', 'desc'], S::klick('einsaetze', 'asc', 'einsaetze'));
        $this->assertSame(['name', 'asc'], S::klick('einsaetze', 'desc', 'einsaetze'));
        $this->assertSame(['name', 'desc'], S::klick('name', 'asc', 'name'));
        $this->assertSame(['name', 'asc'], S::klick('name', 'desc', 'name'));
    }

    public function test_ansicht_nutzt_sortierung_und_listenname(): void
    {
        $blade = file_get_contents(dirname(__DIR__, 4) . '/resources/views/livewire/dispo/jobs/show.blade.php');
        $this->assertStringContainsString('DispoJobZusagenSortierung::sortiere(', $blade);
        $this->assertStringContainsString('zusagenSortieren(', $blade);
        $this->assertStringContainsString('{{ $maListenname }}', $blade);
    }
}
