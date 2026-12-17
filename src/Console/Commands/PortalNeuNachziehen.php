<?php

namespace Platform\Recruiting\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;
use Platform\Recruiting\Services\PortalNeuFuerAlle;

/**
 * Nachzug zum Hauptschalter „Alle Mitarbeiter im neuen Portal“ (17.12.2026).
 *
 * Läuft alle zehn Minuten. Schalter aus ⇒ nichts. Schalter an ⇒ jede aktive Anstellung des
 * Anker-Teams, die noch im alten Portal ist, wird umgestellt — mitsamt den übrigen Anstellungen
 * derselben Person und den Nachweisen aus den Altspalten (Regeln: PortalNeuFuerAlle).
 *
 * Neue Anstellungen stellt schon RecEmployee::created um. Der Nachzug ist für alles, was an
 * keinem Modell-Ereignis vorbeikommt: der ZAS-Import reaktiviert per Datenbank-Update.
 *
 * Ausgabe und Log: Kennungen, nie Namen. Verschickt nichts.
 */
final class PortalNeuNachziehen extends Command
{
    protected $signature = 'recruiting:portal-neu-nachziehen
        {--dry-run : Nur zeigen, wer umgestellt würde}';

    protected $description = 'Bei eingeschaltetem Schalter „Alle Mitarbeiter im neuen Portal“: aktive Anstellungen im alten Portal nachziehen';

    public function handle(PortalNeuFuerAlle $dienst): int
    {
        $probe = (bool) $this->option('dry-run');

        try {
            $e = $dienst->nachziehen($probe);
        } catch (\Throwable $ex) {
            // Nie die Meldung selbst ausgeben: bei Datenbankfehlern steht darin das SQL samt Werten.
            Log::warning('recruiting.portal_neu.nachzug_fehlgeschlagen', ['fehler' => $ex::class]);
            $this->error('Nachzug fehlgeschlagen (' . $ex::class . ') – nichts umgestellt, der nächste Lauf versucht es wieder.');

            return self::FAILURE;
        }

        if (!$e['aktiv']) {
            $this->line('Schalter „Alle aktiven Mitarbeiter nutzen das neue Portal“ ist aus – nichts zu tun.');

            return self::SUCCESS;
        }

        $anzahl = count($e['umgestellt']);
        if ($anzahl === 0 && $e['zweifel'] === []) {
            $this->line('Niemand im alten Portal – nichts zu tun.');

            return self::SUCCESS;
        }

        $liste = implode(', ', array_slice($e['umgestellt'], 0, 50)) . ($anzahl > 50 ? ' …' : '');
        if ($probe) {
            $this->info("Trockenlauf: {$anzahl} Anstellungen würden umgestellt, {$e['nachweise']} Nachweise aus den Altspalten angelegt.");
        } else {
            $this->info("{$anzahl} Anstellungen auf das neue Portal gestellt, {$e['nachweise']} Nachweise aus den Altspalten angelegt.");
            if ($anzahl > 0) {
                Log::info('recruiting.portal_neu.nachgezogen', ['anzahl' => $anzahl, 'nachweise' => $e['nachweise'], 'ids' => array_slice($e['umgestellt'], 0, 200)]);
            }
        }
        if ($liste !== '') {
            $this->line($liste);
        }
        if ($e['zweifel'] !== []) {
            $this->warn('NICHT mitgenommen, bitte prüfen (gleicher Marker, andere Nummer): ' . implode(', ', $e['zweifel']));
        }

        return self::SUCCESS;
    }
}
