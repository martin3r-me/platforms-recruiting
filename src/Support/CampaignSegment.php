<?php

namespace Platform\Recruiting\Support;

/**
 * Kampagne „Neue Termine" (Spec §5.2): entscheidet pro Bewerber, welches
 * Template rausgeht, ob er vorausgewaehlt ist und welche Badges HR sieht.
 *
 * Pure Entscheidungslogik ohne Framework (Muster SeatStandbyPolicy). Die
 * Eloquent-Seite (NewDatesCampaignRecipients) baut die Eingabe, diese Klasse
 * kennt weder Modelle noch MGL-Phasen-IDs — nur die Lage relativ zum
 * Buchungsschritt der Stelle. Damit gilt dieselbe Regel fuer jede Filiale.
 */
final class CampaignSegment
{
    /** Template A: Bewerbung vervollstaendigen (URL-Button → /form/{token}). */
    public const TEMPLATE_FORM = 'A';

    /** Template B: Terminauswahl (URL-Button → /recruiting/interviews/{token}). */
    public const TEMPLATE_BOOKING = 'B';

    /**
     * Was die Person BEKOMMT, in HR-Sprache (UX-Paket 06.10.2026): die
     * Buchstaben A/B sagten dem Kunden nichts. Dieselben zwei Worte stehen an
     * der Zeile, im Zaehler, an der Vorschau und in der Bestaetigung — EINE
     * Quelle, damit nirgends ein dritter Name auftaucht.
     */
    public static function empfaengtLabel(string $template): string
    {
        return $template === self::TEMPLATE_FORM ? 'Angaben ergänzen' : 'Termine ansehen';
    }

    /** Wer in diesem Fenster schon eine Kampagne bekam, ist default abgehakt. */
    public const RECENT_CAMPAIGN_DAYS = 14;

    /**
     * Wer in diesem Fenster eine Wartelisten-Benachrichtigung („ein Termin ist
     * frei geworden") bekam, ist fuer den Sammelversand gesperrt — die
     * Kampagne sagt ihm dasselbe. Kuerzer als RECENT_CAMPAIGN_DAYS, weil ein
     * freier Platz schnell wieder weg ist: nach drei Tagen darf man nachfassen.
     */
    public const RECENT_WAITLIST_NOTICE_DAYS = 3;

    /**
     * Ordnungszahl des Buchungsschritts der Stelle.
     *  - erste aktive Phase mit completion_type 'booking' → deren order
     *  - sonst erste aktive Phase mit completion_config.send_booking_notification_on_completion → order + 1
     *    (Legacy-Stellen: Buchungslink kommt am Ende dieser Phase)
     *  - sonst letzte aktive Phase + 1
     *  - keine Phasen → 1 (alles gilt als „vor dem Buchungsschritt" = Template A)
     *
     * @param list<array{order:int, completion_type:?string, completion_config:?array, is_active:bool}> $phases
     */
    public static function bookingOrder(array $phases): int
    {
        $active = array_values(array_filter($phases, fn (array $p) => ($p['is_active'] ?? true) === true));
        usort($active, fn (array $a, array $b) => ($a['order'] ?? 0) <=> ($b['order'] ?? 0));

        foreach ($active as $p) {
            if (($p['completion_type'] ?? null) === 'booking') {
                return (int) $p['order'];
            }
        }
        foreach ($active as $p) {
            if ((($p['completion_config'] ?? [])['send_booking_notification_on_completion'] ?? false) === true) {
                return (int) $p['order'] + 1;
            }
        }
        if ($active === []) {
            return 1;
        }

        return (int) end($active)['order'] + 1;
    }

    /**
     * @param array{
     *   phase_order:?int, booking_order:int, has_phone:bool, has_active_booking:bool,
     *   on_hr_desk:bool, last_campaign_at:?string, now:string,
     *   cancelled_bookings:list<array{cancelled_by:?string, cancelled_at:?string}>,
     *   waitlist:?array{enrolled_at:?string, notified_at:?string}
     * } $in
     * @return array{template:string, selectable:bool, checked:bool, badges:list<string>}
     */
    public static function classify(array $in): array
    {
        $order = (int) ($in['phase_order'] ?? 0);
        $bookingOrder = (int) $in['booking_order'];
        $badges = [];
        $checked = true;
        $selectable = true;

        if ($order < $bookingOrder) {
            $template = self::TEMPLATE_FORM;
            $badges[] = 'Bewerbung unvollständig';
        } else {
            $template = self::TEMPLATE_BOOKING;
            $storno = self::juengsterStorno($in['cancelled_bookings'] ?? []);
            if ($order === $bookingOrder + 1 && $storno !== null) {
                $badges[] = 'Storniert am ' . self::datum($storno['cancelled_at'])
                    . ' (' . self::akteur($storno['cancelled_by']) . ')';
            } elseif ($order >= $bookingOrder + 2) {
                // Zwei Phasen hinter dem Buchungsschritt (MGL: P4) — Daten
                // komplett, Buchung weg. Zu 73 % selbst storniert (Analyse
                // 28.08.), deshalb sichtbar, aber nicht vorausgewaehlt.
                $checked = false;
                if ($storno === null) {
                    $badges[] = 'Termin storniert';
                } elseif ($storno['cancelled_by'] === 'applicant') {
                    $badges[] = 'Termin selbst storniert am ' . self::datum($storno['cancelled_at']);
                } else {
                    $badges[] = 'HR-Storno am ' . self::datum($storno['cancelled_at']);
                }
            }
        }

        // Ueberlagerungen — Reihenfolge ist die Anzeige-Reihenfolge.
        if (($in['has_phone'] ?? false) !== true) {
            $selectable = false;
            $checked = false;
            $badges[] = 'kein Telefon';
        }
        if (($in['has_active_booking'] ?? false) === true) {
            $selectable = false;
            $checked = false;
            $badges[] = 'hat inzwischen gebucht';
        }
        if (($in['on_hr_desk'] ?? false) === true) {
            $checked = false;
            $badges[] = 'HR-Schreibtisch';
        }
        if (!empty($in['last_campaign_at'])) {
            $last = new \DateTimeImmutable($in['last_campaign_at']);
            $now = new \DateTimeImmutable($in['now']);
            if ($last > $now->modify('-' . self::RECENT_CAMPAIGN_DAYS . ' days')) {
                $checked = false;
            }
            $badges[] = 'angeschrieben am ' . self::datum($in['last_campaign_at']);
        }
        if (!empty($in['waitlist'])) {
            $text = 'Warteliste seit ' . self::datum($in['waitlist']['enrolled_at'] ?? null);
            if (!empty($in['waitlist']['notified_at'])) {
                $text .= ', benachrichtigt am ' . self::datum($in['waitlist']['notified_at']);

                // Vorfall 15.09.2026: 70 Leute bekamen um 18:59 die
                // Wartelisten-Nachricht „ein Termin ist frei geworden" und um
                // 19:08 die Kampagne „Termine stehen zur Auswahl bereit" —
                // zweimal dieselbe Aufforderung in neun Minuten.
                //
                // Deshalb NICHT WAEHLBAR, nicht bloss abgehakt: `checked`
                // allein wuerde nichts verhindern, weil campaignSelectAll()
                // (Statistics/Index:2249), selectedIds() und der Job selbst
                // gegen `selectable` pruefen — ein Klick auf „alle auswaehlen"
                // haette sie wieder mitgenommen. Gleiche Mechanik wie
                // has_active_booking: wer die Information schon hat, braucht
                // sie nicht zweimal. Einzelansprache aus der Konversation
                // heraus bleibt jederzeit moeglich.
                $notified = new \DateTimeImmutable($in['waitlist']['notified_at']);
                $now = new \DateTimeImmutable($in['now']);
                if ($notified > $now->modify('-' . self::RECENT_WAITLIST_NOTICE_DAYS . ' days')) {
                    $selectable = false;
                    $checked = false;
                }
            }
            $badges[] = $text;
        }

        // Sammelstelle: HART gesperrt. Wer im stillen Auffangbehaelter steht,
        // hat keinen Bearbeitungsschritt, auf den sich eine Kampagnen-Nachricht
        // beziehen koennte — der richtige Griff ist umschluesseln, nicht
        // anschreiben. Nicht bloss `checked = false`: campaignSelectAll(),
        // selectedIds() und der Job pruefen gegen `selectable`, ein Klick auf
        // „alle auswaehlen" haette sie sonst wieder mitgenommen.
        //
        // Live belegt (22.09.2026): #2906 bekam am 15.09. `statistik_p1` — acht
        // Tage NACH der Bremse an Phase 45. Die bremst nur den Auto-Piloten,
        // der Sammelversand fragt sie nicht.
        if (($in['sammelstelle'] ?? false) === true) {
            $selectable = false;
            $checked = false;
            $badges[] = 'Sammelstelle — erst auf eine Stelle umschlüsseln';
        }

        // Stille Phase: weicher. Eine Phase kann aus vielen Gruenden still sein
        // (Vertragsversand, Teamleiter-Einzelfall) — da kann ein Mensch einen
        // Grund haben, den wir nicht kennen. Er soll ihn nur bewusst fassen.
        if (($in['stille_phase'] ?? false) === true) {
            $checked = false;
            $badges[] = 'Phase ohne automatischen Versand';
        }

        // Fertiggemeldet: ebenfalls weich. Fuer den Auto-Piloten sind diese
        // Bewerbungen unsichtbar (er nimmt nur auto_pilot_completed_at IS NULL),
        // fuer den Sammelversand waren sie es nie — #2906 und #2929 galten seit
        // dem 19.08. als abgeschlossen und bekamen trotzdem Post.
        if (!empty($in['abgeschlossen_am'])) {
            $checked = false;
            $badges[] = 'abgeschlossen am ' . self::datum($in['abgeschlossen_am']);
        }

        return [
            'template' => $template,
            'selectable' => $selectable,
            'checked' => $checked,
            'badges' => $badges,
        ];
    }

    /**
     * Kampagne „Schulung voll" (05.10.2026): Anlass ist ein ausgebuchter
     * Termin, Ziel sind die Bewerber seiner Ausschreibung ohne Termin. Der
     * Kunde will dort nur Leute erreichen, die Phase 1 hinter sich haben —
     * eine Terminauswahl-Nachricht an jemanden, dessen Bewerbung noch
     * unvollstaendig ist, fuehrt auf eine Seite, die er noch gar nicht
     * nutzen kann. Template-A-Zeilen bleiben deshalb SICHTBAR (HR sieht,
     * warum jemand fehlt), sind aber nicht waehlbar — gleiche Mechanik wie
     * „kein Telefon": campaignSelectAll(), selectedIds() und der Job pruefen
     * gegen `selectable`, ein blosses `checked = false` haette „alle
     * auswaehlen" wieder mitgenommen. Das Badge „Bewerbung unvollstaendig"
     * traegt die Zeile schon aus classify().
     *
     * Ueberlagerung NACH classify() statt eines weiteren Eingabe-Flags: der
     * Loader (NewDatesCampaignRecipients::load) und der Job bleiben
     * unveraendert, beide Aufrufer legen diese Regel bei Bedarf darueber.
     *
     * @param array<int, array{template:string, selectable:bool, checked:bool, badges:list<string>}> $rows
     * @return array<int, array{template:string, selectable:bool, checked:bool, badges:list<string>}>
     */
    public static function nurBuchungsphase(array $rows): array
    {
        foreach ($rows as $id => $row) {
            if (($row['template'] ?? '') === self::TEMPLATE_FORM) {
                $rows[$id]['selectable'] = false;
                $rows[$id]['checked'] = false;
            }
        }

        return $rows;
    }

    /**
     * Eine Nummer, eine Nachricht: dieselbe Person kann zwei Bewerbungen haben
     * (Vorfall 30.08.2026), und der Wunschort-Filter holt beide in dieselbe
     * Liste. Waehlbar bleibt EINE waehlbare Zeile je Nummer, „Termine ansehen“
     * vor „Angaben ergaenzen“, sonst die erste. Nach dem Filtern anwenden.
     *
     * @param array<int, array<string, mixed>> $rows
     * @return array<int, array<string, mixed>>
     */
    public static function eineNachrichtJeNummer(array $rows): array
    {
        $bleibt = [];
        foreach ($rows as $id => $row) {
            $nummer = preg_replace('/\D+/', '', (string) ($row['phone'] ?? ''));
            if ($nummer === '' || ($row['selectable'] ?? false) !== true) {
                continue;
            }
            $weicht = null;
            if (!isset($bleibt[$nummer])) {
                $bleibt[$nummer] = $id;
            } elseif ($row['template'] === self::TEMPLATE_BOOKING && $rows[$bleibt[$nummer]]['template'] === self::TEMPLATE_FORM) {
                $weicht = $bleibt[$nummer];
                $bleibt[$nummer] = $id;
            } else {
                $weicht = $id;
            }
            if ($weicht !== null) {
                $rows[$weicht]['selectable'] = false;
                $rows[$weicht]['checked'] = false;
                $rows[$weicht]['badges'][] = 'gleiche Nummer wie andere Bewerbung';
            }
        }

        return $rows;
    }

    /**
     * Schnitt aus Client-Auswahl, Kohorte und waehlbaren Zeilen. Der Client
     * darf nur ankreuzen, was das Modal zeigt UND was waehlbar ist — alles
     * andere wird still verworfen (Muster resolveIdsFromClient: Eingabe von
     * draussen heisst leere Menge, nicht Fehler).
     *
     * @param array<int|string,bool> $selection
     * @param list<int> $drillIds
     * @param list<int> $selectableIds
     * @return list<int>
     */
    public static function selectedIds(array $selection, array $drillIds, array $selectableIds): array
    {
        $allowed = array_intersect(array_map('intval', $drillIds), array_map('intval', $selectableIds));
        $out = [];
        foreach ($selection as $id => $on) {
            if ($on === true && in_array((int) $id, $allowed, true)) {
                $out[] = (int) $id;
            }
        }
        sort($out);

        return array_values(array_unique($out));
    }

    /**
     * A/B-Aufteilung der gewaehlten IDs nach Template — fuer die Button-Sperre
     * und den Zaehler im Statistik-Modal. IDs, die in $rows nicht vorkommen
     * (z. B. inzwischen aus der Kohorte gefallen), werden ignoriert — dieselbe
     * fail-closed-Regel wie selectedIds().
     *
     * @param array<int, array{template:string}> $rows applicant_id => Zeile (mind. 'template')
     * @param list<int> $selectedIds
     * @return array{A:int, B:int, total:int}
     */
    public static function countsByTemplate(array $rows, array $selectedIds): array
    {
        $a = 0;
        $b = 0;
        foreach ($selectedIds as $id) {
            if (!array_key_exists($id, $rows)) {
                continue;
            }
            if (($rows[$id]['template'] ?? '') === self::TEMPLATE_FORM) {
                $a++;
            } else {
                $b++;
            }
        }

        return ['A' => $a, 'B' => $b, 'total' => $a + $b];
    }

    /** @param list<array{cancelled_by:?string, cancelled_at:?string}> $stornos */
    private static function juengsterStorno(array $stornos): ?array
    {
        $best = null;
        foreach ($stornos as $s) {
            if ($best === null || (string) ($s['cancelled_at'] ?? '') > (string) ($best['cancelled_at'] ?? '')) {
                $best = $s;
            }
        }

        return $best;
    }

    private static function akteur(?string $cancelledBy): string
    {
        return match ($cancelledBy) {
            'applicant' => 'Bewerber',
            'hr' => 'HR',
            'system' => 'System',
            default => 'unbekannt',
        };
    }

    private static function datum(?string $ymdHis): string
    {
        if ($ymdHis === null || $ymdHis === '') {
            return '–';
        }

        return (new \DateTimeImmutable($ymdHis))->format('d.m.Y');
    }
}
