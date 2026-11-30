<?php

namespace Platform\Recruiting\Services\Vorschuss;

use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Log;
use Platform\Recruiting\Models\RecEmployee;
use Platform\Recruiting\Models\RecIbanBeobachtung;

/**
 * IBAN-Schutz (Sebastian 30.11.2026). Hört bewusst NICHT auf Änderungs-Ereignisse — die ließen sich umgehen
 * (Import, Datenbank, künftige Code-Wege). Stattdessen wird die IBAN, die gerade wirklich in der Akte steht,
 * beobachtet: beim täglichen Lauf, bei jeder Anforderung und beim Erzeugen der SEPA-Datei.
 *
 *  - Neue IBAN einer Anstellung → Zeile mit „zuerst gesehen“; ersetzt sie eine frühere, bekommt der
 *    Mitarbeiter eine Nachricht (wenn eine Vorlage gewählt ist).
 *  - Vertraut ist eine IBAN, die seit der Frist (Standard 7 Tage) unverändert ist, oder die beim Start als
 *    Bestand aufgenommen wurde (Kommando mit --bestand).
 *
 * Gespeichert wird nur ein Hash und eine Maske, nie die IBAN selbst.
 */
class IbanWache
{
    public const SETTING_FRIST_TAGE = 'vorschuss_iban_frist_tage';
    public const STANDARD_FRIST_TAGE = 7;

    public function __construct(
        private readonly VorschussEinstellungen $einstellungen,
        private readonly ?IbanHinweisSender $sender = null,
    ) {}

    public static function hash(string $iban): string
    {
        return hash('sha256', 'rec-iban|' . Iban::normal($iban));
    }

    /** „DE89 •••• •••• 3000“ — reicht zum Wiedererkennen, verrät die Nummer nicht. */
    public static function maske(string $iban): string
    {
        $n = Iban::normal($iban);

        return strlen($n) < 8 ? '••••' : substr($n, 0, 4) . ' •••• •••• ' . substr($n, -4);
    }

    /**
     * Die aktuelle IBAN der Anstellung festhalten. null ohne gültige IBAN.
     * $bestand: beim ersten Start alle vorhandenen IBANs als vertraut aufnehmen (nur wenn die Anstellung noch
     * gar keine Beobachtung hat).
     */
    public function beobachte(RecEmployee $e, \DateTimeInterface $jetzt, bool $bestand = false): ?RecIbanBeobachtung
    {
        $iban = Iban::normal((string) ($e->iban ?? ''));
        if (!Iban::gueltig($iban)) {
            return null;
        }
        $hash = self::hash($iban);
        $vorhanden = RecIbanBeobachtung::query()->where('rec_employee_id', $e->id)->where('iban_hash', $hash)->first();
        if ($vorhanden !== null) {
            return $vorhanden;
        }
        $frueher = RecIbanBeobachtung::query()->where('rec_employee_id', $e->id)->exists();
        try {
            $neu = RecIbanBeobachtung::create([
                'rec_employee_id'   => (int) $e->id,
                'iban_hash'         => $hash,
                'iban_maske'        => self::maske($iban),
                'zuerst_gesehen_at' => $jetzt,
                'bestand'           => $bestand && !$frueher,
            ]);
        } catch (QueryException) {
            // Zwei Läufe gleichzeitig: der andere war schneller.
            return RecIbanBeobachtung::query()->where('rec_employee_id', $e->id)->where('iban_hash', $hash)->first();
        }
        if ($frueher) {
            Log::notice('recruiting.iban.neu', ['employee_id' => $e->id, 'maske' => $neu->iban_maske]);
            $this->benachrichtige($e, $neu);
        }

        return $neu;
    }

    public function fristTage(): int
    {
        return $this->einstellungen->ganzzahl(self::SETTING_FRIST_TAGE, self::STANDARD_FRIST_TAGE, 1, 60);
    }

    /** Darf auf diese IBAN ohne Freigabe gezahlt werden? */
    public function vertraut(RecIbanBeobachtung $b, \DateTimeInterface $jetzt): bool
    {
        if ($b->bestand) {
            return true;
        }

        return $b->zuerst_gesehen_at !== null
            && $b->zuerst_gesehen_at->copy()->addDays($this->fristTage())->lessThanOrEqualTo($jetzt);
    }

    /** Hinweis für Liste und Akte: null wenn vertraut, sonst „IBAN neu seit 28.11.“. */
    public function hinweis(?RecIbanBeobachtung $b, \DateTimeInterface $jetzt): ?string
    {
        if ($b === null) {
            return 'keine gültige IBAN';
        }

        return $this->vertraut($b, $jetzt) ? null : 'IBAN neu seit ' . $b->zuerst_gesehen_at->copy()->setTimezone('Europe/Berlin')->format('d.m.');
    }

    private function benachrichtige(RecEmployee $e, RecIbanBeobachtung $b): void
    {
        try {
            $status = ($this->sender ?? app(IbanHinweisSender::class))->sende($e);
        } catch (\Throwable $ex) {
            Log::warning('recruiting.iban.hinweis_fehler', ['employee_id' => $e->id, 'fehler' => $ex::class]);
            $status = 'failed';
        }
        $b->update([
            'benachrichtigt_at' => IbanHinweisSender::istErfolg($status) ? now() : null,
            'benachrichtigung'  => mb_substr($status, 0, 30),
        ]);
    }
}
