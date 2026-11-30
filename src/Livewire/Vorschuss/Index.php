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
 * Vorschuss anlegen, die gebündelten SEPA-Dateien herunterladen und als bezahlt abhaken (Markus).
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
        $q = $this->imTeam(RecVorschuss::query())->with('employee:id,first_name,last_name,personnel_number')->whereIn('status', $status);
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
            ])->all();
    }

    /** @return list<array<string, mixed>> */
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
            ])->all();
    }

    #[Computed]
    public function offenAnzahl(): int
    {
        return $this->imTeam(RecVorschuss::query())->where('status', RecVorschuss::ANGEFORDERT)->count();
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
        $this->ergebnis(app(VorschussDienst::class)->freigeben($v, $cent, $this->wer()), 'Freigegeben.');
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
        $e = $pnr === '' ? null : RecEmployee::query()->whereRaw('UPPER(personnel_number) = ?', [$pnr])->first();
        if ($e === null) {
            $this->meldung = 'Keine Anstellung mit dieser Personalnummer gefunden.';

            return;
        }
        $cent = self::cent($this->neuEuro);
        if ($cent === null) {
            $this->meldung = 'Bitte den Betrag als Euro angeben, z. B. 150,00.';

            return;
        }
        $status = app(VorschussDienst::class)->anlegen($e, $cent, $this->neuNotiz, now(), $this->wer());
        if ($status === 'ok') {
            $this->neuPnr = $this->neuEuro = $this->neuNotiz = '';
        }
        $this->ergebnis($status, 'Angelegt und freigegeben – kommt mit der nächsten SEPA-Datei.');
    }

    public function bezahlt(int $laufId): void
    {
        $this->pruefeZugang();
        $l = $this->imTeam(RecVorschussLauf::query())->find($laufId);
        if ($l === null) {
            return;
        }
        $status = app(VorschussLaeufe::class)->bezahlt($l, $this->wer());
        $this->meldung = match ($status) {
            'ok' => 'Als bezahlt abgehakt.',
            'schon' => 'War schon als bezahlt abgehakt.',
            default => 'Das geht gerade nicht.',
        };
        unset($this->laeufe);
    }

    public function herunterladen(int $laufId): mixed
    {
        $this->pruefeZugang();
        $l = $this->imTeam(RecVorschussLauf::query())->find($laufId);
        if ($l === null) {
            return null;
        }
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
            'ungueltig' => 'Bitte die Eingaben prüfen (Betrag mindestens 1 €, beim Kürzen höchstens der angeforderte Betrag, beim Anlegen mit Notiz).',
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

    private function wer(): string
    {
        return (string) (auth()->user()?->name ?? 'unbekannt');
    }

    /** „80“, „80,5“, „80,50“ → Cent; null bei ungültig. */
    public static function cent(string $euro): ?int
    {
        $euro = str_replace(',', '.', trim($euro));
        if (!preg_match('/^\d{1,5}(\.\d{1,2})?$/', $euro)) {
            return null;
        }

        return (int) round(((float) $euro) * 100);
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
