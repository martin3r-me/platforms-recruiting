<?php

namespace Platform\Recruiting\Console\Commands;

use Illuminate\Console\Command;
use Platform\Recruiting\Services\AktenZusammenfuehrung;

/**
 * Zwei Akten desselben Menschen in DERSELBEN Firma zusammenfuehren
 * (Sebastian 18.12.2026). Regeln und Begruendung: AktenZusammenfuehrung.
 *
 * Ohne --ausfuehren ist es ein Probelauf: er zeigt, was passieren wuerde,
 * und schreibt nichts. Die Ausgabe nennt nur Kennungen, Feldnamen und
 * Zahlen — keine Namen, keine Nummern, keine Inhalte.
 *
 * Welche Akte bleibt? Die, auf die ZAS zeigt (bei gleicher Personalnummer:
 * die zuletzt von uns gemeldete, siehe Lieferprotokoll) und an der die
 * laufenden Einsaetze haengen.
 *
 * Aufruf:
 *   php artisan recruiting:akten-zusammenfuehren --bleibt=4689 --weg=955
 *   php artisan recruiting:akten-zusammenfuehren --bleibt=4689 --weg=955 --ausfuehren
 */
class AktenZusammenfuehren extends Command
{
    protected $signature = 'recruiting:akten-zusammenfuehren
        {--bleibt= : rec_employees.id der Akte, die bleibt}
        {--weg= : rec_employees.id der Akte, die stillgelegt wird}
        {--ausfuehren : wirklich schreiben (ohne: Probelauf)}';

    protected $description = 'Zwei Akten desselben Menschen in derselben Firma zusammenfuehren: leere Felder fuellen, alte Akte stilllegen, nichts loeschen, nichts an ZAS';

    public function handle(): int
    {
        $bleibt = (string) $this->option('bleibt');
        $weg = (string) $this->option('weg');
        if (!ctype_digit($bleibt) || !ctype_digit($weg)) {
            $this->error('--bleibt und --weg erwarten je eine Akten-Kennung (ganze Zahl). Es wird nichts geschrieben.');

            return self::FAILURE;
        }
        $schreiben = (bool) $this->option('ausfuehren');

        try {
            $b = (new AktenZusammenfuehrung())->laufe((int) $bleibt, (int) $weg, $schreiben);
        } catch (\Throwable $e) {
            // Keine rohe Meldung: PersonLinker nennt in seinen Fehlern Handynummern.
            $this->error('Abgebrochen, es wurde nichts geschrieben (' . class_basename($e) . '). Klasse und Stelle stehen im Log.');
            try {
                // Nicht $e->getMessage(): eine QueryException traegt die Bindings (IBAN, Steuer-ID) im Text.
                \Illuminate\Support\Facades\Log::error('[Recruiting] akten-zusammenfuehren gescheitert', [
                    'bleibt' => (int) $bleibt, 'weg' => (int) $weg, 'klasse' => $e::class, 'code' => $e->getCode(),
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

        $this->line(sprintf('Akte %d bleibt, Akte %d wird stillgelegt (Firma %s).', $b['bleibt'], $b['weg'], $b['firma'] ?? '?'));

        if ($b['schon_erledigt']) {
            $this->line('Diese beiden Akten sind schon zusammengefuehrt — es gibt nichts mehr zu tun.');
            $this->hinweise($b);

            return self::SUCCESS;
        }

        if ($b['person_verlierer'] !== null) {
            $this->line(sprintf(
                'Personen-Eintrag %d bleibt (%s), Eintrag %d wird stillgelegt. Akten, die mit umziehen: %s.',
                $b['person_sieger'],
                $b['person_grund'],
                $b['person_verlierer'],
                $b['mitgezogen'] === [] ? 'keine' : implode(', ', $b['mitgezogen']),
            ));
            if ($b['nummer_gesperrt']) {
                $this->warn('Die Handynummer des stillgelegten Eintrags bleibt dort gesperrt und kann nicht mehr fuer ein Konto benutzt werden.');
            }
        } else {
            $this->line(sprintf('Personen-Eintrag: %d (beide Akten haengen danach daran).', $b['person_sieger']));
        }

        $this->line('Felder, die in der bleibenden Akte leer sind und gefuellt werden (' . count($b['gefuellt']) . '): '
            . ($b['gefuellt'] === [] ? 'keine' : implode(', ', $b['gefuellt'])));
        $this->line('Felder mit zwei verschiedenen Werten — die bleibende Akte behaelt ihren (' . count($b['widerspruch']) . '): '
            . ($b['widerspruch'] === [] ? 'keine' : implode(', ', $b['widerspruch'])));
        $this->hinweise($b);

        $this->warn('Wichtig: die stillgelegte Akte ' . $b['weg'] . ' danach nicht wieder aktivieren — sie ginge sonst mit derselben Personalnummer erneut an ZAS.');
        $this->line($schreiben
            ? 'Ausgefuehrt. Kein Export-Marker gesetzt, nichts geloescht.'
            : 'Probelauf — nichts geschrieben. Mit --ausfuehren wird es gemacht.');

        return self::SUCCESS;
    }

    /** @param array<string,mixed> $b */
    private function hinweise(array $b): void
    {
        if ($b['nur_genannt'] !== []) {
            $this->warn('Nur in der alten Akte gefuellt und bewusst NICHT uebernommen (bitte in der Akte von Hand pruefen): ' . implode(', ', $b['nur_genannt']));
        }
        if ($b['dateien'] !== []) {
            $this->line('Dateien nur in der alten Akte (bleiben dort): ' . implode(', ', $b['dateien']));
        }
        if ($b['hr_nur_alt'] !== []) {
            $this->line('HR-Daten nur in der alten Akte (bleiben dort, bitte ansehen): ' . implode(', ', $b['hr_nur_alt']));
        }
        if ($b['anhang'] !== []) {
            $teile = [];
            foreach ($b['anhang'] as $tabelle => $n) {
                $teile[] = $tabelle . ': ' . $n;
            }
            $this->line('An der alten Akte haengt noch (bleibt dort): ' . implode(', ', $teile));
        }
        if ($b['anhang_person'] !== []) {
            $teile = [];
            foreach ($b['anhang_person'] as $tabelle => $n) {
                $teile[] = $tabelle . ': ' . $n;
            }
            $this->warn('Am stillgelegten Personen-Eintrag haengt noch (bleibt dort, bitte ansehen): ' . implode(', ', $teile));
        }
        if ($b['weitere_akten'] !== []) {
            $this->line('Weitere Akten am selben Personen-Eintrag: ' . implode(', ', $b['weitere_akten']));
        }
        if ($b['andere_nummer'] !== []) {
            $this->warn('Aktive Akten, deren Handynummer von der des Personen-Eintrags abweicht: ' . implode(', ', $b['andere_nummer'])
                . ' — bitte in der Akte ueber den Konto-Kasten angleichen.');
        }
    }
}
