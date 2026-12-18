<?php

namespace Platform\Recruiting\Console\Commands;

use Illuminate\Console\Command;
use Platform\Recruiting\Services\PersonenZusammenlegung;

/**
 * Die Akten eines Menschen an EINEN Personen-Eintrag haengen (Sebastian
 * 18.12.2026). Regeln und Begruendung: PersonenZusammenlegung. An den Akten
 * selbst aendert sich nichts; nichts geht an ZAS.
 *
 * Ohne --ausfuehren ist es ein Probelauf. Die Ausgabe nennt nur Kennungen,
 * Tabellennamen und Zahlen — keine Namen, keine Nummern.
 *
 * Aufruf:
 *   php artisan recruiting:personen-zusammenlegen --akten=368,1608
 *   php artisan recruiting:personen-zusammenlegen --akten=368,1608 --ausfuehren
 *   php artisan recruiting:personen-zusammenlegen --akten=439,1870 --nummer-von=439
 */
class PersonenZusammenlegen extends Command
{
    protected $signature = 'recruiting:personen-zusammenlegen
        {--akten= : rec_employees.id, komma-getrennt — je eine Akte von jedem Personen-Eintrag desselben Menschen}
        {--nummer-von= : nur wenn mehrere Eintraege eine Handynummer haben: die Akte, deren Nummer bleibt}
        {--ausfuehren : wirklich schreiben (ohne: Probelauf)}';

    protected $description = 'Akten eines Menschen an einen Personen-Eintrag haengen (Akten bleiben unveraendert, nichts an ZAS)';

    public function handle(): int
    {
        $teile = array_values(array_filter(array_map('trim', explode(',', (string) $this->option('akten'))), fn ($t) => $t !== ''));
        $von = $this->option('nummer-von');
        if ($teile === [] || array_filter($teile, fn ($t) => !ctype_digit($t)) !== [] || ($von !== null && $von !== '' && !ctype_digit((string) $von))) {
            $this->error('--akten erwartet Akten-Kennungen (ganze Zahlen, komma-getrennt), --nummer-von eine davon. Es wird nichts geschrieben.');

            return self::FAILURE;
        }
        $schreiben = (bool) $this->option('ausfuehren');

        try {
            $b = (new PersonenZusammenlegung())->laufe(array_map('intval', $teile), ($von === null || $von === '') ? null : (int) $von, $schreiben);
        } catch (\Throwable $e) {
            $this->error('Abgebrochen, es wurde nichts geschrieben (' . class_basename($e) . '). Klasse und Stelle stehen im Log.');
            try {
                // Nicht $e->getMessage(): PersonLinker nennt Handynummern, eine QueryException die Bindings.
                \Illuminate\Support\Facades\Log::error('[Recruiting] personen-zusammenlegen gescheitert', [
                    'akten' => $teile, 'klasse' => $e::class, 'code' => $e->getCode(),
                    'ort' => basename($e->getFile()) . ':' . $e->getLine(),
                ]);
            } catch (\Throwable) {
            }

            return self::FAILURE;
        }

        if ($b['fehler'] !== null) {
            $this->error($b['fehler'] . ' Es wird nichts geschrieben.');

            return self::FAILURE;
        }

        if ($b['schon_erledigt']) {
            $this->line('Diese Akten haengen schon alle am Personen-Eintrag ' . $b['sieger'] . ' — es gibt nichts zu tun.');
            $this->hinweise($b);

            return self::SUCCESS;
        }

        $this->line(sprintf('Personen-Eintrag %d bleibt (%s). Stillgelegt: %s.', $b['sieger'], $b['grund'], implode(', ', $b['verlierer'])));
        $this->line('Akten, die umziehen: ' . implode(', ', array_keys($b['mitgezogen'])) . '. Alle Akten danach am Eintrag: ' . implode(', ', $b['akten']) . '.');
        if ($b['nummer_gesperrt'] !== []) {
            $this->warn('Die Handynummer von Eintrag ' . implode(', ', $b['nummer_gesperrt']) . ' bleibt dort gesperrt und kann nicht mehr fuer ein Konto benutzt werden.');
        }
        $this->hinweise($b);
        $this->line($schreiben
            ? 'Ausgefuehrt. An den Akten selbst wurde nichts geaendert, kein Export-Marker gesetzt.'
            : 'Probelauf — nichts geschrieben. Mit --ausfuehren wird es gemacht.');

        return self::SUCCESS;
    }

    /** @param array<string,mixed> $b */
    private function hinweise(array $b): void
    {
        foreach ($b['doppelt'] as $firma => $ids) {
            $this->warn('Zwei oder mehr AKTIVE Akten in derselben Firma — ' . $firma . ': ' . implode(', ', $ids)
                . '. Der Mensch sieht im Portal beide, bis eine stillgelegt ist.');
        }
        if ($b['andere_nummer'] !== []) {
            $this->warn('Aktive Akten, deren Handynummer von der des Personen-Eintrags abweicht: ' . implode(', ', $b['andere_nummer'])
                . ' — bitte in der Akte ueber den Konto-Kasten angleichen.');
        }
        if ($b['anhang'] !== []) {
            $teile = [];
            foreach ($b['anhang'] as $tabelle => $n) {
                $teile[] = $tabelle . ': ' . $n;
            }
            $this->warn('An den stillgelegten Eintraegen haengt noch (bleibt dort, bitte ansehen): ' . implode(', ', $teile));
        }
    }
}
