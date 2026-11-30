<?php

namespace Platform\Recruiting\Livewire\Vorschuss;

use Livewire\Component;
use Platform\Recruiting\Models\RecApplicantSettings;
use Platform\Recruiting\Services\Zas\Dispo\DispoAccess;
use Platform\Recruiting\Services\Zas\Dispo\Jobs\DispoJobVersandweg;

/**
 * Einstellungen für Vorschuss und Wäsche-Preise (Sebastian 30.11.2026: gehören nicht in die
 * Dispo-Einstellungen, das sind Lohnthemen). Reiter „Einstellungen“ auf der Seite „Vorschüsse“.
 *
 * Gleiche Sperre wie Versandweg und Zeiterfassung: Ist ein Freigeber hinterlegt, darf nur er ändern
 * (geprüft gegen den GESPEICHERTEN Freigeber, nie gegen ein Eingabefeld). Eventzugang und
 * Schulungskonten kommen gar nicht hinein.
 */
class Einstellungen extends Component
{
    /** Wäsche-Preise (Euro mit Komma) je fester Artikel: [key => ['preis' => '25,00', 'reinigung' => '4,00']]. */
    public array $waeschePreise = [];

    public string $vorschussAktiv = '';
    public string $vorschussOhneFreigabe = '';
    public string $vorschussProzent = '80';
    public string $vorschussProzentStkl6 = '70';
    public string $vorschussMail = '';
    /** [RG|MA => ['inhaber' => '', 'iban' => '', 'bic' => '']] */
    public array $vorschussKonten = [];

    /** IBAN-Schutz (30.11.2026): Frist in Tagen und Vorlage „Bankverbindung geändert“. */
    public string $ibanFristTage = '7';
    public string $ibanHinweisVorlage = '';

    public bool $saved = false;

    /** Freigegebene WhatsApp-Vorlagen für die Auswahl (wie in den Dispo-Einstellungen). @return list<array{id:int,name:string}> */
    public function vorlagen(): array
    {
        if (!class_exists(\Platform\Integrations\Models\IntegrationsWhatsAppTemplate::class)) {
            return [];
        }
        try {
            return \Platform\Integrations\Models\IntegrationsWhatsAppTemplate::query()->where('status', 'APPROVED')->orderBy('name')
                ->get(['id', 'name'])->map(fn ($t) => ['id' => (int) $t->id, 'name' => (string) $t->name])->all();
        } catch (\Throwable) {
            return [];
        }
    }

    public function mount(): void
    {
        $this->pruefeZugang();
        $this->vorschussUndWaescheLaden(RecApplicantSettings::getOrCreateForTeam($this->teamId()));
    }

    protected function pruefeZugang(): void
    {
        $nutzer = $this->nutzer();
        if ($nutzer === null || DispoAccess::eventOnly($nutzer) || DispoAccess::trainingLeader($nutzer)) {
            throw new \Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException();
        }
    }

    /** Der angemeldete Nutzer; eigene Methode, damit Tests ohne Auth-System einen Nutzer setzen können. */
    protected function nutzer(): mixed
    {
        return auth()->user();
    }

    private function teamId(): int
    {
        return (int) (config('recruiting.zas.inbound_team_id') ?: auth()->user()->currentTeam->id);
    }

    public function gesperrt(): bool
    {
        $settings = RecApplicantSettings::getOrCreateForTeam($this->teamId());

        return !DispoJobVersandweg::darfEinstellungenAendern(DispoJobVersandweg::freigeberEmail($settings), $this->nutzer());
    }

    public function save(): void
    {
        $this->pruefeZugang();
        $this->saved = false;
        $this->resetErrorBag();
        $settings = RecApplicantSettings::getOrCreateForTeam($this->teamId());
        if ($this->gesperrt()) {
            $this->vorschussUndWaescheLaden($settings);
            $this->addError('gesperrt', 'Nur der Freigeber kann das ändern.');

            return;
        }
        $meldung = $this->vorschussUndWaescheSpeichern($settings);
        if ($this->getErrorBag()->any()) {
            return; // nichts gespeichert, Eingaben bleiben zum Korrigieren stehen
        }
        $settings->save();
        // Erst NACH dem Speichern melden: sonst ginge eine Mail über eine Änderung raus, die nie gespeichert wurde.
        if ($meldung !== null) {
            $this->kontoAenderungMelden(...$meldung);
        }
        $this->vorschussUndWaescheLaden($settings);
        $this->saved = true;
        $this->dispatch('vorschuss-einstellungen-gespeichert');
    }

    private function vorschussUndWaescheLaden(RecApplicantSettings $settings): void
    {
        $preise = \Platform\Recruiting\Services\Zeit\Waesche\WaescheKatalog::mitPreisen((array) ($settings->getSetting(\Platform\Recruiting\Services\Zeit\Waesche\WaescheKatalog::SETTING) ?? []));
        $this->waeschePreise = [];
        foreach ($preise as $key => $a) {
            $this->waeschePreise[$key] = ['preis' => self::euro($a->preisCent), 'reinigung' => self::euro($a->reinigungLohnCent)];
        }
        $V = \Platform\Recruiting\Services\Vorschuss\VorschussEinstellungen::class;
        $this->vorschussAktiv = $settings->getSetting($V::SETTING_AKTIV) ? '1' : '';
        $this->vorschussOhneFreigabe = $settings->getSetting($V::SETTING_OHNE_FREIGABE) ? '1' : '';
        $p = $settings->getSetting($V::SETTING_PROZENT);
        $p6 = $settings->getSetting($V::SETTING_PROZENT_STKL6);
        $this->vorschussProzent = is_numeric($p) ? (string) (int) $p : (string) $V::STANDARD_PROZENT;
        $this->vorschussProzentStkl6 = is_numeric($p6) ? (string) (int) $p6 : (string) $V::STANDARD_PROZENT_STKL6;
        $this->vorschussMail = implode("\n", (array) ($settings->getSetting($V::SETTING_MAIL) ?? []));
        $konten = (array) ($settings->getSetting($V::SETTING_KONTEN) ?? []);
        $this->vorschussKonten = [];
        foreach (array_keys($V::FIRMEN) as $firma) {
            $k = is_array($konten[$firma] ?? null) ? $konten[$firma] : [];
            $this->vorschussKonten[$firma] = [
                'inhaber' => (string) ($k['inhaber'] ?? ''),
                'iban'    => (string) ($k['iban'] ?? ''),
                'bic'     => (string) ($k['bic'] ?? ''),
            ];
        }
        $frist = $settings->getSetting(\Platform\Recruiting\Services\Vorschuss\IbanWache::SETTING_FRIST_TAGE);
        $this->ibanFristTage = is_numeric($frist) ? (string) (int) $frist : (string) \Platform\Recruiting\Services\Vorschuss\IbanWache::STANDARD_FRIST_TAGE;
        $this->ibanHinweisVorlage = (string) ($settings->getSetting(\Platform\Recruiting\Services\Vorschuss\IbanHinweisSender::SETTINGS_KEY) ?? '');
    }

    /** @return array{0: array<string,mixed>, 1: array<string,mixed>, 2: list<string>}|null Stoff für die Konto-Meldung */
    private function vorschussUndWaescheSpeichern(RecApplicantSettings $settings): ?array
    {
        $V = \Platform\Recruiting\Services\Vorschuss\VorschussEinstellungen::class;
        $fehler = false;

        $preise = [];
        foreach (array_keys(\Platform\Recruiting\Services\Zeit\Waesche\WaescheArtikel::fest()) as $key) {
            $preis = self::cent((string) ($this->waeschePreise[$key]['preis'] ?? ''));
            $reinigung = self::cent((string) ($this->waeschePreise[$key]['reinigung'] ?? '0'));
            if ($preis === null || $reinigung === null) {
                $this->addError('waeschePreise', 'Bitte alle Wäsche-Preise als Euro-Betrag eingeben, z. B. 25,00.');
                $fehler = true;
                continue;
            }
            $preise[$key] = ['preis_cent' => $preis, 'reinigung_cent' => $reinigung];
        }

        $prozent = ctype_digit(trim($this->vorschussProzent)) ? (int) trim($this->vorschussProzent) : -1;
        $prozent6 = ctype_digit(trim($this->vorschussProzentStkl6)) ? (int) trim($this->vorschussProzentStkl6) : -1;
        if ($prozent < 0 || $prozent > 100 || $prozent6 < 0 || $prozent6 > 100) {
            $this->addError('vorschussProzent', 'Prozent bitte als ganze Zahl von 0 bis 100.');
            $fehler = true;
        }

        $konten = [];
        foreach (array_keys($V::FIRMEN) as $firma) {
            $k = (array) ($this->vorschussKonten[$firma] ?? []);
            $inhaber = trim((string) preg_replace('/\s+/u', ' ', (string) ($k['inhaber'] ?? '')));
            $iban = \Platform\Recruiting\Services\Vorschuss\Iban::normal((string) ($k['iban'] ?? ''));
            $bic = strtoupper((string) preg_replace('/\s+/', '', (string) ($k['bic'] ?? '')));
            if ($inhaber === '' && $iban === '' && $bic === '') {
                continue; // leer = kein Konto für diese Firma
            }
            if ($inhaber === '' || mb_strlen($inhaber) > 70) {
                $this->addError("vorschussKonten.{$firma}.inhaber", 'Bitte den Kontoinhaber angeben (höchstens 70 Zeichen).');
                $fehler = true;
            }
            if (!\Platform\Recruiting\Services\Vorschuss\Iban::gueltig($iban)) {
                $this->addError("vorschussKonten.{$firma}.iban", 'Die IBAN ist nicht gültig.');
                $fehler = true;
            }
            if ($bic !== '' && !preg_match('/^[A-Z]{6}[A-Z0-9]{2}([A-Z0-9]{3})?$/', $bic)) {
                $this->addError("vorschussKonten.{$firma}.bic", 'Die BIC ist nicht gültig (oder leer lassen).');
                $fehler = true;
            }
            $konten[$firma] = ['inhaber' => $inhaber, 'iban' => $iban, 'bic' => $bic];
        }
        $frist = ctype_digit(trim($this->ibanFristTage)) ? (int) trim($this->ibanFristTage) : -1;
        if ($frist < 1 || $frist > 60) {
            $this->addError('ibanFristTage', 'Frist bitte als ganze Zahl von 1 bis 60 Tagen.');
            $fehler = true;
        }
        $vorlage = trim($this->ibanHinweisVorlage);
        if ($vorlage !== '' && !ctype_digit($vorlage)) {
            $this->addError('ibanHinweisVorlage', 'Bitte eine Vorlage aus der Liste wählen.');
            $fehler = true;
        }
        if ($fehler) {
            return null; // nichts aus diesem Block speichern, Eingaben bleiben zum Korrigieren stehen
        }
        $kontenVorher = (array) ($settings->getSetting($V::SETTING_KONTEN) ?? []);
        $mailsVorher = array_values(array_filter(array_map('strval', (array) ($settings->getSetting($V::SETTING_MAIL) ?? []))));
        // Das zahlende Konto ist der wertvollste Hebel (IBAN-Schutz 30.11.2026): ändern nur, wenn ein Freigeber
        // eingetragen ist, und nur durch ihn — sonst könnte jeder Büro-Nutzer die Abbuchung umlenken.
        if (self::ibanListe($kontenVorher) !== self::ibanListe($konten)) {
            $freigeber = DispoJobVersandweg::freigeberEmail($settings);
            $nutzerMail = (string) ($this->nutzer()?->email ?? '');
            if ($freigeber === null || trim((string) $freigeber) === '' || mb_strtolower(trim((string) $freigeber)) !== mb_strtolower(trim($nutzerMail))) {
                $this->addError('vorschussKonten', 'Das zahlende Konto kann nur der Freigeber ändern. Bitte zuerst unter Einstellungen → Zugriffe einen Freigeber eintragen.');

                return null;
            }
        }

        $mails = array_values(array_unique(array_filter(
            array_map(fn ($e) => mb_strtolower(trim($e)), preg_split('/[\r\n,;\s]+/', $this->vorschussMail) ?: []),
            fn ($e) => $e !== '' && str_contains($e, '@')
        )));
        $settings->setSetting(\Platform\Recruiting\Services\Zeit\Waesche\WaescheKatalog::SETTING, $preise);
        $settings->setSetting($V::SETTING_AKTIV, $this->vorschussAktiv !== '');
        $settings->setSetting($V::SETTING_OHNE_FREIGABE, $this->vorschussOhneFreigabe !== '');
        $settings->setSetting($V::SETTING_PROZENT, $prozent);
        $settings->setSetting($V::SETTING_PROZENT_STKL6, $prozent6);
        $settings->setSetting($V::SETTING_MAIL, $mails);
        $settings->setSetting($V::SETTING_KONTEN, $konten);
        $settings->setSetting(\Platform\Recruiting\Services\Vorschuss\IbanWache::SETTING_FRIST_TAGE, $frist);
        $settings->setSetting(\Platform\Recruiting\Services\Vorschuss\IbanHinweisSender::SETTINGS_KEY, $vorlage === '' ? null : (int) $vorlage);

        // Alte UND neue Empfänger: wer die Liste leert oder austauscht, soll die Meldung nicht selbst abfangen können.
        return [$kontenVorher, $konten, array_values(array_unique([...$mailsVorher, ...$mails])), $mailsVorher, $mails];
    }

    /** @return array<string,string> Firma => normalisierte IBAN (nur was zählt) */
    private static function ibanListe(array $konten): array
    {
        $out = [];
        foreach (array_keys(\Platform\Recruiting\Services\Vorschuss\VorschussEinstellungen::FIRMEN) as $firma) {
            $out[$firma] = \Platform\Recruiting\Services\Vorschuss\Iban::normal((string) (is_array($konten[$firma] ?? null) ? ($konten[$firma]['iban'] ?? '') : ''));
        }

        return $out;
    }

    /**
     * Firmenkonto geändert (IBAN-Schutz 30.11.2026): Mail an die Hinweis-Empfänger und an den Freigeber, mit maskierter
     * alter und neuer IBAN und wer es war. Ein Fehler beim Versand hält das Speichern nicht auf, landet aber im Log.
     *
     * @param array<string, mixed> $vorher
     * @param array<string, array{inhaber:string, iban:string, bic:string}> $nachher
     * @param list<string> $empfaenger
     */
    private function kontoAenderungMelden(array $vorher, array $nachher, array $empfaenger, array $mailsVorher = [], array $mailsNachher = []): void
    {
        $W = \Platform\Recruiting\Services\Vorschuss\IbanWache::class;
        $zeilen = [];
        foreach (\Platform\Recruiting\Services\Vorschuss\VorschussEinstellungen::FIRMEN as $firma => $name) {
            $alt = self::ibanListe($vorher)[$firma];
            $neu = self::ibanListe($nachher)[$firma];
            if ($alt === $neu) {
                continue;
            }
            $zeilen[] = $name . ': ' . ($alt === '' ? '(leer)' : $W::maske($alt)) . ' → ' . ($neu === '' ? '(leer)' : $W::maske($neu));
        }
        // Auch die Empfängerliste selbst (Review 30.11.: wer sie erst leert, könnte danach unbemerkt Konto und Freigeber
        // tauschen). Die alten Empfänger erfahren es.
        $a = $mailsVorher; $n = $mailsNachher; sort($a); sort($n);
        if ($a !== $n) {
            $zeilen[] = 'Hinweis-Empfänger: ' . ($a === [] ? '(keine)' : implode(', ', $a)) . ' → ' . ($n === [] ? '(keine)' : implode(', ', $n));
        }
        if ($zeilen === []) {
            return;
        }
        $wer = (string) ($this->nutzer()?->email ?? 'unbekannt');
        \Illuminate\Support\Facades\Log::notice('recruiting.vorschuss.firmenkonto_geaendert', ['von' => $wer, 'aenderungen' => $zeilen]);
        $freigeber = DispoJobVersandweg::freigeberEmail(RecApplicantSettings::getOrCreateForTeam($this->teamId()));
        $text = "Hallo,\n\nim HCM wurden Vorschuss-Einstellungen geändert:\n" . implode("\n", array_map(fn ($z) => '- ' . $z, $zeilen))
            . "\n\nGeändert von: {$wer}, " . now()->setTimezone('Europe/Berlin')->format('d.m.Y H:i') . " Uhr.\nWar das nicht abgesprochen, bitte sofort prüfen.\n";
        app(\Platform\Recruiting\Services\Vorschuss\SicherheitsMail::class)->senden($this->teamId(), [...$empfaenger, $freigeber], 'Vorschuss: Konto oder Empfänger geändert', $text, 'vorschuss-konto');
    }

    /** „25,00“ / „25“ / „25.5“ → Cent; null bei ungültig oder über 1.000 €. */
    private static function cent(string $euro): ?int
    {
        $euro = str_replace(',', '.', trim($euro));
        if (!preg_match('/^\d{1,4}(\.\d{1,2})?$/', $euro)) {
            return null;
        }
        $c = (int) round(((float) $euro) * 100);

        return $c > 100000 ? null : $c;
    }

    private static function euro(int $cent): string
    {
        return number_format($cent / 100, 2, ',', '');
    }

    public function render()
    {
        return view('recruiting::livewire.vorschuss.einstellungen');
    }
}
