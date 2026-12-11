<?php

namespace Platform\Recruiting\Console\Commands;

use Illuminate\Console\Command;
use Platform\Recruiting\Models\RecApplicantSettings;
use Platform\Recruiting\Models\RecEmployee;
use Platform\Recruiting\Models\RecIbanBeobachtung;
use Platform\Recruiting\Services\Vorschuss\IbanWache;
use Platform\Recruiting\Services\Vorschuss\SicherheitsMail;
use Platform\Recruiting\Services\Vorschuss\VorschussEinstellungen;
use Platform\Recruiting\Services\Zas\Dispo\Jobs\DispoJobVersandweg;

/**
 * IBAN-Abgleich (IBAN-Schutz 30.11.2026): hält für jede aktive Anstellung fest, welche IBAN gerade in der Akte
 * steht, und schickt offene Nachrichten „Bankverbindung geändert“. Eine neue IBAN fällt so spätestens beim
 * nächsten Lauf auf — egal, auf welchem Weg sie kam. Läuft stündlich.
 *
 * --buero:   zusätzlich die Wechsel seit der letzten Meldung ans Büro (Hinweis-Empfänger + Freigeber), mit
 *            Personalnummer und Maske — damit jemand jeden Wechsel sieht, auch ohne WhatsApp-Vorlage und auch
 *            für die normale Lohnzahlung (die IBAN geht an ZAS). Nur noch von Hand (11.12.2026: kein Zeitplan mehr,
 *            die Wechsel stehen unter Mitarbeiter → Lohnänderungen).
 * --bestand: EINMAL beim Start: vorhandene IBANs als vertraut aufnehmen (nur Anstellungen ohne Beobachtung).
 *            Ein zweiter Lauf braucht --force (sonst würden neue Mitarbeiter ohne Frist vertraut).
 */
class IbanWacheLauf extends Command
{
    public const SETTING_BESTAND_AM = 'vorschuss_iban_bestand_am';

    protected $signature = 'recruiting:iban-wache {--bestand : vorhandene IBANs einmalig als vertraut aufnehmen} {--force : --bestand trotz früherem Lauf} {--buero : Wechsel ans Büro melden}';

    protected $description = 'IBANs der aktiven Anstellungen abgleichen (Schutz vor unbemerkt geänderten Bankverbindungen)';

    public function handle(VorschussEinstellungen $einst, IbanWache $wache): int
    {
        $team = $einst->teamId();
        if ($team === 0) {
            $this->warn('Kein Team-Anker (recruiting.zas.inbound_team_id) – nichts zu tun.');

            return self::SUCCESS;
        }
        $settings = RecApplicantSettings::getOrCreateForTeam($team);
        $bestand = (bool) $this->option('bestand');
        if ($bestand && $settings->getSetting(self::SETTING_BESTAND_AM) !== null && !$this->option('force')) {
            $this->error('Der Bestand wurde schon am ' . $settings->getSetting(self::SETTING_BESTAND_AM) . ' aufgenommen. Nochmal nur mit --force.');

            return self::FAILURE;
        }

        $n = 0;
        $fehler = 0;
        RecEmployee::query()
            // Auch inaktive: sonst bekämen Saisonkräfte keine Grundlage, und eine während der Pause eingetragene
            // fremde IBAN wäre bei der Rückkehr „die erste“ (Review 30.11.).
            ->where('team_id', $team)
            ->whereNotNull('iban')->where('iban', '!=', '')
            ->select(['id', 'iban'])
            ->chunkById(200, function ($gruppe) use ($wache, $bestand, &$n, &$fehler) {
                foreach ($gruppe as $e) {
                    // Je Akte fangen (Review 08.12.2026): ein Datenbankfehler an EINER Akte darf nicht alle
                    // späteren unbeobachtet lassen und Nachrichten wie Büro-Meldung ausfallen lassen.
                    try {
                        if ($wache->beobachte($e, now(), $bestand, false) !== null) {
                            $n++;
                        }
                    } catch (\Throwable $ex) {
                        $fehler++;
                        \Illuminate\Support\Facades\Log::error('recruiting.iban.wache_fehler', ['employee_id' => $e->id, 'fehler' => $ex::class]);
                    }
                }
            });
        if ($fehler > 0) {
            $this->error("{$fehler} Anstellungen konnten nicht abgeglichen werden (siehe Log recruiting.iban.wache_fehler) – läuft ein migrate noch aus?");
        }
        $gesendet = $wache->offeneSenden();
        if ($bestand) {
            $settings = $settings->fresh() ?? $settings; // während des Laufs gespeicherte Änderungen nicht überschreiben
            $settings->setSetting(self::SETTING_BESTAND_AM, now()->setTimezone('Europe/Berlin')->format('d.m.Y H:i'));
            $settings->save();
        }
        $this->info("{$n} Anstellungen mit gültiger IBAN abgeglichen, {$gesendet} Nachrichten versucht" . ($bestand ? ' (Bestand aufgenommen).' : '.'));

        if ($this->option('buero')) {
            $status = $this->bueroMelden($einst, $settings, $team);

            return $fehler > 0 ? self::FAILURE : $status;
        }

        return $fehler > 0 ? self::FAILURE : self::SUCCESS;
    }

    private function bueroMelden(VorschussEinstellungen $einst, RecApplicantSettings $settings, int $team): int
    {
        // Nur Wechsel (die erste IBAN eines neuen Mitarbeiters hat keine Benachrichtigung und ist kein Wechsel).
        $wechsel = RecIbanBeobachtung::query()->whereNull('buero_gemeldet_at')->whereNotNull('benachrichtigung')
            ->whereIn('rec_employee_id', RecEmployee::query()->where('team_id', $team)->select('id'))
            // Vor der Bestandsaufnahme wäre jede IBAN eine „erste“ — dann nur echte Wechsel melden.
            ->when($settings->getSetting(self::SETTING_BESTAND_AM) === null, fn ($q) => $q->where('benachrichtigung', '!=', IbanWache::ERSTE))
            ->orderBy('aktuell_seit')->limit(500)->get();
        if ($wechsel->isEmpty()) {
            $this->line('Keine neuen Bankverbindungen.');

            return self::SUCCESS;
        }
        $pnr = RecEmployee::query()->whereIn('id', $wechsel->pluck('rec_employee_id')->unique()->all())->pluck('personnel_number', 'id');
        $status = ['erste' => 'vorher keine gültige IBAN', 'failed' => 'Nachricht an den Mitarbeiter gescheitert', 'sent' => 'Mitarbeiter benachrichtigt', 'offen' => 'Nachricht steht aus', 'nicht_konfiguriert' => 'keine Vorlage gewählt – Mitarbeiter NICHT benachrichtigt', 'ueberholt' => 'inzwischen erneut geändert', 'altes_portal' => 'noch im alten Portal – Mitarbeiter NICHT benachrichtigt'];
        $zeilen = $wechsel->map(fn (RecIbanBeobachtung $b) => sprintf('%s: %s %s seit %s (%s)%s',
            trim((string) ($pnr[$b->rec_employee_id] ?? ('Anstellung ' . $b->rec_employee_id))),
            $b->benachrichtigung === IbanWache::ERSTE ? 'erste IBAN' : 'neue IBAN', $b->iban_maske,
            $b->aktuell_seit->copy()->setTimezone('Europe/Berlin')->format('d.m. H:i'),
            $status[$b->benachrichtigung] ?? ('Nachricht: ' . $b->benachrichtigung),
            $b->selbst_bestaetigt_at !== null ? ' – vom Mitarbeiter im Portal mit Passwort bestätigt: Vorschüsse gehen OHNE Frist raus' : ''))->all();

        $this->line(implode("\n", $zeilen));
        $text = "Hallo,\n\nseit der letzten Meldung wurden diese Bankverbindungen geändert:\n" . implode("\n", array_map(fn ($z) => '- ' . $z, $zeilen))
            . "\n\nVorschüsse auf eine neue IBAN gehen erst nach der Frist automatisch raus – außer der Mitarbeiter hat sie im Portal mit seinem Passwort bestätigt (steht dann in der Zeile). War eine Änderung nicht abgesprochen, bitte sofort beim Mitarbeiter nachfragen – die IBAN geht auch an ZAS und damit in den Lohn.\n";
        $ok = app(SicherheitsMail::class)->senden($team, [...$einst->mailEmpfaenger(), ...DispoJobVersandweg::freigeberListe(DispoJobVersandweg::freigeberEmail($settings))], 'Geänderte Bankverbindungen', $text, 'iban-wechsel');
        if ($ok === 0) {
            $this->warn('Nicht gemeldet (keine Empfänger, kein E-Mail-Kanal oder Versandfehler) – beim nächsten Lauf erneut.');

            return self::FAILURE;
        }
        RecIbanBeobachtung::query()->whereIn('id', $wechsel->pluck('id')->all())->update(['buero_gemeldet_at' => now()]);
        $this->info(count($zeilen) . ' Wechsel ans Büro gemeldet.');

        return self::SUCCESS;
    }
}
