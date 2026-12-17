<?php

namespace Platform\Recruiting\Console\Commands;

use Illuminate\Console\Command;
use Platform\Recruiting\Services\Zeit\NachmeldungSammelmeldung;
use Platform\Recruiting\Services\Zeit\ZeitSchalter;

/**
 * Sammelmeldung „nachgemeldete Zeiten warten auf Freigabe“ (Markus 16.12.2026): täglich 08:00,
 * je Filiale eine Mail. Was wann gemeldet wird, steht in NachmeldungSammelmeldung.
 */
class ZeitNachmeldungenMelden extends Command
{
    protected $signature = 'recruiting:zeit-nachmeldungen-melden';

    protected $description = 'Je Filiale eine Mail über nachgemeldete Zeiten, die auf Freigabe warten';

    public function handle(): int
    {
        $team = app(ZeitSchalter::class)->teamId();
        $r = app(NachmeldungSammelmeldung::class)->lauf($team, now());
        if ($r === []) {
            $this->line('Nichts zu melden.');

            return self::SUCCESS;
        }
        foreach ($r as $filialNr => $n) {
            $this->line('Filiale ' . $filialNr . ': ' . $n);
        }

        return self::SUCCESS;
    }
}
