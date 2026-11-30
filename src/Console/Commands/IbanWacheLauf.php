<?php

namespace Platform\Recruiting\Console\Commands;

use Illuminate\Console\Command;
use Platform\Recruiting\Models\RecEmployee;
use Platform\Recruiting\Services\Vorschuss\IbanWache;
use Platform\Recruiting\Services\Vorschuss\VorschussEinstellungen;

/**
 * Täglicher IBAN-Abgleich (IBAN-Schutz 30.11.2026): hält für jede aktive Anstellung fest, welche IBAN gerade in
 * der Akte steht. Eine neue fällt so spätestens am nächsten Tag auf — egal, auf welchem Weg sie kam — und der
 * Mitarbeiter bekommt eine Nachricht (wenn eine Vorlage gewählt ist).
 *
 * --bestand: einmal beim Start. Nimmt die heute vorhandenen IBANs als vertraut auf (nur für Anstellungen ohne
 * jede Beobachtung). Ohne diesen Lauf gelten anfangs alle IBANs als neu: Vorschüsse brauchen dann bis zum Ende
 * der Frist eine Freigabe — sicher, nur lästig.
 */
class IbanWacheLauf extends Command
{
    protected $signature = 'recruiting:iban-wache {--bestand : vorhandene IBANs beim ersten Start als vertraut aufnehmen}';

    protected $description = 'IBANs der aktiven Anstellungen abgleichen (Schutz vor unbemerkt geänderten Bankverbindungen)';

    public function handle(VorschussEinstellungen $einst, IbanWache $wache): int
    {
        $team = $einst->teamId();
        if ($team === 0) {
            $this->warn('Kein Team-Anker (recruiting.zas.inbound_team_id) – nichts zu tun.');

            return self::SUCCESS;
        }
        $bestand = (bool) $this->option('bestand');
        $n = 0;
        RecEmployee::query()
            ->where('team_id', $team)->where('is_active', true)
            ->whereNotNull('iban')->where('iban', '!=', '')
            ->select(['id', 'team_id', 'iban', 'first_name', 'phone', 'portal_token', 'portal_v2_since', 'is_active'])
            ->chunkById(200, function ($gruppe) use ($wache, $bestand, &$n) {
                foreach ($gruppe as $e) {
                    if ($wache->beobachte($e, now(), $bestand) !== null) {
                        $n++;
                    }
                }
            });
        $this->info("{$n} Anstellungen mit gültiger IBAN abgeglichen" . ($bestand ? ' (Bestand aufgenommen).' : '.'));

        return self::SUCCESS;
    }
}
