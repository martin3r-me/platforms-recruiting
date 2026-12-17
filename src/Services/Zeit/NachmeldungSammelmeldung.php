<?php

namespace Platform\Recruiting\Services\Zeit;

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Log;
use Platform\Recruiting\Models\RecDispoAssignment;
use Platform\Recruiting\Models\RecDispoEvent;
use Platform\Recruiting\Models\RecDispoFilialeSettings;
use Platform\Recruiting\Models\RecZeitNachmeldung;
use Platform\Recruiting\Services\Vorschuss\SicherheitsMail;

/**
 * Sammelmeldung „nachgemeldete Zeiten warten auf Freigabe“ (Markus 16.12.2026).
 *
 * Markus: der Projektleiter soll eine Meldung bekommen, aber „müssen wir irgendwie bündeln“. Deshalb
 * keine Nachricht je Nachmeldung, sondern einmal am Morgen EINE Mail je Filiale an die dort hinterlegte
 * Adresse (Dispo-Einstellungen → Filial-Konfiguration). Jede Nachmeldung wird einmal genannt; bleibt
 * sie drei Tage offen, noch einmal unter „Noch offen“, danach nicht mehr — der gelbe Hinweis an der
 * Veranstaltung bleibt.
 *
 * In der Mail stehen Veranstaltung, Anzahl und Link — keine Namen von Mitarbeitern.
 * Filiale ohne Adresse: keine Mail; die Nachmeldung bleibt ungemeldet und kommt nach, sobald eine
 * Adresse eingetragen ist. Der Stempel wird erst gesetzt, wenn die Mail wirklich uebergeben wurde.
 */
class NachmeldungSammelmeldung
{
    public const ERNEUT_NACH_TAGEN = 3;

    public const TAG = 'zeit-nachmeldungen';

    public function __construct(private ZeitNachmelden $nachmelden, private SicherheitsMail $mail)
    {
    }

    /**
     * @param list<array{projekt:string, name:string, datum:string, anzahl:int, url:string}> $neu
     * @param list<array{projekt:string, name:string, datum:string, anzahl:int, url:string}> $nochOffen
     * @return array{betreff:string, text:string}
     */
    public static function text(array $neu, array $nochOffen): array
    {
        $n = array_sum(array_column($neu, 'anzahl')) + array_sum(array_column($nochOffen, 'anzahl'));
        $betreff = $n === 1 ? '1 nachgemeldete Zeit wartet auf Freigabe' : $n . ' nachgemeldete Zeiten warten auf Freigabe';

        $zeile = static function (array $v): string {
            $kopf = trim(trim((string) $v['projekt']) . ' ' . trim((string) $v['name']));
            if (trim((string) $v['datum']) !== '') {
                $kopf .= ($kopf === '' ? '' : ', ') . trim((string) $v['datum']);
            }
            $anzahl = (int) $v['anzahl'] === 1 ? '1 Zeit' : (int) $v['anzahl'] . ' Zeiten';

            return ($kopf === '' ? '' : $kopf . ': ') . $anzahl . (trim((string) $v['url']) !== '' ? ' – ' . trim((string) $v['url']) : '');
        };

        $text = "Hallo,\n\nMitarbeiter haben das Auschecken vergessen und ihr Ende im Portal nachgemeldet:\n\n";
        foreach ($neu as $v) {
            $text .= $zeile($v) . "\n";
        }
        if ($nochOffen !== []) {
            $text .= ($neu === [] ? '' : "\n") . "Noch offen:\n";
            foreach ($nochOffen as $v) {
                $text .= $zeile($v) . "\n";
            }
        }
        $text .= "\nBitte die Veranstaltung öffnen: In der Spalte „Stempel“ steht „Ende gemeldet“. Dort übernehmen oder selbst ein Gehen eintragen.\n"
            . "Die Veranstaltung lässt sich erst abschließen, wenn diese Zeiten freigegeben sind.\n";

        return ['betreff' => $betreff, 'text' => $text];
    }

    /**
     * Ein Durchgang fuer ein Team. Wirft nie.
     *
     * @return array<int, int> Filial-Nr → Anzahl der in diesem Lauf gemeldeten Nachmeldungen
     */
    public function lauf(int $teamId, \DateTimeInterface $jetzt): array
    {
        if ($teamId <= 0 || !$this->nachmelden->aktiv()) {
            return [];
        }
        $jetzt = CarbonImmutable::instance($jetzt);
        $jetztDb = $jetzt->setTimezone(date_default_timezone_get())->format('Y-m-d H:i:s');
        // Nach Kalendertagen (Ortszeit): der Lauf startet nie auf die Sekunde gleich.
        $heute = ZeitAnzeige::ortszeit($jetzt)->startOfDay();

        try {
            $offene = RecZeitNachmeldung::query()
                ->where('team_id', $teamId)
                ->whereNull('entscheidung')
                ->where(fn ($q) => $q->whereNull('gemeldet_tagesmeldung_at')->orWhereNull('erneut_gemeldet_at'))
                ->orderBy('id')
                ->get();
            if ($offene->isEmpty()) {
                return [];
            }
            // Nur, was der Projektleiter auch sieht (wie ZeitNachmelden::fuerEvent): der Zeiteintrag ist noch ohne
            // Gehen und gehoert der Person, die aktuell an seiner Zeile haengt.
            $eintraege = \Platform\Recruiting\Zeit\ZeitEintrag::query()
                ->whereIn('id', $offene->pluck('zeit_eintrag_id')->unique()->all())
                ->whereNotNull('kommen_at')->whereNull('gehen_at')
                ->get(['id', 'person_id', 'bezug_id'])->keyBy('id');
            $personen = RecDispoAssignment::query()
                ->whereIn('id', $eintraege->pluck('bezug_id')->unique()->all())
                ->get(['id', 'rec_employee_id', 'rec_dispo_event_id'])->keyBy('id');
            $events = RecDispoEvent::query()
                ->whereIn('id', $personen->pluck('rec_dispo_event_id')->filter()->unique()->all())
                ->get()->keyBy('id');
            $adressen = RecDispoFilialeSettings::query()->where('team_id', $teamId)->get()->keyBy('filial_nr');
        } catch (\Throwable $e) {
            self::warnung('recruiting.zeit_nachmeldungen.abfrage', ['fehler' => $e->getMessage()]);

            return [];
        }

        // Filiale → ['neu' => [eventId => [ids]], 'offen' => [eventId => [ids]]]
        $jeFiliale = [];
        foreach ($offene as $n) {
            $e = $eintraege->get((int) $n->zeit_eintrag_id);
            $a = $e === null ? null : $personen->get((int) $e->bezug_id);
            if ($a === null || (int) $a->rec_employee_id !== (int) $e->person_id) {
                continue;
            }
            $event = $events->get((int) $a->rec_dispo_event_id);
            if ($event === null || $event->filial_nr === null) {
                continue;
            }
            if ($n->gemeldet_tagesmeldung_at === null) {
                $art = 'neu';
            } elseif ($n->erneut_gemeldet_at === null && ZeitAnzeige::ortszeit($n->gemeldet_tagesmeldung_at)->startOfDay()->addDays(self::ERNEUT_NACH_TAGEN)->lte($heute)) {
                $art = 'offen';
            } else {
                continue;
            }
            $jeFiliale[(int) $event->filial_nr][$art][(int) $event->id][] = (int) $n->id;
        }

        $aus = [];
        foreach ($jeFiliale as $filialNr => $arten) {
            try {
                $an = trim((string) $adressen->get($filialNr)?->getAttribute('zeit_meldung_email'));
                if ($an === '') {
                    continue;
                }
                $liste = fn (string $art): array => array_values(array_map(fn (int $eventId, array $ids) => [
                    'projekt' => (string) $events[$eventId]->einsatz_ref,
                    'name' => (string) $events[$eventId]->name,
                    'datum' => $events[$eventId]->starts_on?->format('d.m.Y') ?? '',
                    'anzahl' => count($ids),
                    'url' => $this->url($eventId),
                ], array_keys($arten[$art] ?? []), $arten[$art] ?? []));
                $mail = self::text($liste('neu'), $liste('offen'));

                if ($this->mail->senden($teamId, [$an], $mail['betreff'], $mail['text'], self::TAG) < 1) {
                    continue;
                }
                $neu = array_merge(...array_values($arten['neu'] ?? [[]]));
                $offen = array_merge(...array_values($arten['offen'] ?? [[]]));
                if ($neu !== []) {
                    RecZeitNachmeldung::query()->whereIn('id', $neu)->update(['gemeldet_tagesmeldung_at' => $jetztDb]);
                }
                if ($offen !== []) {
                    RecZeitNachmeldung::query()->whereIn('id', $offen)->update(['erneut_gemeldet_at' => $jetztDb]);
                }
                $aus[$filialNr] = count($neu) + count($offen);
            } catch (\Throwable $e) {
                self::warnung('recruiting.zeit_nachmeldungen.filiale', ['filial_nr' => $filialNr, 'fehler' => $e->getMessage()]);
            }
        }
        ksort($aus);

        return $aus;
    }

    /** Link zur Veranstaltungsseite; leer, wenn er sich nicht bilden laesst (die Mail geht trotzdem). */
    protected function url(int $eventId): string
    {
        try {
            return (string) route('recruiting.dispo.events.show', ['eventId' => $eventId]);
        } catch (\Throwable) {
            return '';
        }
    }

    private static function warnung(string $ereignis, array $daten): void
    {
        try {
            Log::warning($ereignis, $daten);
        } catch (\Throwable) {
        }
    }
}
