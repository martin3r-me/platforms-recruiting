<?php

namespace Platform\Recruiting\Console\Commands;

use Illuminate\Console\Command;
use Platform\Recruiting\Services\Zeit\AuscheckErinnerung;

/**
 * Erinnerung ans Auschecken (Markus 16.12.2026): alle 10 Minuten im Scheduler.
 * Was wann rausgeht, steht in AuscheckErinnerung / AuscheckErinnerungRegel.
 */
class AuscheckErinnerungSenden extends Command
{
    protected $signature = 'recruiting:auscheck-erinnerung';

    protected $description = 'Mitarbeiter, die nach Schichtende noch eingecheckt sind, per Benachrichtigung ans Auschecken erinnern';

    public function handle(): int
    {
        $dienst = app(AuscheckErinnerung::class);
        if (!$dienst->aktiv()) {
            $this->line('Aus (Schalter in den Dispo-Einstellungen oder Spalten fehlen).');

            return self::SUCCESS;
        }
        $r = $dienst->lauf(now());
        $this->line('Stufe 1: ' . $r['stufe1'] . ', Stufe 2: ' . $r['stufe2']);

        return self::SUCCESS;
    }
}
