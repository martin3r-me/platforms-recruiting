<?php

namespace Platform\Recruiting\Services\Vorschuss;

use Illuminate\Contracts\Cache\Repository as CacheRepository;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Platform\Recruiting\Models\RecEmployee;
use Platform\Recruiting\Services\KontoWriter;
use Platform\Recruiting\Services\PersonScopeResolver;

/**
 * Neue Bankverbindung im Portal mit dem Portal-Passwort bestätigen (Sebastian 08.12.2026).
 *
 * Der IBAN-Schutz (IbanWache) vertraut einer neuen IBAN erst nach der Frist oder wenn der Freigeber freigibt —
 * das trifft jeden neuen Mitarbeiter und jeden Kontowechsel. Entscheidend ist aber, WER die IBAN geändert hat:
 *
 *  - Der Mitarbeiter selbst, im neuen Portal, mit seinem Passwort bestätigt → sofort vertraut — sofern das
 *    Passwort selbst schon so alt ist wie die Frist (kannBestaetigen; ein frisch ausgestelltes zählt nicht).
 *  - Büro (Akte), Import, Datenbank, altes Portal, Portal ohne Konto oder mit frischem Passwort → wie bisher
 *    Frist bzw. Freigeber.
 *
 * Das Passwort ist ein zweiter Nachweis INNERHALB der Sitzung: ein HCM-Nutzer, der eine IBAN in die Akte
 * schreibt, kommt daran nicht vorbei; ein entsperrt liegengelassenes Handy nur, wenn der Browser das Passwort
 * nicht selbst einsetzt. Wer Nummer UND Passwort kennt, kann bestätigen — der Schaden ist auf den Vorschuss
 * (Anteil der erledigten Stunden) begrenzt, und die Bestätigung steht in Liste, Büro-Meldung und SEPA-Hinweis. Durchprobieren bremst ein Zähler
 * je Person (MAX_VERSUCHE in SPERR_MINUTEN).
 */
class IbanSelbstBestaetigung
{
    public const OK = 'ok';
    public const FEHLT = 'fehlt';
    public const FALSCH = 'falsch';
    public const GESPERRT = 'gesperrt';

    public const MAX_VERSUCHE = 5;
    public const SPERR_MINUTEN = 15;

    public function __construct(
        private readonly ?IbanWache $wache = null,
        private readonly ?CacheRepository $cache = null,
        private readonly ?PersonScopeResolver $scope = null,
    ) {}

    /** Die IBAN aus dem Formular, normalisiert; '' wenn das Formular keine (gültige Eingabe) trägt. */
    public static function ibanAus(array $formwerte): string
    {
        if (!array_key_exists('iban', $formwerte) || !is_string($formwerte['iban'])) {
            return '';
        }

        return Iban::normal($formwerte['iban']);
    }

    /** Schreibt dieses Speichern eine ANDERE IBAN in die Akte als die, die dort steht? Leeren zählt nicht. */
    public static function aendertIban(RecEmployee $e, array $formwerte): bool
    {
        $neu = self::ibanAus($formwerte);

        return $neu !== '' && !hash_equals(Iban::normal((string) ($e->iban ?? '')), $neu);
    }

    /**
     * Kann dieser Mensch eine neue IBAN mit seinem Passwort bestätigen? Nur mit Konto UND wenn das Passwort
     * mindestens so alt ist wie die Frist des IBAN-Schutzes (Review 08.12.2026): das Büro kann ein Konto
     * zurücksetzen und sich über den angezeigten Einladungslink selbst ein Passwort ausstellen — ein frisches
     * Passwort darf die Frist deshalb nicht abkürzen. Sonst gilt alles wie ohne Konto: speichern ja, vertraut
     * erst nach der Frist bzw. durch den Freigeber.
     */
    public function kannBestaetigen(RecEmployee $e, \DateTimeInterface $jetzt): bool
    {
        $seit = KontoWriter::passwortGiltSeit((int) ($e->rec_person_id ?? 0));
        if ($seit === null) {
            return false;
        }
        $tage = ($this->wache ?? app(IbanWache::class))->fristTage();

        return $seit->modify('+' . $tage . ' days') <= \DateTimeImmutable::createFromInterface($jetzt);
    }

    /**
     * Passwort prüfen. ok | fehlt | falsch | gesperrt.
     * Jeder Versuch mit Passwort zählt VOR dem Vergleich (parallele Anfragen können die Grenze so nicht
     * überspringen); nach MAX_VERSUCHE ist die Bestätigung für SPERR_MINUTEN zu — auch für das richtige
     * Passwort, sonst wäre die Sperre nur ein Hinweis. Ein Treffer setzt den Zähler zurück.
     */
    public function pruefe(RecEmployee $e, #[\SensitiveParameter] string $passwort): string
    {
        $personId = (int) ($e->rec_person_id ?? 0);
        $schluessel = 'rec_iban_bestaetigung_fehl:' . $personId;
        $speicher = $this->speicher();
        if ((int) $speicher->get($schluessel, 0) >= self::MAX_VERSUCHE) {
            return self::GESPERRT;
        }
        if ($passwort === '') {
            return self::FEHLT;
        }
        $speicher->add($schluessel, 0, now()->addMinutes(self::SPERR_MINUTEN));
        $versuche = (int) $speicher->increment($schluessel);
        if ($versuche <= 1) {
            // Lief der Schlüssel zwischen add und increment ab, legen manche Speicher ihn OHNE Ablauf neu an —
            // der Zähler darf aber nie für immer stehen bleiben.
            $speicher->put($schluessel, 1, now()->addMinutes(self::SPERR_MINUTEN));
            $versuche = 1;
        }
        if ($versuche > self::MAX_VERSUCHE) {
            return self::GESPERRT;
        }
        if (!KontoWriter::passwortStimmt($personId, $passwort)) {
            Log::notice('recruiting.iban.bestaetigung_falsch', ['employee_id' => $e->id, 'versuche' => $versuche]);

            return $versuche >= self::MAX_VERSUCHE ? self::GESPERRT : self::FALSCH;
        }
        $speicher->forget($schluessel);

        return self::OK;
    }

    /**
     * Nach dem Speichern: die bestätigte IBAN als vertraut vermerken — an dieser Anstellung und an den anderen
     * Anstellungen desselben Menschen, in denen jetzt GENAU diese IBAN steht (die Bankverbindung wird zwischen
     * RG- und MA-Akte gespiegelt). Eine Akte mit anderer IBAN bleibt unberührt.
     *
     * @return int Anzahl der Anstellungen, an denen die Bestätigung vermerkt wurde
     */
    public function vermerke(RecEmployee $e, string $bestaetigteIban, \DateTimeInterface $jetzt): int
    {
        $bestaetigt = Iban::normal($bestaetigteIban);
        if ($bestaetigt === '') {
            return 0;
        }
        $ids = [(int) $e->id];
        try {
            $ids = array_values(array_unique(array_merge($ids, array_map('intval', ($this->scope ?? new PersonScopeResolver())->forEmployee($e)['ids'] ?? []))));
        } catch (\Throwable $ex) {
            Log::warning('recruiting.iban.bestaetigung_scope', ['employee_id' => $e->id, 'fehler' => $ex::class]);
        }

        $wache = $this->wache ?? app(IbanWache::class);
        $n = 0;
        foreach (RecEmployee::query()->whereIn('id', $ids)->orderBy('id')->get() as $akte) {
            if (!hash_equals(Iban::normal((string) ($akte->iban ?? '')), $bestaetigt)) {
                continue;
            }
            if ($wache->bestaetigeSelbst($akte, $jetzt)) {
                $n++;
            }
        }

        return $n;
    }

    /** Meldung fürs Portal. */
    public static function fehlerText(string $status, bool $duzen): string
    {
        return match ($status) {
            self::FEHLT => $duzen
                ? 'Bitte bestätige die neue Bankverbindung mit deinem Portal-Passwort. Es wurde nichts gespeichert.'
                : 'Bitte bestätigen Sie die neue Bankverbindung mit Ihrem Portal-Passwort. Es wurde nichts gespeichert.',
            self::GESPERRT => $duzen
                ? 'Zu viele falsche Versuche. Bitte versuche es in ' . self::SPERR_MINUTEN . ' Minuten noch einmal. Es wurde nichts gespeichert.'
                : 'Zu viele falsche Versuche. Bitte versuchen Sie es in ' . self::SPERR_MINUTEN . ' Minuten noch einmal. Es wurde nichts gespeichert.',
            default => 'Das Passwort stimmt nicht. Es wurde nichts gespeichert.',
        };
    }

    private function speicher(): CacheRepository
    {
        if ($this->cache !== null) {
            return $this->cache;
        }
        // Im Betrieb der Cache-Manager (→ Standard-Speicher); gebunden sein kann aber auch direkt ein Speicher.
        $cache = Cache::getFacadeRoot();

        return $cache instanceof CacheRepository ? $cache : $cache->store();
    }
}
