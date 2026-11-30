<?php

namespace Platform\Recruiting\Services\Vorschuss;

use Illuminate\Support\Facades\Log;
use Platform\Crm\Models\CommsChannel;
use Platform\Crm\Services\Comms\PostmarkEmailService;

/**
 * Kurze Sicherheits-Hinweise per Mail (IBAN-Schutz 30.11.2026): Firmenkonto geändert, Freigeber geändert,
 * Bankverbindungen gewechselt. Ein Fehler hält die auslösende Aktion nie auf, landet aber im Log.
 * Nicht final: Tests ersetzen ihn durch eine Unterklasse, die nur mitschreibt.
 */
class SicherheitsMail
{
    /**
     * @param list<string|null> $an
     * @return int an wie viele Adressen erfolgreich übergeben
     */
    public function senden(int $teamId, array $an, string $betreff, string $text, string $tag): int
    {
        $an = array_values(array_unique(array_filter(array_map(fn ($m) => mb_strtolower(trim((string) $m)), $an), fn ($m) => str_contains($m, '@'))));
        if ($an === []) {
            Log::warning('recruiting.sicherheitsmail.ohne_empfaenger', ['tag' => $tag]);

            return 0;
        }
        try {
            $kanal = CommsChannel::query()->where('team_id', $teamId)->where('type', 'email')->where('is_active', true)->first();
        } catch (\Throwable $e) {
            $kanal = null;
        }
        if ($kanal === null) {
            Log::warning('recruiting.sicherheitsmail.ohne_kanal', ['tag' => $tag]);

            return 0;
        }
        $html = nl2br(htmlspecialchars($text, ENT_QUOTES, 'UTF-8'));
        $ok = 0;
        foreach ($an as $mail) {
            try {
                app(PostmarkEmailService::class)->send(channel: $kanal, to: $mail, subject: $betreff, htmlBody: $html, textBody: $text, opt: ['tag' => $tag]);
                $ok++;
            } catch (\Throwable $e) {
                Log::warning('recruiting.sicherheitsmail.fehler', ['tag' => $tag, 'fehler' => $e::class]);
            }
        }

        return $ok;
    }
}
