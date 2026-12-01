<?php

namespace Platform\Recruiting\Console\Commands;

use Illuminate\Console\Command;
use Platform\Crm\Models\CommsChannel;
use Platform\Crm\Services\Comms\PostmarkEmailService;
use Platform\Recruiting\Services\Vorschuss\SepaUeberweisung;
use Platform\Recruiting\Services\Vorschuss\VorschussEinstellungen;
use Platform\Recruiting\Services\Vorschuss\VorschussLaeufe;

/**
 * Täglich 17 Uhr (Markus 11.11.2026): freigegebene Vorschüsse je Firma zu einer SEPA-Datei bündeln und
 * einen Hinweis schicken. Die Mail enthält KEINE Kontodaten, nur Anzahl, Summe und den Link zum Download
 * im HCM (Sebastian 20.11.2026). Ohne Schalter oder ohne neue Datei und ohne Probleme: nichts.
 */
class VorschussSepaLauf extends Command
{
    protected $signature = 'recruiting:vorschuss-sepa {--dry-run : nur anzeigen, was gebündelt würde – nichts erzeugen, nichts senden}';

    protected $description = 'Vorschüsse zu SEPA-Dateien bündeln und Hinweis-Mail senden';

    public function handle(VorschussEinstellungen $einst, VorschussLaeufe $laeufe): int
    {
        $team = $einst->teamId();
        if ($team === 0 || !$einst->aktiv()) {
            $this->info('Vorschuss ausgeschaltet oder kein Team-Anker – nichts zu tun.');

            return self::SUCCESS;
        }
        if ($this->option('dry-run')) {
            $n = \Platform\Recruiting\Models\RecVorschuss::query()->where('status', 'freigegeben')->whereNull('rec_vorschuss_lauf_id')->count();
            $this->line("{$n} freigegebene Vorschüsse warten auf eine SEPA-Datei.");

            return self::SUCCESS;
        }

        $ergebnis = $laeufe->erzeugen(now());
        if ($ergebnis['laeufe'] === [] && $ergebnis['probleme'] === []) {
            $this->info('Keine neuen Vorschüsse.');

            return self::SUCCESS;
        }

        [$betreff, $text, $html] = self::inhalt($ergebnis['laeufe'], $ergebnis['probleme'], self::link());
        $this->line($text);

        $empfaenger = $einst->mailEmpfaenger();
        if ($empfaenger === []) {
            $this->warn('Keine Empfänger eingetragen – Dateien liegen im HCM, keine Mail gesendet.');

            return self::SUCCESS;
        }
        $kanal = CommsChannel::query()->where('team_id', $team)->where('type', 'email')->where('is_active', true)->first();
        if ($kanal === null) {
            $this->error('Kein aktiver E-Mail-Kanal im Team – Dateien liegen im HCM, keine Mail gesendet.');

            return self::FAILURE;
        }
        $fehler = 0;
        foreach ($empfaenger as $an) {
            try {
                app(PostmarkEmailService::class)->send(channel: $kanal, to: $an, subject: $betreff, htmlBody: $html, textBody: $text, opt: ['tag' => 'vorschuss-sepa']);
            } catch (\Throwable $e) {
                $fehler++;
                report($e);
                $this->error('Fehler bei ' . $an . ': ' . $e->getMessage());
            }
        }

        return $fehler === 0 ? self::SUCCESS : self::FAILURE;
    }

    /**
     * @param list<\Platform\Recruiting\Models\RecVorschussLauf> $laeufe
     * @param list<string> $probleme
     * @return array{0:string, 1:string, 2:string}
     */
    public static function inhalt(array $laeufe, array $probleme, ?string $link): array
    {
        $zeilen = [];
        foreach ($laeufe as $l) {
            $zeilen[] = (VorschussEinstellungen::FIRMEN[$l->firma] ?? $l->firma) . ': ' . $l->anzahl . ' Vorschüsse, ' . str_replace('.', ',', SepaUeberweisung::betrag((int) $l->summe_cent)) . ' €';
        }
        $betreff = $laeufe === [] ? 'Vorschüsse: bitte prüfen' : 'Vorschüsse: neue SEPA-Datei zum Hochladen';
        $text = "Hallo,\n\n";
        $text .= $laeufe === [] ? "heute ist keine neue SEPA-Datei entstanden.\n" : "die SEPA-Dateien für heute liegen im HCM:\n" . implode("\n", array_map(fn ($z) => '- ' . $z, $zeilen)) . "\n";
        if ($probleme !== []) {
            $text .= "\nBitte prüfen:\n" . implode("\n", array_map(fn ($p) => '- ' . $p, $probleme)) . "\n";
        }
        if ($link !== null) {
            $text .= "\nHerunterladen und bei der Bank hochladen (mit dem Herunterladen gilt die Datei als bezahlt): {$link}\n";
        }
        $e = fn (string $t) => htmlspecialchars($t, ENT_QUOTES, 'UTF-8');
        $html = '<p>Hallo,</p>';
        $html .= $laeufe === [] ? '<p>heute ist keine neue SEPA-Datei entstanden.</p>' : '<p>die SEPA-Dateien für heute liegen im HCM:</p><ul>' . implode('', array_map(fn ($z) => '<li>' . $e($z) . '</li>', $zeilen)) . '</ul>';
        if ($probleme !== []) {
            $html .= '<p>Bitte prüfen:</p><ul>' . implode('', array_map(fn ($p) => '<li>' . $e($p) . '</li>', $probleme)) . '</ul>';
        }
        if ($link !== null) {
            $html .= '<p><a href="' . $e($link) . '">Herunterladen und bei der Bank hochladen</a> (mit dem Herunterladen gilt die Datei als bezahlt)</p>';
        }

        return [$betreff, $text, $html];
    }

    private static function link(): ?string
    {
        try {
            return route('recruiting.vorschuss.index') . '?tab=dateien';
        } catch (\Throwable) {
            return null;
        }
    }
}
