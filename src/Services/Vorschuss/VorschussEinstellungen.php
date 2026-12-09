<?php

namespace Platform\Recruiting\Services\Vorschuss;

use Platform\Recruiting\Models\RecApplicantSettings;

/**
 * Einstellungen des Vorschusses (Markus 11./12.11., Clara 20.11.2026). Alles hängt am ZAS-Anker-Team
 * wie die Zeit-Einstellungen; jeder Lesefehler heißt „aus“. Nicht final: Tests binden eine Attrappe.
 *
 *  - vorschuss_aktiv: Schalter, Standard aus. Ohne ihn gibt es weder Knopf im Portal noch Liste/Mail.
 *  - vorschuss_ohne_freigabe: Anforderungen gehen ohne Claras Freigabe in die SEPA-Datei (später, wenn
 *    alle Prüfungen eingebaut sind). Standard aus = jede Anforderung braucht eine Freigabe.
 *  - vorschuss_prozent / vorschuss_prozent_stkl6: 80 / 70 (Clara: „Sicherheitshalber … bei SKL6 nur 70%“).
 *  - vorschuss_mail_emails: wer um 17 Uhr den Hinweis auf die SEPA-Datei bekommt.
 *  - vorschuss_konten: zahlendes Konto je Firma (RG / MA): inhaber, iban, bic.
 */
class VorschussEinstellungen
{
    public const SETTING_AKTIV = 'vorschuss_aktiv';
    public const SETTING_OHNE_FREIGABE = 'vorschuss_ohne_freigabe';
    public const SETTING_PROZENT = 'vorschuss_prozent';
    public const SETTING_PROZENT_STKL6 = 'vorschuss_prozent_stkl6';
    public const SETTING_MAIL = 'vorschuss_mail_emails';
    public const SETTING_KONTEN = 'vorschuss_konten';

    public const STANDARD_PROZENT = 80;
    public const STANDARD_PROZENT_STKL6 = 70;

    /** Firmenkennung = Präfix der Personalnummer (RG… / MA…). */
    public const FIRMEN = ['RG' => 'RheinGedeck GmbH', 'MA' => 'MA Dienstleistungen für die Gastronomie UG (haftungsbeschränkt)'];

    public function teamId(): int
    {
        try {
            return (int) (config('recruiting.zas.inbound_team_id') ?: (auth()->user()?->currentTeam?->id ?? 0));
        } catch (\Throwable) {
            return 0;
        }
    }

    public function aktiv(): bool
    {
        return (bool) $this->wert(self::SETTING_AKTIV);
    }

    public function ohneFreigabe(): bool
    {
        return (bool) $this->wert(self::SETTING_OHNE_FREIGABE);
    }

    public function prozent(bool $steuerklasse6): int
    {
        $w = $this->wert($steuerklasse6 ? self::SETTING_PROZENT_STKL6 : self::SETTING_PROZENT);
        $p = is_numeric($w) ? (int) $w : ($steuerklasse6 ? self::STANDARD_PROZENT_STKL6 : self::STANDARD_PROZENT);

        return max(0, min(100, $p));
    }

    /** @return list<string> */
    public function mailEmpfaenger(): array
    {
        return array_values(array_filter(array_map(fn ($e) => mb_strtolower(trim((string) $e)), (array) ($this->wert(self::SETTING_MAIL) ?? [])), fn ($e) => str_contains($e, '@')));
    }

    /** @return array{inhaber:string, iban:string, bic:string}|null null = kein vollständiges Konto */
    public function konto(string $firma): ?array
    {
        $k = ((array) ($this->wert(self::SETTING_KONTEN) ?? []))[$firma] ?? null;
        if (!is_array($k)) {
            return null;
        }
        $inhaber = trim((string) ($k['inhaber'] ?? ''));
        $iban = strtoupper(str_replace(' ', '', (string) ($k['iban'] ?? '')));
        $bic = strtoupper(str_replace(' ', '', (string) ($k['bic'] ?? '')));

        return ($inhaber === '' || !Iban::gueltig($iban)) ? null : ['inhaber' => $inhaber, 'iban' => $iban, 'bic' => $bic];
    }

    /**
     * Darf diese Person auf eine NEUE IBAN freigeben bzw. einen Büro-Vorschuss auf eine neue IBAN anlegen?
     * Nur der eingetragene Freigeber (Review 30.11.: sonst könnte ein HCM-Nutzer IBAN ändern und gleich selbst
     * auszahlen). Ohne Freigeber: niemand — dann wartet der Vorschuss das Ende der Frist ab.
     */
    public function istFreigeber(?string $email): bool
    {
        $V = \Platform\Recruiting\Services\Zas\Dispo\Jobs\DispoJobVersandweg::class;
        $email = mb_strtolower(trim((string) $email));

        // Mehrere Freigeber möglich (09.12.2026): jeder Eingetragene zählt.
        return $email !== '' && in_array($email, $V::freigeberListe($this->wert($V::SETTING_FREIGEBER)), true);
    }

    /** Ganzzahlige Einstellung mit Standard und Grenzen; Unsinn heißt Standard. */
    public function ganzzahl(string $key, int $standard, int $min, int $max): int
    {
        $w = $this->wert($key);
        if (!is_numeric($w)) {
            return $standard;
        }

        return max($min, min($max, (int) $w));
    }

    private function wert(string $key): mixed
    {
        try {
            $team = $this->teamId();

            return $team === 0 ? null : RecApplicantSettings::query()->where('team_id', $team)->first()?->getSetting($key);
        } catch (\Throwable) {
            return null;
        }
    }
}
