<?php

namespace Platform\Recruiting\Livewire\Vorschuss;

use Livewire\Attributes\Computed;
use Livewire\Component;
use Platform\Recruiting\Models\RecEmployee;
use Platform\Recruiting\Models\RecVorschuss;
use Platform\Recruiting\Models\RecVorschussLauf;
use Platform\Recruiting\Services\Vorschuss\SepaUeberweisung;
use Platform\Recruiting\Services\Vorschuss\VorschussDienst;
use Platform\Recruiting\Services\Vorschuss\VorschussEinstellungen;
use Platform\Recruiting\Services\Vorschuss\VorschussLaeufe;
use Platform\Recruiting\Services\Zas\Dispo\DispoAccess;
use Platform\Recruiting\Services\Zeit\ZeitAnzeige;

/**
 * Vorschüsse im HCM (Clara 20.11.2026): Anforderungen freigeben, kürzen oder ablehnen, selbst einen
 * Vorschuss anlegen, die gebündelten SEPA-Dateien herunterladen — damit gelten sie als bezahlt (Markus 01.12.2026).
 * Nur mit eigener Anmeldung — Eventzugang und Schulungskonten nie (Routen-Sperre + Prüfung hier).
 */
class Index extends Component
{
    #[\Livewire\Attributes\Url]
    public string $tab = 'offen';

    /** Gekürzter Betrag je Anforderung (Euro-Text). */
    public array $betrag = [];

    /** Notiz zur Ablehnung je Anforderung. */
    public array $notiz = [];

    public string $neuPnr = '';
    public string $neuEuro = '';
    public string $neuNotiz = '';

    public ?string $meldung = null;

    /**
     * Welche IBAN (Beobachtungs-ID) beim letzten Anzeigen je Vorschuss zu sehen war. Freigegeben wird nur,
     * wenn sie beim Klick noch dieselbe ist (Review 30.11.: kein Tausch zwischen Anzeigen und Klicken).
     */
    #[\Livewire\Attributes\Locked]
    public array $ibanGesehen = [];

    public const TABS = ['offen' => 'Offen', 'freigegeben' => 'Freigegeben', 'dateien' => 'SEPA-Dateien', 'verlauf' => 'Verlauf'];

    public function mount(): void
    {
        $this->pruefeZugang();
        if (!array_key_exists($this->tab, self::TABS)) {
            $this->tab = 'offen';
        }
    }

    private function pruefeZugang(): void
    {
        $nutzer = auth()->user();
        abort_if($nutzer === null || DispoAccess::eventOnly($nutzer) || DispoAccess::trainingLeader($nutzer), 403);
    }

    #[Computed]
    public function aktiv(): bool
    {
        return app(VorschussEinstellungen::class)->aktiv();
    }

    /** @return list<array<string, mixed>> */
    #[Computed]
    public function zeilen(): array
    {
        $status = match ($this->tab) {
            'offen' => [RecVorschuss::ANGEFORDERT],
            'freigegeben' => [RecVorschuss::FREIGEGEBEN],
            default => [RecVorschuss::ABGELEHNT, RecVorschuss::BEZAHLT],
        };
        $q = $this->imTeam(RecVorschuss::query())->with('employee:id,first_name,last_name,personnel_number,iban')->whereIn('status', $status);
        $wache = app(\Platform\Recruiting\Services\Vorschuss\IbanWache::class);
        if ($this->tab === 'freigegeben') {
            $q->whereNull('rec_vorschuss_lauf_id');
        }

        return $q->orderBy($this->tab === 'verlauf' ? 'updated_at' : 'id', $this->tab === 'verlauf' ? 'desc' : 'asc')
            ->limit(300)->get()
            ->map(fn (RecVorschuss $v) => [
                'id'      => (int) $v->id,
                'name'    => trim(($v->employee?->last_name ?? '') . ', ' . ($v->employee?->first_name ?? ''), ', '),
                'pnr'     => (string) ($v->employee?->personnel_number ?? ''),
                'monat'   => substr((string) $v->monat, 5, 2) . '/' . substr((string) $v->monat, 0, 4),
                'quelle'  => $v->quelle === RecVorschuss::QUELLE_BUERO ? 'Büro' : 'Portal',
                'wann'    => ZeitAnzeige::ortszeit($v->created_at)?->format('d.m. H:i') ?? '',
                'angefordert' => self::euro((int) $v->angefordert_cent),
                'betrag'  => $v->betrag_cent === null ? null : self::euro((int) $v->betrag_cent),
                'status'  => (string) $v->status,
                'notiz'   => (string) ($v->notiz ?? ''),
                'wer'     => (string) ($v->entschieden_von ?? ''),
                // IBAN-Schutz: neue oder fehlende IBAN sichtbar machen, bevor jemand freigibt.
                'iban'    => in_array($this->tab, ['offen', 'freigegeben'], true) && $v->employee !== null
                    ? $this->ibanHinweis($wache, $v) : null,
            ])->all();
    }

    /** @return list<array<string, mixed>> */
    /** Hinweis zur IBAN und merken, welche IBAN gerade angezeigt wird. */
    private function ibanHinweis(\Platform\Recruiting\Services\Vorschuss\IbanWache $wache, RecVorschuss $v): ?string
    {
        // Je Zeile fangen (Review 08.12.2026): ein Datenbankfehler an einer Akte darf nicht die ganze Liste reißen.
        // „Nicht prüfbar“ ist kein Freibrief: gesehen = 0, die Freigabe prüft die IBAN ohnehin selbst noch einmal.
        try {
            $b = $wache->beobachte($v->employee, now());
        } catch (\Throwable $ex) {
            report($ex);
            $this->ibanGesehen[(int) $v->id] = 0;

            return 'IBAN gerade nicht prüfbar';
        }
        $this->ibanGesehen[(int) $v->id] = $b?->id === null ? 0 : (int) $b->id;

        return $wache->hinweis($b, now());
    }

    #[Computed]
    public function laeufe(): array
    {
        return $this->imTeam(RecVorschussLauf::query())->orderByDesc('id')->limit(60)->get()
            ->map(fn (RecVorschussLauf $l) => [
                'id'      => (int) $l->id,
                'wann'    => ZeitAnzeige::ortszeit($l->created_at)?->format('d.m.Y H:i') ?? '',
                'firma'   => VorschussEinstellungen::FIRMEN[$l->firma] ?? $l->firma,
                'anzahl'  => (int) $l->anzahl,
                'summe'   => self::euro((int) $l->summe_cent),
                'bezahlt' => $l->bezahlt_at === null ? null : (ZeitAnzeige::ortszeit($l->bezahlt_at)?->format('d.m.Y') . ' · ' . $l->bezahlt_von),
                'verworfen' => $l->verworfen_at === null ? null : (ZeitAnzeige::ortszeit($l->verworfen_at)?->format('d.m.Y') . ' · ' . $l->verworfen_von),
                // Hat ZAS schon etwas daraus abgeholt, geht Verwerfen nicht mehr (Korrektur dann in ZAS).
                'bei_zas' => RecVorschuss::query()->where('rec_vorschuss_lauf_id', $l->id)->whereNotNull('zas_exported_at')->exists(),
            ])->all();
    }

    #[Computed]
    public function offenAnzahl(): int
    {
        return $this->imTeam(RecVorschuss::query())->where('status', RecVorschuss::ANGEFORDERT)->count();
    }

    /** Der Reiter „Einstellungen“ hat gespeichert: Hinweis „ausgeschaltet“ neu bewerten. */
    #[\Livewire\Attributes\On('vorschuss-einstellungen-gespeichert')]
    public function einstellungenGespeichert(): void
    {
        unset($this->aktiv);
    }

    public function tabWechseln(string $tab): void
    {
        $this->tab = array_key_exists($tab, self::TABS) ? $tab : 'offen';
        $this->meldung = null;
        unset($this->zeilen);
    }

    public function freigeben(int $id): void
    {
        $this->pruefeZugang();
        $v = $this->imTeam(RecVorschuss::query())->find($id);
        if ($v === null) {
            return;
        }
        $text = trim((string) ($this->betrag[$id] ?? ''));
        $cent = $text === '' ? null : self::cent($text);
        if ($text !== '' && $cent === null) {
            $this->meldung = 'Bitte den Betrag als Euro angeben, z. B. 80,00.';

            return;
        }
        $gesehen = array_key_exists($id, $this->ibanGesehen) ? (int) $this->ibanGesehen[$id] : -1;
        $this->ergebnis(app(VorschussDienst::class)->freigeben($v, $cent, $this->wer(), $this->werEmail(), $gesehen), 'Freigegeben.');
    }

    public function ablehnen(int $id): void
    {
        $this->pruefeZugang();
        $v = $this->imTeam(RecVorschuss::query())->find($id);
        if ($v === null) {
            return;
        }
        $this->ergebnis(app(VorschussDienst::class)->ablehnen($v, (string) ($this->notiz[$id] ?? ''), $this->wer()), 'Abgelehnt.');
    }

    public function anlegen(): void
    {
        $this->pruefeZugang();
        $pnr = strtoupper(trim($this->neuPnr));
        // Nur aktive Anstellungen des Teams: eine alte Zeile mit derselben Nummer trägt womöglich eine alte IBAN.
        $team = app(VorschussEinstellungen::class)->teamId();
        $treffer = $pnr === '' ? collect() : RecEmployee::query()->whereRaw('UPPER(personnel_number) = ?', [$pnr])
            ->where('is_active', true)->when($team > 0, fn ($q) => $q->where('team_id', $team))->limit(2)->get();
        if ($treffer->count() > 1) {
            $this->meldung = 'Diese Personalnummer gibt es mehrfach – bitte im Büro klären.';

            return;
        }
        $e = $treffer->first();
        if ($e === null) {
            $this->meldung = 'Keine Anstellung mit dieser Personalnummer gefunden.';

            return;
        }
        $cent = self::cent($this->neuEuro);
        if ($cent === null) {
            $this->meldung = 'Bitte den Betrag als Euro angeben, z. B. 150,00.';

            return;
        }
        $status = app(VorschussDienst::class)->anlegen($e, $cent, $this->neuNotiz, now(), $this->wer(), $this->werEmail());
        if ($status === 'ok') {
            $this->neuPnr = $this->neuEuro = $this->neuNotiz = '';
        }
        $this->ergebnis($status, 'Angelegt und freigegeben – kommt mit der nächsten SEPA-Datei.');
    }

    /** Datei verwerfen (von der Bank abgelehnt o. ä.): die Vorschüsse darin kommen in den nächsten Lauf. */
    public function verwerfen(int $laufId): void
    {
        $this->pruefeZugang();
        $l = $this->imTeam(RecVorschussLauf::query())->find($laufId);
        if ($l === null) {
            return;
        }
        $status = app(VorschussLaeufe::class)->verwerfen($l, $this->wer());
        $this->meldung = match ($status) {
            'ok' => 'Datei verworfen – die Vorschüsse kommen in die nächste Datei.',
            'bei_zas' => 'ZAS hat Vorschüsse aus dieser Datei schon abgeholt – bitte in ZAS korrigieren.',
            'schon' => 'War schon verworfen.',
            default => 'Das geht gerade nicht.',
        };
        unset($this->laeufe, $this->zeilen);
    }

    /** Freigegebenen Vorschuss vor der nächsten Datei zurückziehen (Tippfehler, keine IBAN). Grund ist Pflicht. */
    public function zurueckziehen(int $id): void
    {
        $this->pruefeZugang();
        $v = $this->imTeam(RecVorschuss::query())->find($id);
        if ($v === null) {
            return;
        }
        $this->ergebnis(app(VorschussDienst::class)->zurueckziehen($v, (string) ($this->notiz[$id] ?? ''), $this->wer()), 'Zurückgezogen.');
    }

    public function herunterladen(int $laufId): mixed
    {
        $this->pruefeZugang();
        $l = $this->imTeam(RecVorschussLauf::query())->find($laufId);
        if ($l === null) {
            return null;
        }
        // Markus 01.12.2026: „Status automatisch setzen, wenn ich die Daten hole“ — Herunterladen = bezahlt.
        // Verworfene Dateien gibt es nicht mehr zum Herunterladen.
        $status = app(VorschussLaeufe::class)->bezahlt($l, $this->wer());
        if ($status === 'verworfen' || $status === 'weg') {
            $this->meldung = 'Die Datei ist verworfen.';
            unset($this->laeufe);

            return null;
        }
        unset($this->laeufe);
        $datei = SepaUeberweisung::kennung('Vorschuss-' . $l->firma . '-' . (ZeitAnzeige::ortszeit($l->created_at)?->format('Y-m-d-Hi') ?? $l->id)) . '.xml';
        $inhalt = (string) $l->datei;

        return response()->streamDownload(function () use ($inhalt) {
            echo $inhalt;
        }, $datei, ['Content-Type' => 'application/xml; charset=utf-8']);
    }

    private function ergebnis(string $status, string $ok): void
    {
        $this->meldung = match ($status) {
            'ok' => $ok,
            'ungueltig' => 'Bitte die Eingaben prüfen (Betrag mindestens 1 €, beim Kürzen höchstens der angeforderte Betrag, beim Anlegen und Zurückziehen mit Notiz).',
            'gesperrt' => 'In der Akte ist „kein Vorschuss“ gesetzt (z. B. Pfändung) – bitte ablehnen oder erst in der Akte klären.',
            'keine_iban' => 'In der Akte steht keine gültige IBAN – erst in der Akte klären.',
            'neue_iban' => 'Die IBAN ist neu (unter der Frist). Freigeben kann das nur ein Freigeber – vorher beim Mitarbeiter nachfragen, ob die Bankverbindung stimmt.',
            'iban_geaendert' => 'Die IBAN hat sich seit dem Anzeigen geändert – bitte die Liste neu ansehen.',
            'schon_entschieden' => 'Darüber wurde schon entschieden.',
            'im_lauf' => 'Steckt schon in einer SEPA-Datei.',
            'aus' => 'Der Vorschuss ist ausgeschaltet.',
            'ohne_firma' => 'Die Personalnummer hat keine Firmenkennung (RG/MA).',
            default => 'Das geht gerade nicht.',
        };
        unset($this->zeilen, $this->offenAnzahl);
    }

    /** Nur das Anker-Team (wie die Einstellungen); Zeilen ohne Team gehören dazu. */
    private function imTeam(\Illuminate\Database\Eloquent\Builder $q): \Illuminate\Database\Eloquent\Builder
    {
        $team = app(VorschussEinstellungen::class)->teamId();

        return $team > 0 ? $q->where(fn ($t) => $t->whereNull('team_id')->orWhere('team_id', $team)) : $q;
    }

    private function werEmail(): ?string
    {
        $mail = auth()->user()?->email;

        return is_string($mail) ? $mail : null;
    }

    private function wer(): string
    {
        return (string) (auth()->user()?->name ?? 'unbekannt');
    }

    public static function cent(string $euro): ?int
    {
        return \Platform\Recruiting\Services\Vorschuss\Euro::cent($euro);
    }

    public static function euro(int $cent): string
    {
        return number_format($cent / 100, 2, ',', '.');
    }

    public function render()
    {
        return view('recruiting::livewire.vorschuss.index')->layout('platform::layouts.app');
    }
}
