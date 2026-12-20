<?php

namespace Platform\Recruiting\Console\Commands;

use Illuminate\Console\Command;
use Platform\Recruiting\Services\Zeit\FrueheCheckinsAngleichen;

/**
 * Check-ins eines Tages, die vor dem geplanten Schichtbeginn gespeichert sind, auf den Schichtbeginn setzen
 * (Markus 20.12.2026). Regeln und Begruendung: FrueheCheckinsAngleichen. Jede Aenderung steht im Verlauf der
 * Zeit (alt, neu, „System“, Grund). Nichts geht an ZAS.
 *
 * Ohne --ausfuehren ist es ein Probelauf. Die Ausgabe nennt nur Kennungen und Uhrzeiten — keine Namen.
 *
 * Aufruf:
 *   php artisan recruiting:zeit-fruehe-checkins --tag=2026-12-18
 *   php artisan recruiting:zeit-fruehe-checkins --tag=2026-12-18 --ausfuehren
 */
class ZeitFrueheCheckins extends Command
{
    protected $signature = 'recruiting:zeit-fruehe-checkins
        {--tag= : Einsatztag, JJJJ-MM-TT}
        {--team= : nur dieses Team (teams.id); ohne: alle}
        {--ausfuehren : wirklich schreiben (ohne: Probelauf)}';

    protected $description = 'Check-ins vor Schichtbeginn eines Tages auf den Schichtbeginn setzen (mit Verlauf, nichts an ZAS)';

    private const GRUENDE = [
        'von_hand' => 'von Hand gesetzt, bleibt',
        'teamleiter' => 'von Teamleiter oder Disposition eingecheckt, bleibt (bitte ansehen)',
        'einbuchung_fehlt' => 'Einbuchung gibt es nicht mehr oder sie gehoert jemand anderem, bleibt',
        'schicht_verschoben' => 'Schicht wurde nach dem Check-in verschoben, bleibt (bitte ansehen)',
        'gesperrt' => 'als erledigt gesperrt, bleibt (erst wieder oeffnen)',
        'an_zas' => 'schon an ZAS uebergeben, bleibt',
        'ende_vor_beginn' => 'Ende liegt vor dem Schichtbeginn, bleibt (bitte ansehen)',
        'beginn_krumm' => 'Schichtbeginn liegt nicht auf einer Viertelstunde, bleibt (bitte von Hand)',
    ];

    public function handle(): int
    {
        $tag = trim((string) $this->option('tag'));
        $team = $this->option('team');
        if ($tag === '' || ($team !== null && $team !== '' && !ctype_digit((string) $team))) {
            $this->error('--tag=JJJJ-MM-TT ist Pflicht, --team erwartet eine ganze Zahl. Es wird nichts geschrieben.');

            return self::FAILURE;
        }
        $schreiben = (bool) $this->option('ausfuehren');

        try {
            $b = app(FrueheCheckinsAngleichen::class)->laufe($tag, ($team === null || $team === '') ? null : (int) $team, $schreiben);
        } catch (\InvalidArgumentException) {
            $this->error('--tag erwartet ein Datum als JJJJ-MM-TT. Es wird nichts geschrieben.');

            return self::FAILURE;
        }

        foreach ($b['geaendert'] as $z) {
            $this->line(sprintf('Einbuchung %d (Akte %d): %s -> %s', $z['einbuchung'], $z['akte'], $z['alt'], $z['neu']));
        }
        foreach ($b['uebersprungen'] as $z) {
            $this->warn(sprintf('Einbuchung %d (Akte %d): %s', $z['einbuchung'], $z['akte'], self::GRUENDE[$z['grund']] ?? $z['grund']));
        }
        $this->line(sprintf(
            '%s: %d Check-in(s) vor Schichtbeginn %s, %d nicht angefasst.',
            $tag,
            count($b['geaendert']),
            $schreiben ? 'auf den Schichtbeginn gesetzt' : 'wuerden auf den Schichtbeginn gesetzt',
            count($b['uebersprungen']),
        ));
        $this->line($schreiben
            ? 'Ausgefuehrt. Jede Aenderung steht im Verlauf der Zeit.'
            : 'Probelauf — nichts geschrieben. Mit --ausfuehren wird es gemacht.');

        return self::SUCCESS;
    }
}
