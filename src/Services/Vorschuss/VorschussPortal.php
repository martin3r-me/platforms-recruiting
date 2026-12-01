<?php

namespace Platform\Recruiting\Services\Vorschuss;

use Platform\Recruiting\Models\RecEmployee;
use Platform\Recruiting\Models\RecVorschuss;
use Platform\Recruiting\Services\Zas\Dispo\DispoIdentityResolver;

/**
 * Vorschuss im Mitarbeiterportal: je Anstellung der Person (RG und/oder MA) was verfügbar ist, was
 * im Monat schon angefordert wurde, und die Anforderung selbst. Die Anstellung muss zur Person der
 * Sitzung gehören — geprüft bei jeder Aktion.
 */
class VorschussPortal
{
    public function __construct(
        private readonly VorschussEinstellungen $einstellungen,
        private readonly VorschussRechner $rechner,
        private readonly VorschussDienst $dienst,
        private readonly DispoIdentityResolver $identitaet,
    ) {}

    /**
     * null = Vorschuss aus (dann zeigt das Portal nichts).
     *
     * @return list<array{id:int, firma:string, monat:string, verfuegbar:?string, hinweis:?string, eintraege:list<array{betrag:string, status:string, wann:string}>}>|null
     */
    public function uebersicht(RecEmployee $angemeldet, \DateTimeInterface $jetzt, bool $duzen): ?array
    {
        if (!$this->einstellungen->aktiv()) {
            return null;
        }
        $zeilen = [];
        // Bis zum Stichtag zählt der Vorschuss noch für den Vormonat — das Portal nennt den Monat beim Namen.
        $monat = VorschussRechner::monat($jetzt);
        $monatName = VorschussRechner::monatName($monat);
        foreach ($this->anstellungen($angemeldet) as $e) {
            $firma = VorschussRechner::firma($e->personnel_number);
            if ($firma === null) {
                continue;
            }
            $hindernis = $this->rechner->hindernis($e);
            $r = $hindernis === null ? $this->rechner->rechne($e, $jetzt) : null;
            $eintraege = RecVorschuss::query()
                ->where('rec_employee_id', $e->id)
                ->where('monat', $monat)
                ->orderByDesc('id')->get()
                ->map(fn (RecVorschuss $v) => [
                    'betrag' => number_format($v->zaehltCent() / 100, 2, ',', '.'),
                    'status' => self::statusText((string) $v->status),
                    'wann'   => $v->created_at?->copy()->setTimezone('Europe/Berlin')->format('d.m.') ?? '',
                ])->all();
            $zeilen[] = [
                'id'         => (int) $e->id,
                'firma'      => VorschussEinstellungen::FIRMEN[$firma],
                'monat'      => $monatName,
                'verfuegbar' => $r === null ? null : number_format($r['verfuegbarCent'] / 100, 2, ',', '.'),
                'hinweis'    => $hindernis !== null ? self::hindernisText($hindernis, $duzen)
                    : ($r['verfuegbarCent'] < 100 ? ($duzen
                        ? 'Im Moment ist kein Vorschuss verfügbar. Er richtet sich nach deinen erledigten Stunden im ' . $monatName . '.'
                        : 'Im Moment ist kein Vorschuss verfügbar. Er richtet sich nach Ihren erledigten Stunden im ' . $monatName . '.') : null),
                'eintraege'  => $eintraege,
            ];
        }

        return $zeilen;
    }

    /** Meldung für das Portal. */
    public function anfordern(RecEmployee $angemeldet, int $anstellungId, string $euro, \DateTimeInterface $jetzt, bool $duzen): string
    {
        $e = null;
        foreach ($this->anstellungen($angemeldet) as $kandidat) {
            if ((int) $kandidat->id === $anstellungId) {
                $e = $kandidat;
            }
        }
        if ($e === null) {
            return 'Das geht gerade nicht.';
        }
        $cent = Euro::cent($euro);
        if ($cent === null) {
            return $duzen ? 'Bitte gib einen Betrag in Euro ein, z. B. 50.' : 'Bitte geben Sie einen Betrag in Euro ein, z. B. 50.';
        }
        if ($cent > VorschussDienst::MAX_CENT) {
            return $duzen ? 'Der Betrag ist höher als dein verfügbarer Vorschuss.' : 'Der Betrag ist höher als Ihr verfügbarer Vorschuss.';
        }
        $name = trim($e->first_name . ' ' . $e->last_name) . ' (Portal)';
        $status = $this->dienst->anfordern($e, $cent, $jetzt, $name);

        return match ($status) {
            'ok' => $this->einstellungen->ohneFreigabe()
                ? ($duzen ? 'Danke! Dein Vorschuss wird mit der nächsten Überweisung ausgezahlt.' : 'Danke! Ihr Vorschuss wird mit der nächsten Überweisung ausgezahlt.')
                : ($duzen ? 'Danke! Dein Vorschuss wird geprüft und dann überwiesen.' : 'Danke! Ihr Vorschuss wird geprüft und dann überwiesen.'),
            'zu_hoch' => $duzen ? 'Der Betrag ist höher als dein verfügbarer Vorschuss.' : 'Der Betrag ist höher als Ihr verfügbarer Vorschuss.',
            'ungueltig' => $duzen ? 'Bitte gib mindestens 1 € ein.' : 'Bitte geben Sie mindestens 1 € ein.',
            'keine_iban' => $duzen ? 'Bitte hinterlege zuerst eine gültige IBAN in deinem Profil.' : 'Bitte hinterlegen Sie zuerst eine gültige IBAN in Ihrem Profil.',
            default => self::hindernisText($status, $duzen),
        };
    }

    /** @return list<RecEmployee> aktive, nicht gesperrte Anstellungen der Person */
    private function anstellungen(RecEmployee $angemeldet): array
    {
        $ids = $this->identitaet->groupFor((int) $angemeldet->id);

        $liste = RecEmployee::query()->whereIn('id', $ids)->where('is_active', true)->whereNull('portal_locked_at')
            ->with('hrData')->orderBy('id')->get()->all();
        // RheinGedeck vor MA, wie in den Einstellungen.
        $rang = array_flip(array_keys(VorschussEinstellungen::FIRMEN));
        usort($liste, fn ($a, $b) => ($rang[VorschussRechner::firma($a->personnel_number)] ?? 9) <=> ($rang[VorschussRechner::firma($b->personnel_number)] ?? 9));

        return $liste;
    }

    public static function hindernisText(string $hindernis, bool $duzen): string
    {
        return match ($hindernis) {
            'akte' => $duzen
                ? 'Ein Vorschuss geht erst, wenn deine Personalakte vollständig ist. Was noch fehlt, siehst du auf der Startseite.'
                : 'Ein Vorschuss geht erst, wenn Ihre Personalakte vollständig ist. Was noch fehlt, sehen Sie auf der Startseite.',
            default => $duzen
                ? 'Ein Vorschuss ist für dich gerade nicht möglich. Bei Fragen melde dich gern im Büro.'
                : 'Ein Vorschuss ist für Sie gerade nicht möglich. Bei Fragen melden Sie sich gern im Büro.',
        };
    }

    private static function statusText(string $status): string
    {
        return match ($status) {
            RecVorschuss::ANGEFORDERT => 'wird geprüft',
            RecVorschuss::FREIGEGEBEN => 'wird überwiesen',
            RecVorschuss::BEZAHLT => 'überwiesen',
            RecVorschuss::ABGELEHNT => 'abgelehnt',
            default => $status,
        };
    }
}
