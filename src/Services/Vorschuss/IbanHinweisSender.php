<?php

namespace Platform\Recruiting\Services\Vorschuss;

use Platform\Recruiting\Services\Comms\DokumentHinweisSender;

/**
 * „Deine Bankverbindung wurde geändert“ (IBAN-Schutz, Sebastian 30.11.2026): derselbe Versandweg wie der
 * Dokument-Hinweis (Vorname + Knopf ins Portal, alle Abwehren), nur mit eigener Vorlage. Ohne gewählte
 * Vorlage geht nichts raus (Status nicht_konfiguriert) — der Fall steht dann auf der Seite „Vorschüsse“.
 */
class IbanHinweisSender extends DokumentHinweisSender
{
    public const SETTINGS_KEY = 'vorschuss_iban_hinweis_wa_template_id';

    protected function vorlagenSchluessel(int $teamId): string
    {
        return self::SETTINGS_KEY;
    }

    /** Sicherheitshinweis, kein Dokument: keine Portal-Benachrichtigung (der Dokument-Text waere falsch). */
    protected function pushArt(): ?string
    {
        return null;
    }
}
