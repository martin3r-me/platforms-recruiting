<?php

namespace Platform\Recruiting\Livewire\Dispo\Jobs;

use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Locked;
use Livewire\Component;
use Platform\Recruiting\Jobs\SendDispoJobWave;
use Platform\Recruiting\Models\RecApplicantSettings;
use Platform\Recruiting\Models\RecDispoJobOffer;
use Platform\Recruiting\Models\RecDispoJobOfferShift;
use Platform\Recruiting\Models\RecDispoJobRequest;
use Platform\Recruiting\Models\RecDispoJobWave;
use Platform\Recruiting\Services\Zas\Dispo\Jobs\DispoEinsatzZaehler;
use Platform\Recruiting\Services\Zas\Dispo\Jobs\DispoJobAbsagen;
use Platform\Recruiting\Services\Zas\Dispo\Jobs\DispoJobZusagenSortierung;
use Platform\Recruiting\Services\Zas\Dispo\Jobs\DispoJobAnfrageAnlegen;
use Platform\Recruiting\Services\Zas\Dispo\Jobs\DispoJobAnfragen;
use Platform\Recruiting\Services\Zas\Dispo\Jobs\DispoJobFortschritt;
use Platform\Recruiting\Services\Zas\Dispo\Jobs\DispoJobFreigabe;
use Platform\Recruiting\Services\Zas\Dispo\Jobs\DispoJobFreieListe;
use Platform\Recruiting\Services\Zas\Dispo\Jobs\DispoGesellschaft;
use Platform\Recruiting\Services\Zas\Dispo\Jobs\DispoJobFolgewelle;
use Platform\Recruiting\Services\Zas\Dispo\Jobs\DispoJobGedeckt;
use Platform\Recruiting\Services\Zas\Dispo\Jobs\DispoJobKandidaten;
use Platform\Recruiting\Services\Zas\Dispo\Jobs\DispoJobRecipientPlanner;
use Platform\Recruiting\Services\Zas\Dispo\Jobs\DispoJobVersandweg;
use Platform\Recruiting\Services\Zas\Dispo\Jobs\DispoJobVorlagenWaechter;
use Platform\Recruiting\Services\Zas\Dispo\Jobs\DispoJobZahlen;
use Platform\Recruiting\Services\Zas\Dispo\Jobs\DispoJobZasHaken;
use Platform\Recruiting\Services\Zas\Dispo\Jobs\DispoJobZasStand;
use Platform\Recruiting\Services\Zas\Dispo\Jobs\DispoJobZusageAustragen;
use Platform\Recruiting\Services\Zas\Dispo\Jobs\DispoJobZusageVerschieben;
use Platform\Recruiting\Services\Zas\Dispo\Jobs\DispoJobZusagenInfo;

/**
 * Seite einer Anfrage „Jobs anbieten“ (Spec 2026-10-12 §4.6–4.7): Kopf,
 * Schichten mit Zaehlern, Wellen (Fortschritt, Abbrechen, neue Welle) und
 * Rueckmeldungen mit dem Haken „in ZAS eingetragen“.
 *
 * Jede Aktion laedt die Anfrage team-gescopt neu (anfrage()); IDs aus dem
 * Browser werden nur innerhalb dieser Anfrage gesucht.
 */
class Show extends Component
{
    /** Reihenfolge der disjunkten Baender fuer den Vorschlag „naechste Gruppe“. */
    private const BAND_FOLGE = ['0', '1-4', '5-9', '10-19', '20+'];

    /** Ab so vielen Minuten Verzug gilt eine faellige, ungestartete Welle als haengend. */
    public const HAENGT_MINUTEN = 10;

    #[Locked]
    public int $requestId = 0;

    public bool $neueWelleOffen = false;
    /** @var list<string> */
    public array $wGruppen = [];
    /** @var list<string> Blocknummer oder 'ohne' */
    public array $wBloecke = [];
    public bool $wNurPassend = true;
    /** @var list<string> ZAS-Status GO/MA der neuen Welle — vorbelegt aus der letzten Welle. */
    public array $wStati = ['GO'];
    /** @var list<string> Gesellschaft RG/MA — vorbelegt aus der letzten Welle (null = beide). */
    public array $wFirmen = ['RG', 'MA'];
    /** Obergrenze je Welle, vorbelegt aus der Anfrage ('' = alle). */
    public string $wMax = '';
    public string $wStartModus = 'jetzt';
    public string $wMinuten = '30';

    /** Vorschau-Zahlen der neuen Welle — nur bei Aenderung der Auswahl gerechnet, nicht bei jedem Poll. */
    #[Locked]
    public ?array $wZahlen = null;

    /** Schicht, deren Liste „Wer ist an dem Tag frei?“ offen ist (Markus 12.11.2026). */
    public ?int $freiOffen = null;

    /** Sortierung der Zusagen je Schicht (Sheran 07.12.2026): Standard Nachname, Klick auf den Spaltenkopf wechselt. */
    public string $zusageSort = DispoJobZusagenSortierung::STANDARD;

    public string $zusageRichtung = 'asc';

    /** Ablehnen mit optionalem Grund (Spec 6.4) — Feld klappt erst nach dem Klick auf. */
    public bool $ablehnenOffen = false;
    public string $ablehnGrund = '';

    public string $fehler = '';
    public string $hinweis = '';

    public function mount(int $requestId): void
    {
        $this->requestId = $requestId;
        $request = $this->anfrage();
        // Spec §4.7: letzter Tag vorbei → abgeschlossen (wie in der Uebersicht).
        if (DispoJobAnfragen::abgelaufeneSchliessen($this->teamId()) > 0) {
            $request->refresh();
        }

        $letzte = $request->waves()->orderByDesc('nr')->first();
        if ($letzte !== null) {
            $this->wBloecke = array_map(fn ($b) => $b === null ? DispoJobZahlen::OHNE : (string) $b, (array) $letzte->ma_bloecke);
            $this->wGruppen = self::naechsteGruppe((array) $letzte->gruppen);
            $this->wNurPassend = (bool) $letzte->nur_passende_taetigkeit;
            // Alte Welle ohne Statusauswahl wurde an GO + MA geschickt.
            $this->wStati = $letzte->stati === null ? array_keys(DispoJobRecipientPlanner::STATI) : DispoJobRecipientPlanner::stati((array) $letzte->stati);
            $this->wFirmen = $letzte->firmen === null ? array_keys(DispoGesellschaft::ALLE) : DispoGesellschaft::normalize((array) $letzte->firmen);
        }
        $this->wMax = $request->welle_max !== null ? (string) $request->welle_max : '';
    }

    private function teamId(): int
    {
        return (int) (config('recruiting.zas.inbound_team_id') ?: auth()->user()->currentTeam->id);
    }

    /** Team-gescopt — sonst 404. */
    private function anfrage(): RecDispoJobRequest
    {
        $request = RecDispoJobRequest::query()->where('team_id', $this->teamId())->whereKey($this->requestId)->first();
        if ($request === null) {
            abort(404);
        }

        return $request;
    }

    /** @param list<string> $letzte */
    public static function naechsteGruppe(array $letzte): array
    {
        if (in_array('alle', $letzte, true)) {
            return [];
        }
        $max = -1;
        foreach ($letzte as $g) {
            $i = array_search((string) $g, self::BAND_FOLGE, true);
            if ($i !== false) {
                $max = max($max, $i);
            }
        }
        $naechste = self::BAND_FOLGE[$max + 1] ?? null;

        return $naechste === null ? [] : [$naechste];
    }

    private static function istOffen(RecDispoJobRequest $r): bool
    {
        return $r->closed_at === null && $r->status !== RecDispoJobRequest::STATUS_ABGESCHLOSSEN;
    }

    // ------------------------------------------------------------------
    // Daten
    // ------------------------------------------------------------------

    #[Computed]
    public function vorgang(): RecDispoJobRequest
    {
        return $this->anfrage();
    }

    /** Knoepfe „Freigeben“/„Ablehnen“ nur fuer den Freigeber; der Dienst prueft noch einmal. */
    #[Computed]
    public function istFreigeber(): bool
    {
        try {
            return DispoJobVersandweg::istFreigeber(RecApplicantSettings::getOrCreateForTeam($this->teamId()), auth()->user());
        } catch (\Throwable) {
            return false;
        }
    }

    /**
     * Namen fuer die Zeile „beantragt/freigegeben/abgelehnt von …“. Nebeninformation: wirft nie.
     *
     * @return array<int, string> user_id => Name
     */
    #[Computed]
    public function freigabeNamen(): array
    {
        $r = $this->vorgang;
        $ids = array_values(array_filter([$r->freigabe_beantragt_by_user_id, $r->freigegeben_by_user_id, $r->freigabe_abgelehnt_by_user_id]));
        if ($ids === []) {
            return [];
        }
        try {
            return \Platform\Core\Models\User::query()->whereIn('id', $ids)->pluck('name', 'id')
                ->mapWithKeys(fn ($n, $id) => [(int) $id => (string) $n])->all();
        } catch (\Throwable) {
            return [];
        }
    }

    #[Computed]
    public function vorlageName(): string
    {
        $id = $this->vorgang->whatsapp_template_id;
        if ($id === null || !class_exists(\Platform\Integrations\Models\IntegrationsWhatsAppTemplate::class)) {
            return '–';
        }

        return (string) (\Platform\Integrations\Models\IntegrationsWhatsAppTemplate::query()->whereKey($id)->value('name') ?? '–');
    }

    #[Computed]
    public function schichten(): Collection
    {
        $angenommen = fn ($q) => $q->whereNotNull('accepted_at');

        return $this->vorgang->shifts()
            ->with('event:id,name')
            ->withCount([
                'offerShifts as zugesagt' => $angenommen,
                'offerShifts as eingetragen' => fn ($q) => $angenommen($q)->whereNotNull('zas_entered_at'),
                'offerShifts as angekommen' => fn ($q) => $angenommen($q)->whereNotNull('zas_assignment_id'),
            ])
            ->orderBy('datum')->orderBy('von')->orderBy('taetigkeit')
            ->get();
    }

    /** @return array{gesucht:int, zugesagt:int, eingetragen:int, angekommen:int, prozent:int, offen:list<\Platform\Recruiting\Models\RecDispoJobShift>, voll:list<\Platform\Recruiting\Models\RecDispoJobShift>} */
    #[Computed]
    public function fortschritt(): array
    {
        return DispoJobFortschritt::berechnen($this->schichten);
    }

    /**
     * Eingang der letzten echten Dispo-Lieferung aus ZAS (Spec 2026-10-30 §4):
     * Massstab dafuer, ob eine uebergebene Zusage in ZAS haette ankommen muessen.
     * Nur verarbeitete Dateien mit Dispo-Bloecken (keine Test-Dateien, keine reinen
     * Qualifikationslisten), nach Eingangszeit — ein spaeteres Neu-Verarbeiten
     * (dispo-reprocess) macht aus einer alten Datei keine neue Lieferung. Wirft nie.
     */
    #[Computed]
    public function letzteLieferung(): ?\Carbon\CarbonInterface
    {
        try {
            $max = \Platform\Recruiting\Models\RecZasDispoInboundFile::query()
                ->where('parse_status', 'processed')
                ->where('is_test', false)
                ->where('notes', 'like', '%"blocks_found":true%')
                ->max('created_at');

            return $max ? \Carbon\Carbon::parse((string) $max) : null;
        } catch (\Throwable) {
            return null;
        }
    }

    /** @return array{zeilen: array<int, list<RecDispoJobOfferShift>>, info: array<int, array<string,mixed>>} */
    #[Computed]
    public function rueckmeldungen(): array
    {
        $shiftIds = $this->schichten->pluck('id')->all();
        if ($shiftIds === []) {
            return ['zeilen' => [], 'info' => [], 'absagen' => []];
        }
        $zeilen = RecDispoJobOfferShift::query()
            ->whereIn('shift_id', $shiftIds)
            ->whereNotNull('accepted_at')
            ->whereHas('offer', fn ($q) => $q->where('request_id', $this->requestId))
            ->with('offer:id,rec_employee_id,anchor_employee_id')
            ->orderBy('accepted_at')
            ->get();
        $ids = $zeilen->map(fn ($z) => (int) $z->offer?->rec_employee_id)->filter()->unique()->values()->all();

        return [
            'zeilen'  => $zeilen->groupBy('shift_id')->map(fn ($g) => $g->all())->all(),
            'info'    => DispoJobZusagenInfo::laden($ids, now()->format('Y-m')),
            // „Kann nicht“ je Schicht (Spec 2026-10-27 §5), sichtbar fuer alle.
            'absagen' => DispoJobAbsagen::jeSchichten($shiftIds),
        ];
    }

    public function zusagenSortieren(string $spalte): void
    {
        [$this->zusageSort, $this->zusageRichtung] = DispoJobZusagenSortierung::klick($this->zusageSort, $this->zusageRichtung, $spalte);
    }

    public function freiUmschalten(int $shiftId): void
    {
        $this->freiOffen = $this->freiOffen === $shiftId ? null : $shiftId;
    }

    /**
     * „Wer ist an dem Tag frei?“ fuer die aufgeklappte Schicht (Markus 12.11.2026):
     * zum persoenlichen Ansprechen ausserhalb der Wellen. Grundmenge = Filialen,
     * an die diese Anfrage bisher ging (ohne Welle: alle). Eine Minute gepuffert —
     * die Seite pollt, und die Kandidaten-Abfrage laedt alle aktiven Mitarbeiter.
     *
     * @return ?array{zeilen: list<array<string,mixed>>, ohne: array<string,int>, filialen: list<string>, um: string}
     */
    #[Computed]
    public function freieListe(): ?array
    {
        $schicht = $this->freiOffen === null ? null : $this->schichten->firstWhere('id', $this->freiOffen);
        if ($schicht === null || $schicht->datum->format('Y-m-d') < now()->toDateString()) {
            return null;
        }
        $teamId = $this->teamId();

        return Cache::remember('dispo-jobs-frei:' . $teamId . ':' . (int) $schicht->id, 60, function () use ($schicht, $teamId) {
            $liste = DispoJobFreieListe::laden($teamId, $this->vorgang, $schicht);
            foreach ($liste['zeilen'] as &$z) {
                $z['filiale'] = DispoJobKandidaten::blockLabel($z['block']);
            }
            unset($z);

            return $liste + [
                'filialen' => $liste['bloecke'] === null ? [] : array_map(fn ($b) => DispoJobKandidaten::blockLabel($b), $liste['bloecke']),
                'um'       => now()->format('H:i'),
            ];
        });
    }

    /** @return list<array<string,mixed>> */
    #[Computed]
    public function wellen(): array
    {
        $out = [];
        // Vor der Freigabe ist keine Welle faellig (und haengt nicht) — der Job laesst sie bewusst liegen.
        $vorFreigabe = !$this->vorgang->darfSenden();
        foreach ($this->vorgang->waves()->orderBy('nr')->get() as $w) {
            $laeuft = $w->started_at !== null && $w->finished_at === null;
            $faellig = !$vorFreigabe && $w->started_at === null && $w->finished_at === null && ($w->scheduled_for === null || !$w->scheduled_for->isFuture());
            $fortschritt = $laeuft && $w->job_uuid ? Cache::get(SendDispoJobWave::cacheKey($w->job_uuid)) : null;
            $out[] = [
                'id'          => (int) $w->id,
                'nr'          => (int) $w->nr,
                'gruppen'     => array_map(fn ($g) => DispoEinsatzZaehler::BAENDER[(string) $g] ?? (string) $g, (array) $w->gruppen),
                'bloecke'     => array_map(fn ($b) => DispoJobKandidaten::blockLabel($b === null ? null : (int) $b), (array) $w->ma_bloecke),
                'nur_passend' => (bool) $w->nur_passende_taetigkeit,
                'stati'       => DispoJobRecipientPlanner::statiLabel($w->stati),
                'firmen'      => DispoGesellschaft::label($w->firmen),
                'auto'        => (bool) $w->auto,
                'gestoppt'    => is_array($w->summary) ? (DispoJobFolgewelle::GRUENDE[$w->summary['gestoppt'] ?? ''] ?? null) : null,
                'geplant'     => $w->scheduled_for,
                'gestartet'   => $w->started_at,
                'fertig'      => $w->finished_at,
                'wartet'      => $w->started_at === null && $w->finished_at === null,
                'vor_freigabe' => $vorFreigabe,
                'faellig'     => $faellig,
                // Faellig, aber seit ueber HAENGT_MINUTEN nicht gestartet: der Hintergrunddienst laeuft vermutlich nicht.
                'haengt'      => $faellig && ($w->scheduled_for ?? $w->created_at)?->lt(now()->subMinutes(self::HAENGT_MINUTEN)) === true,
                'laeuft'      => $laeuft,
                'stand'       => $laeuft ? (is_array($fortschritt) ? $fortschritt : null) : (is_array($w->summary) ? $w->summary : null),
            ];
        }

        return $out;
    }

    /** @return list<array{block:?int, label:string, nummern:list<string>, count:int}> */
    #[Computed(persist: true, seconds: 300)]
    public function blockOptionen(): array
    {
        return DispoJobKandidaten::blockOptionen($this->teamId());
    }

    private function auswahl(): array
    {
        $erlaubt = array_map(fn ($o) => $o['block'] === null ? DispoJobZahlen::OHNE : (string) $o['block'], $this->blockOptionen);

        return [
            'gruppen'     => DispoJobZahlen::gruppen($this->wGruppen),
            'bloecke'     => DispoJobZahlen::bloecke(array_intersect($this->wBloecke, $erlaubt)),
            'nur_passend' => $this->wNurPassend,
            'stati'       => DispoJobRecipientPlanner::stati($this->wStati),
            'firmen'      => DispoGesellschaft::normalize($this->wFirmen),
            'max'         => ctype_digit(trim($this->wMax)) && (int) trim($this->wMax) > 0 ? min(9999, (int) trim($this->wMax)) : null,
        ];
    }

    /** Offene, kuenftige Schichten — dieselbe Menge, die der Job beim Start anbietet. */
    private function offeneSchichten(RecDispoJobRequest $request): array
    {
        return DispoJobGedeckt::offeneSchichten($request);
    }

    private function zahlenRechnen(): void
    {
        $request = $this->anfrage();
        $schon = RecDispoJobOffer::query()->where('request_id', $request->id)->pluck('anchor_employee_id')
            ->mapWithKeys(fn ($v) => [(int) $v => true])->all();
        $this->wZahlen = DispoJobZahlen::berechnen($this->teamId(), $this->offeneSchichten($request), $schon, $this->auswahl());
    }

    // ------------------------------------------------------------------
    // Aktionen
    // ------------------------------------------------------------------

    public function neueWelleUmschalten(): void
    {
        $this->fehler = '';
        $request = $this->anfrage();
        $this->neueWelleOffen = !$this->neueWelleOffen && self::istOffen($request) && $request->darfSenden();
        $this->wZahlen = null;
        if ($this->neueWelleOffen) {
            $this->zahlenRechnen();
        }
    }

    public function updated(string $name): void
    {
        if ($this->neueWelleOffen && in_array(explode('.', $name)[0], ['wGruppen', 'wBloecke', 'wNurPassend', 'wStati', 'wFirmen', 'wMax'], true)) {
            $this->zahlenRechnen();
        }
    }

    public function neueWelle(): void
    {
        $this->fehler = '';
        $this->hinweis = '';
        $request = $this->anfrage();
        if (!self::istOffen($request)) {
            $this->fehler = 'Die Anfrage ist abgeschlossen.';

            return;
        }
        // Freigabe (Spec 6.4): vor der Freigabe legt auch „Neue Welle“ nichts an — der Job wuerde sie nur liegen lassen.
        if (!$request->darfSenden()) {
            $this->fehler = $request->freigabeAbgelehnt() ? 'Die Freigabe wurde abgelehnt.' : 'Die Anfrage wartet auf Freigabe.';

            return;
        }
        $auswahl = $this->auswahl();
        $minuten = 0;
        if ($this->wStartModus === 'spaeter') {
            $minuten = ctype_digit(trim($this->wMinuten)) ? (int) trim($this->wMinuten) : 0;
        }
        $fehler = match (true) {
            $auswahl['bloecke'] === [] => 'Bitte wähle mindestens eine Mitarbeiterfiliale.',
            $auswahl['gruppen'] === [] => 'Bitte wähle mindestens eine Gruppe.',
            $auswahl['stati'] === [] => 'Bitte wähle mindestens einen Status.',
            $auswahl['firmen'] === [] => 'Bitte wähle mindestens eine Gesellschaft.',
            $this->offeneSchichten($request) === [] => 'Alle Schichten sind gedeckt oder liegen in der Vergangenheit.',
            $this->wStartModus === 'spaeter' && ($minuten < 1 || $minuten > 1440) => 'Bitte gib zwischen 1 und 1440 Minuten an.',
            default => null,
        };
        if ($fehler !== null) {
            $this->fehler = $fehler;

            return;
        }

        // Vorlage je Welle neu pruefen — sie kann seit dem Anlegen bei Meta geaendert oder abgelehnt worden sein.
        // Im Portal-Weg gibt es keine Vorlage (Spec 6.3).
        $vorlagenProblem = $request->istPortal() ? null
            : DispoJobVorlagenWaechter::fuerVorlage($request->whatsapp_template_id !== null ? (int) $request->whatsapp_template_id : null);
        if ($vorlagenProblem !== null) {
            $this->fehler = 'Mit dieser Vorlage kannst du keine Welle starten: ' . $vorlagenProblem
                . ' Lege bitte eine neue Anfrage mit einer passenden Vorlage an.';

            return;
        }

        // Die Obergrenze gilt ab jetzt auch fuer automatische Folgewellen.
        if ($request->welle_max !== ($auswahl['max'] ?? null)) {
            $request->update(['welle_max' => $auswahl['max'] ?? null]);
        }
        $wave = DispoJobAnfrageAnlegen::welle($request, $auswahl + ['minuten' => $minuten]);
        DispoJobAnfrageAnlegen::starten($wave, $this->teamId(), auth()->id() !== null ? (int) auth()->id() : null);

        $this->hinweis = $minuten > 0
            ? 'Welle ' . $wave->nr . ' ist geplant für ' . $wave->scheduled_for->format('H:i') . ' Uhr.'
            : 'Welle ' . $wave->nr . ' startet gleich.';
        $this->neueWelleOffen = false;
        $this->wZahlen = null;
        $this->wGruppen = self::naechsteGruppe($auswahl['gruppen']);
    }

    /** Geplante Welle abbrechen = loeschen, solange sie nicht gestartet ist (der Job ueberspringt fehlende Wellen). */
    public function abbrechen(int $waveId): void
    {
        $this->fehler = '';
        $request = $this->anfrage();
        // Gesamtpruefung I2: vor der Entscheidung bzw. nach Ablehnung nicht — sonst meldete
        // die spaetere Freigabe „Welle 1 startet“, obwohl keine Welle mehr da ist.
        if (!$request->darfSenden()) {
            $this->fehler = $request->freigabeAbgelehnt() ? 'Die Freigabe wurde abgelehnt.' : 'Die Anfrage wartet auf Freigabe.';

            return;
        }
        $geloescht = RecDispoJobWave::query()->whereKey($waveId)->where('request_id', $request->id)->whereNull('started_at')->delete();
        if ($geloescht === 0) {
            $this->fehler = 'Die Welle läuft schon — abbrechen geht nicht mehr.';
        }
    }

    public function zasHaken(int $offerShiftId): void
    {
        DispoJobZasHaken::umschalten($this->anfrage(), $offerShiftId, auth()->id() !== null ? (int) auth()->id() : null);
    }

    /**
     * Zusage auf eine andere Schicht derselben VA am selben Tag ziehen (Markus 06.11.).
     * Zielschicht kommt aus der Auswahl in der Zeile; „0“ = Platzhalter, nichts tun.
     */
    public function verschieben(int $offerShiftId, int $zielShiftId): void
    {
        $this->fehler = '';
        $this->hinweis = '';
        if ($zielShiftId <= 0) {
            return;
        }
        $ergebnis = DispoJobZusageVerschieben::ausfuehren($this->anfrage(), $offerShiftId, $zielShiftId);
        if ($ergebnis === DispoJobZusageVerschieben::OK) {
            $this->hinweis = DispoJobZusageVerschieben::TEXTE[$ergebnis];
        } else {
            $this->fehler = DispoJobZusageVerschieben::TEXTE[$ergebnis] ?? DispoJobZusageVerschieben::TEXTE[DispoJobZusageVerschieben::WEG];
        }
        unset($this->rueckmeldungen, $this->schichten, $this->fortschritt, $this->zasAndereSchicht);
    }

    /**
     * Zusage austragen (Spec 2026-11-20 Punkt 2, Markus 20.11.2026): Platz wird
     * frei, die Person bekommt die Schicht nicht noch einmal angeboten.
     */
    public function austragen(int $offerShiftId): void
    {
        $this->fehler = '';
        $this->hinweis = '';
        if (!self::istOffen($this->anfrage())) {
            $this->fehler = 'Die Anfrage ist abgeschlossen — Austragen geht nur bei laufenden Anfragen.';

            return;
        }
        $ergebnis = DispoJobZusageAustragen::ausfuehren($this->anfrage(), $offerShiftId, auth()->id() !== null ? (int) auth()->id() : null);
        if ($ergebnis['ergebnis'] === DispoJobZusageAustragen::OK) {
            $this->hinweis = DispoJobZusageAustragen::TEXTE[DispoJobZusageAustragen::OK]
                . (DispoJobZusageAustragen::zasHinweis($ergebnis) !== '' ? ' ' . DispoJobZusageAustragen::zasHinweis($ergebnis) : '');
        } else {
            $this->fehler = DispoJobZusageAustragen::TEXTE[$ergebnis['ergebnis']] ?? DispoJobZusageAustragen::TEXTE[DispoJobZusageAustragen::WEG];
        }
        $this->nachAenderung();
    }

    /** Versehentlich ausgetragen: zurueck, solange der Platz frei ist. */
    public function austragenRueckgaengig(int $offerShiftId): void
    {
        $this->fehler = '';
        $this->hinweis = '';
        $ergebnis = DispoJobZusageAustragen::zuruecknehmen($this->anfrage(), $offerShiftId);
        if ($ergebnis === DispoJobZusageAustragen::OK) {
            $this->hinweis = 'Austragen rückgängig gemacht — die Zusage gilt wieder.';
        } else {
            $this->fehler = DispoJobZusageAustragen::TEXTE[$ergebnis] ?? DispoJobZusageAustragen::TEXTE[DispoJobZusageAustragen::WEG];
        }
        $this->nachAenderung();
    }

    private function nachAenderung(): void
    {
        unset($this->rueckmeldungen, $this->schichten, $this->fortschritt, $this->zasAndereSchicht, $this->wiederFrei);
    }

    /**
     * „N Plätze wieder frei“ (Spec 2026-11-20 Punkt 2): der Wellenplan ist zu
     * Ende (keine Welle wartet oder laeuft) und danach wurde jemand ausgetragen.
     * 0 = kein Hinweis. Laufen noch Wellen, bieten sie den Platz von selbst an.
     */
    #[Computed]
    public function wiederFrei(): int
    {
        $r = $this->vorgang;
        if (!self::istOffen($r) || !$r->darfSenden()) {
            return 0;
        }
        $wellen = $r->waves()->get(['id', 'started_at', 'finished_at']);
        if ($wellen->isEmpty() || $wellen->contains(fn ($w) => $w->finished_at === null)) {
            return 0;
        }
        // Ab dem Start der letzten Welle (Review 20.11. M3): sie hat ihre Schichten beim Start gelesen,
        // eine Austragung waehrend sie lief bietet sie nicht mehr an.
        $ende = $wellen->max('started_at') ?? $wellen->max('finished_at');
        $ausgetragen = RecDispoJobOfferShift::query()
            ->where('declined_reason', DispoJobZusageAustragen::GRUND)
            ->where('declined_at', '>=', $ende)
            ->whereHas('offer', fn ($q) => $q->where('request_id', $r->id))
            ->exists();
        if (!$ausgetragen) {
            return 0;
        }
        $offen = array_column(DispoJobGedeckt::offeneSchichten($r), 'id');
        $frei = 0;
        foreach ($this->schichten as $s) {
            if (in_array((int) $s->id, $offen, true)) {
                $frei += max(0, (int) $s->gesucht - (int) $s->zugesagt);
            }
        }

        return $frei;
    }

    /**
     * Zielschichten je Schicht fuer „Verschieben nach …“: andere Schichten der Anfrage auf derselben VA am selben Tag.
     *
     * @return array<int, list<array{id:int, label:string}>> shift_id => Ziele
     */
    #[Computed]
    public function verschiebeZiele(): array
    {
        $out = [];
        foreach ($this->schichten as $s) {
            $out[(int) $s->id] = DispoJobZusageVerschieben::ziele($s, $this->schichten);
        }

        return $out;
    }

    /**
     * ZAS fuehrt die Person in einer anderen Schicht (Markus 06.11.). Nebeninformation:
     * ein Fehler hier darf die Seite nicht abschiessen.
     *
     * @return array<int, string> offer_shift_id => „17:00–03:00“
     */
    #[Computed]
    public function zasAndereSchicht(): array
    {
        try {
            $zeilen = collect($this->rueckmeldungen['zeilen'])->flatten(1);

            return DispoJobZasStand::andereSchicht($zeilen, $this->schichten);
        } catch (\Throwable $e) {
            return [];
        }
    }

    public function alleEintragen(int $shiftId): void
    {
        $this->fehler = '';
        $n = DispoJobZasHaken::alle($this->anfrage(), $shiftId, auth()->id() !== null ? (int) auth()->id() : null);
        $this->hinweis = $n > 0 ? $n . ' ' . ($n === 1 ? 'Zusage' : 'Zusagen') . ' als in ZAS eingetragen markiert.' : '';
    }

    /** Schicht von Hand als gedeckt markieren (Spec 2026-10-27 §4): Seite zeigt „schon voll“, Wellen lassen sie aus. */
    public function gedecktMarkieren(int $shiftId): void
    {
        $this->fehler = '';
        DispoJobGedeckt::markieren($this->anfrage(), $shiftId);
        unset($this->schichten, $this->fortschritt);
    }

    public function gedecktOeffnen(int $shiftId): void
    {
        $this->fehler = '';
        DispoJobGedeckt::oeffnen($this->anfrage(), $shiftId);
        unset($this->schichten, $this->fortschritt);
    }

    /** Keine weiteren automatischen Wellen; von Hand geht weiterhin alles. */
    public function automatikStoppen(): void
    {
        $this->fehler = '';
        $request = $this->anfrage();
        $request->update(['welle_abstand_minuten' => null]);
        RecDispoJobWave::query()->where('request_id', $request->id)->where('auto', true)->whereNull('started_at')->delete();
        $this->hinweis = 'Keine weiteren automatischen Wellen. Du kannst jederzeit von Hand eine neue Welle starten.';
        unset($this->vorgang, $this->wellen);
    }

    /** Spec 6.4 „Ja“: nur der Freigeber (geprueft im Dienst), danach startet Welle 1. */
    public function freigeben(): void
    {
        $this->fehler = '';
        $this->hinweis = '';
        $start = $this->startGeplant();
        $ergebnis = DispoJobFreigabe::freigeben($this->anfrage(), auth()->user(), $this->teamId());
        $this->freigabeMeldung($ergebnis, 'Freigegeben. Welle 1 startet' . ($start !== null ? ' am ' . $start->format('d.m.') . ' um ' . $start->format('H:i') . ' Uhr' : '') . '.', 'Freigegeben.');
    }

    /**
     * Kuenftiger Start der naechsten wartenden Welle, sonst null (= startet sofort).
     * Gesamtpruefung I3: Dialog und Meldung sagten „sofort“ auch bei geplantem Start.
     */
    public function startGeplant(): ?\Carbon\CarbonInterface
    {
        $welle = $this->anfrage()->waves()
            ->whereNull('started_at')->whereNull('finished_at')->orderBy('nr')->first();

        return $welle?->scheduled_for !== null && $welle->scheduled_for->isFuture() ? $welle->scheduled_for : null;
    }

    public function ablehnenUmschalten(): void
    {
        $this->ablehnenOffen = !$this->ablehnenOffen;
        $this->ablehnGrund = '';
    }

    /** Spec 6.4 „Nein“: mit optionalem kurzem Grund, es geht nichts raus. */
    public function ablehnen(): void
    {
        $this->fehler = '';
        $this->hinweis = '';
        $ergebnis = DispoJobFreigabe::ablehnen($this->anfrage(), auth()->user(), $this->ablehnGrund);
        $this->freigabeMeldung($ergebnis, 'Freigabe abgelehnt. Es geht nichts raus.');
        if ($ergebnis === DispoJobFreigabe::OK) {
            $this->ablehnenOffen = false;
            $this->ablehnGrund = '';
        }
    }

    /** Nach einer Ablehnung: „Stattdessen im Portal bereitstellen“ — darf jeder Disponent. */
    public function insPortal(): void
    {
        $this->fehler = '';
        $this->hinweis = '';
        $ergebnis = DispoJobFreigabe::insPortal($this->anfrage(), $this->teamId(), auth()->id() !== null ? (int) auth()->id() : null);
        $this->freigabeMeldung($ergebnis, 'Die Anfrage geht jetzt ins Mitarbeiterportal. Welle 1 startet.', 'Die Anfrage geht jetzt ins Mitarbeiterportal.');
    }

    /** $entschieden: Satzanfang, wenn gespeichert, aber keine wartende Welle da war (Altfall). */
    private function freigabeMeldung(string $ergebnis, string $ok, string $entschieden = ''): void
    {
        match ($ergebnis) {
            DispoJobFreigabe::OK => $this->hinweis = $ok,
            DispoJobFreigabe::KEINE_WELLE => $this->hinweis = $entschieden . ' Es gibt keine wartende Welle — bitte über ‚Neue Welle‘ starten.',
            DispoJobFreigabe::NICHT_BERECHTIGT => $this->fehler = 'Nur der hinterlegte Freigeber kann freigeben oder ablehnen.',
            default => $this->fehler = 'Die Anfrage wartet nicht mehr auf diese Entscheidung — bitte lade die Seite neu.',
        };
        unset($this->vorgang, $this->wellen, $this->freigabeNamen);
    }

    public function abschliessen(): void
    {
        $request = $this->anfrage();
        if (self::istOffen($request)) {
            $request->update(['status' => RecDispoJobRequest::STATUS_ABGESCHLOSSEN, 'closed_at' => now()]);
        }
        $this->neueWelleOffen = false;
    }

    public function render()
    {
        return view('recruiting::livewire.dispo.jobs.show', [
            'offen' => self::istOffen($this->vorgang),
            'toepfeLabels' => DispoJobRecipientPlanner::TOEPFE,
            // Bestätigungsfrage vor dem Austragen (02.12.2026): bei eingeschaltetem Schalter nicht mehr „bitte in ZAS austragen“.
            'austragenAutomatisch' => (function (): bool {
                try {
                    return app(\Platform\Recruiting\Services\Zas\Dispo\Jobs\ZasAustragenSchalter::class)->aktiv();
                } catch (\Throwable) {
                    return false;
                }
            })(),
        ])->layout('platform::layouts.app');
    }
}
