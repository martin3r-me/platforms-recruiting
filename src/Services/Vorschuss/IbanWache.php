<?php

namespace Platform\Recruiting\Services\Vorschuss;

use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Log;
use Platform\Recruiting\Models\RecEmployee;
use Platform\Recruiting\Models\RecIbanBeobachtung;

/**
 * IBAN-Schutz (Sebastian 30.11.2026). Hört bewusst NICHT auf Änderungs-Ereignisse — die ließen sich umgehen
 * (Import, Datenbank, künftige Code-Wege). Stattdessen wird die IBAN beobachtet, die gerade wirklich in der Akte
 * steht: beim täglichen Lauf, bei jeder Anforderung, Freigabe und beim Erzeugen der SEPA-Datei.
 *
 *  - Je Anstellung ist immer genau EINE IBAN die aktuelle (höchstes `aktuell_seit`). Steht eine andere in der
 *    Akte, wird sie zur aktuellen und ihre Uhr startet neu — auch wenn sie früher schon einmal da war
 *    (Review 30.11.: sonst ließe sich eine Angreifer-IBAN kurz eintragen und nach der Frist „vorgealtert“
 *    zurückholen). Jeder Wechsel bekommt eine Nachricht an den Mitarbeiter und steht in der Büro-Meldung.
 *  - Vertraut ist die aktuelle IBAN, wenn sie seit der Frist (Standard 7 Tage) ununterbrochen die aktuelle ist,
 *    wenn sie beim Start als Bestand aufgenommen wurde und seitdem nie gewechselt hat, oder wenn der
 *    Mitarbeiter sie selbst im Portal eingetragen und mit seinem Passwort bestätigt hat (08.12.2026).
 *  - Nachrichten werden nur verschickt, wo `$senden` gesetzt ist (Läufe und Aktionen außerhalb von
 *    Datenbank-Sperren); sonst bleibt sie „offen“ und geht beim nächsten Versand-Lauf raus.
 *
 * Gespeichert wird nur ein Fingerabdruck (HMAC mit dem App-Schlüssel) und eine Maske, nie die IBAN selbst.
 */
class IbanWache
{
    public const SETTING_FRIST_TAGE = 'vorschuss_iban_frist_tage';
    public const STANDARD_FRIST_TAGE = 7;
    public const OFFEN = 'offen';
    /** Erste IBAN einer Anstellung, die NACH der Bestandsaufnahme auftaucht: keine Nachricht, aber Büro-Meldung. */
    public const ERSTE = 'erste';
    /** Nach so vielen Fehlversuchen keine Wiederholung mehr (Review 30.11.: sonst stündlich neue Nachrichten). */
    public const MAX_VERSUCHE = 3;

    public function __construct(
        private readonly VorschussEinstellungen $einstellungen,
        private readonly ?IbanHinweisSender $sender = null,
    ) {}

    /**
     * Achtung Betrieb: hängt am APP_KEY. Wird der getauscht, sieht jede IBAN „neu“ aus (Nachricht an alle, Uhr
     * startet neu, freigegebene Vorschüsse gehen zurück zur Prüfung). Nach einem Schlüsseltausch deshalb
     * rec_iban_beobachtungen leeren und `recruiting:iban-wache --bestand --force` laufen lassen.
     */
    public static function hash(string $iban): string
    {
        $schluessel = '';
        try {
            $schluessel = (string) config('app.key', '');
        } catch (\Throwable) {
        }

        return hash_hmac('sha256', 'rec-iban|' . Iban::normal($iban), 'rec-iban-schutz|' . $schluessel);
    }

    /** „DE89 •••• •••• 3000“ — reicht zum Wiedererkennen, verrät die Nummer nicht. */
    public static function maske(string $iban): string
    {
        $n = Iban::normal($iban);

        return strlen($n) < 8 ? '••••' : substr($n, 0, 4) . ' •••• •••• ' . substr($n, -4);
    }

    /** Die gerade aktuelle Beobachtung der Anstellung (ohne etwas zu schreiben). */
    public static function aktuelle(int $employeeId): ?RecIbanBeobachtung
    {
        return RecIbanBeobachtung::query()->where('rec_employee_id', $employeeId)
            ->orderByDesc('aktuell_seit')->orderByDesc('id')->first();
    }

    /**
     * Die IBAN in der Akte festhalten und zur aktuellen machen. null ohne gültige IBAN.
     *
     * @param bool $bestand beim ersten Start: Anstellungen OHNE jede Beobachtung bekommen ihre IBAN als vertraut
     * @param bool $senden  Nachricht an den Mitarbeiter jetzt schicken (sonst bleibt sie offen)
     */
    public function beobachte(RecEmployee $e, \DateTimeInterface $jetzt, bool $bestand = false, bool $senden = false): ?RecIbanBeobachtung
    {
        $iban = Iban::normal((string) ($e->iban ?? ''));
        if (!Iban::gueltig($iban)) {
            return null;
        }
        $hash = self::hash($iban);
        $aktuell = self::aktuelle((int) $e->id);

        if ($aktuell !== null && hash_equals((string) $aktuell->iban_hash, $hash)) {
            // Bestandsaufnahme nach einer ersten Beobachtung (Lauf, Liste, Akte waren schneller als --bestand):
            // nur wenn diese IBAN die einzige je gesehene ist — ein Wechsel wird nie nachträglich Bestand.
            if ($bestand && !$aktuell->bestand && in_array($aktuell->benachrichtigung, [null, self::ERSTE], true)
                && RecIbanBeobachtung::query()->where('rec_employee_id', $e->id)->count() === 1) {
                $aktuell->update(['bestand' => true, 'buero_gemeldet_at' => $jetzt]);
            }
            if ($senden && $aktuell->benachrichtigung === self::OFFEN) {
                $this->benachrichtige((int) $e->id, $aktuell);
            }

            return $aktuell;
        }

        // Neue IBAN oder Wechsel zurück zu einer früheren: sie wird die aktuelle, die Uhr startet neu.
        $erste = $aktuell === null;
        $zeile = RecIbanBeobachtung::query()->where('rec_employee_id', $e->id)->where('iban_hash', $hash)->first();
        try {
            if ($zeile === null) {
                $zeile = RecIbanBeobachtung::create([
                    'rec_employee_id'   => (int) $e->id,
                    'iban_hash'         => $hash,
                    'iban_maske'        => self::maske($iban),
                    'zuerst_gesehen_at' => $jetzt,
                    'aktuell_seit'      => $jetzt,
                    'bestand'           => $bestand && $erste,
                    // Erste IBAN: keine Nachricht an den Mitarbeiter (er hat nichts geändert), aber ins Büro —
                    // außer bei der Bestandsaufnahme. So fällt auch eine IBAN auf, die bei einer zum Start
                    // inaktiven Anstellung oder nach einer ungültigen eingetragen wurde.
                    'benachrichtigung'  => $erste ? ($bestand ? null : self::ERSTE) : self::OFFEN,
                    'buero_gemeldet_at' => ($bestand && $erste) ? $jetzt : null,
                ]);
            } else {
                $zeile->update([
                    'aktuell_seit'      => $jetzt,
                    'bestand'           => false,
                    // Eine frühere Bestätigung gilt nicht für die Rückkehr: wer sie zurückholt, bestätigt neu.
                    'selbst_bestaetigt_at' => null,
                    'benachrichtigung'  => self::OFFEN,
                    'benachrichtigt_at' => null,
                    'buero_gemeldet_at' => null,
                    'versuche'          => 0,
                ]);
            }
        } catch (QueryException $ex) {
            // Nur die Eindeutigkeits-Verletzung heißt „ein paralleler Lauf war schneller“. Alles andere (z. B. eine
            // fehlende Spalte vor dem migrate) muss laut scheitern: still geschluckt bliebe sonst die ALTE Zeile die
            // aktuelle, und eine kurz eingetragene IBAN käme „vorgealtert“ zurück (Review 08.12.2026).
            if (!self::istEindeutigkeitsFehler($ex)) {
                throw $ex;
            }

            return self::aktuelle((int) $e->id);
        }

        if (!$erste) {
            Log::notice('recruiting.iban.wechsel', ['employee_id' => $e->id, 'maske' => $zeile->iban_maske]);
            if ($senden) {
                $this->benachrichtige((int) $e->id, $zeile);
            }
        }

        return $zeile->fresh();
    }

    /**
     * Der Mitarbeiter hat die IBAN, die jetzt in der Akte steht, selbst im Portal eingetragen und mit seinem
     * Portal-Passwort bestätigt (Sebastian 08.12.2026): sie gilt ab sofort als vertraut. Wer hier aufruft, hat
     * das Passwort VORHER geprüft (IbanSelbstBestaetigung) — diese Methode prüft nichts außer der IBAN selbst.
     * Ein späterer Wechsel hebt die Bestätigung wieder auf (beobachte).
     */
    public function bestaetigeSelbst(RecEmployee $e, \DateTimeInterface $jetzt): bool
    {
        // Mit Nachricht: die „Bankverbindung geändert“-Meldung an den Mitarbeiter geht SOFORT raus, nicht erst mit
        // dem nächsten Stundenlauf — die Frist als Vorwarnzeit entfällt hier ja (Aufruf liegt außerhalb von Sperren).
        $b = $this->beobachte($e, $jetzt, false, true);
        // Nur die Zeile der IBAN, die wirklich in der Akte steht (beobachte kann nach einem parallelen Lauf
        // die Zeile einer anderen IBAN zurückgeben).
        if ($b === null || !hash_equals((string) $b->iban_hash, self::hash((string) ($e->iban ?? '')))) {
            return false;
        }
        $b->update(['selbst_bestaetigt_at' => $jetzt]);
        Log::notice('recruiting.iban.selbst_bestaetigt', ['employee_id' => $e->id, 'maske' => $b->iban_maske]);

        return true;
    }

    /** Nur die Eindeutigkeit (rec_iban_beob_ma_hash_uq) — SQLSTATE 23000 allein wäre jede Integritätsverletzung. */
    private static function istEindeutigkeitsFehler(QueryException $ex): bool
    {
        return $ex instanceof \Illuminate\Database\UniqueConstraintViolationException;
    }

    /**
     * Gilt die aktuelle IBAN NUR deshalb als vertraut, weil der Mitarbeiter sie mit seinem Passwort bestätigt
     * hat — die Frist ist noch nicht um, Bestand ist sie nicht? Dann zahlt ein Vorschuss ohne Frist und ohne
     * Freigeber; Liste, Büro-Meldung und SEPA-Hinweis sagen das dazu (Review 08.12.2026, zweite Runde).
     */
    public function nurSelbstBestaetigt(RecIbanBeobachtung $b, \DateTimeInterface $jetzt): bool
    {
        if ($b->selbst_bestaetigt_at === null || $b->bestand || !$this->vertraut($b, $jetzt)) {
            return false;
        }

        return $b->aktuell_seit === null
            || $b->aktuell_seit->copy()->addDays($this->fristTage())->greaterThan($jetzt);
    }

    public function fristTage(): int
    {
        return $this->einstellungen->ganzzahl(self::SETTING_FRIST_TAGE, self::STANDARD_FRIST_TAGE, 1, 60);
    }

    /** Darf auf diese IBAN ohne Freigeber gezahlt werden? Nur die aktuelle, und nur nach der Frist (oder Bestand). */
    public function vertraut(RecIbanBeobachtung $b, \DateTimeInterface $jetzt): bool
    {
        $aktuell = self::aktuelle((int) $b->rec_employee_id);
        if ($aktuell === null || (int) $aktuell->id !== (int) $b->id) {
            return false;
        }
        if ($b->bestand) {
            return true;
        }
        // Vom Mitarbeiter selbst im Portal eingetragen und mit seinem Passwort bestätigt (08.12.2026).
        if ($b->selbst_bestaetigt_at !== null) {
            return true;
        }

        return $b->aktuell_seit !== null
            && $b->aktuell_seit->copy()->addDays($this->fristTage())->lessThanOrEqualTo($jetzt);
    }

    /**
     * Hinweis für Liste und Akte: null wenn vertraut, sonst „IBAN neu seit 28.11.“. Eine vom Mitarbeiter bestätigte
     * IBAN bleibt bis zum Ablauf der Frist sichtbar (mit Zusatz) — sie ist vertraut, aber eben neu.
     */
    public function hinweis(?RecIbanBeobachtung $b, \DateTimeInterface $jetzt): ?string
    {
        if ($b === null) {
            return 'keine gültige IBAN';
        }

        $seit = 'IBAN neu seit ' . $b->aktuell_seit->copy()->setTimezone('Europe/Berlin')->format('d.m.');
        if ($this->nurSelbstBestaetigt($b, $jetzt)) {
            return $seit . ' – vom Mitarbeiter mit Passwort bestätigt';
        }

        return $this->vertraut($b, $jetzt) ? null : $seit;
    }

    /** Offene Nachrichten schicken (Läufe). @return int verschickt oder versucht */
    public function offeneSenden(): int
    {
        $n = 0;
        foreach (RecIbanBeobachtung::query()->where('benachrichtigung', self::OFFEN)->orderBy('id')->limit(500)->get() as $b) {
            $aktuell = self::aktuelle((int) $b->rec_employee_id);
            if ($aktuell === null || (int) $aktuell->id !== (int) $b->id) {
                $b->update(['benachrichtigung' => 'ueberholt']);
                continue;
            }
            $this->benachrichtige((int) $b->rec_employee_id, $b);
            $n++;
        }

        return $n;
    }

    /** Volles Modell frisch laden: Teil-Modelle (Liste, Lauf) hätten kein Telefon/Portal und meldeten „inaktiv“. */
    private function benachrichtige(int $employeeId, RecIbanBeobachtung $b): void
    {
        $e = RecEmployee::query()->find($employeeId);
        if ($e === null) {
            $b->update(['benachrichtigung' => 'ohne_akte']);

            return;
        }
        try {
            $status = ($this->sender ?? app(IbanHinweisSender::class))->sende($e);
        } catch (\Throwable $ex) {
            Log::warning('recruiting.iban.hinweis_fehler', ['employee_id' => $employeeId, 'fehler' => $ex::class]);
            $status = 'failed';
        }
        $versuche = (int) $b->versuche + 1;
        $nochmal = $status === IbanHinweisSender::STATUS_FAILED && $versuche < self::MAX_VERSUCHE;
        $b->update([
            'benachrichtigt_at' => IbanHinweisSender::istErfolg($status) ? now() : null,
            'versuche'          => min(255, $versuche),
            // Ein Fehler wird beim nächsten Lauf wiederholt, höchstens MAX_VERSUCHE-mal; dann steht „failed“ in der Büro-Meldung.
            'benachrichtigung'  => $nochmal ? self::OFFEN : mb_substr($status, 0, 30),
        ]);
    }
}
