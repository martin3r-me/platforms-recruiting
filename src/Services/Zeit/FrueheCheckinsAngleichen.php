<?php

namespace Platform\Recruiting\Services\Zeit;

use Carbon\CarbonImmutable;
use Platform\Recruiting\Zeit\Stempeluhr;
use Platform\Recruiting\Zeit\ZeitAkteur;
use Platform\Recruiting\Zeit\ZeitBezug;
use Platform\Recruiting\Zeit\ZeitEintrag;
use Platform\Recruiting\Zeit\ZeitRegeln;
use Platform\Recruiting\Zeit\ZeitVerlauf;

/**
 * Bestand angleichen (Markus 20.12.2026, „Ja bitte auf den Schichtbeginn ziehen“): Check-ins eines Tages, die
 * vor dem geplanten Schichtbeginn gespeichert sind, auf den Schichtbeginn setzen. Neue Stempel macht das die
 * Regel selbst (ZeitRegeln::kommenGespeichert) — das hier ist nur fuer Zeiten von vorher.
 *
 * Geschrieben wird ueber die Stempeluhr als Korrektur: alt, neu, „System“ und der Grund stehen im Verlauf.
 * Nicht angefasst und genannt werden: von Hand gesetzte Zeiten (jemand hat bewusst vorgezogen), gesperrte
 * („erledigt“), schon an ZAS uebergebene, ein Ende vor dem Schichtbeginn und ein Schichtbeginn ausserhalb der
 * Rundung (die Korrektur wuerde ihn runden).
 */
final class FrueheCheckinsAngleichen
{
    public const GRUND = 'Check-in vor Schichtbeginn zählt ab Schichtbeginn (Markus 20.12.2026)';

    public function __construct(private Stempeluhr $uhr, private ZeitRegeln $regeln)
    {
    }

    /**
     * @return array{
     *   geaendert: list<array{eintrag:int,einbuchung:int,akte:int,alt:string,neu:string}>,
     *   uebersprungen: list<array{eintrag:int,einbuchung:int,akte:int,grund:string}>
     * }
     */
    public function laufe(string $tag, ?int $teamId, bool $schreiben): array
    {
        $d = \DateTimeImmutable::createFromFormat('!Y-m-d', $tag);
        if ($d === false || $d->format('Y-m-d') !== $tag) {
            throw new \InvalidArgumentException('Tag als JJJJ-MM-TT erwartet.');
        }

        $geaendert = [];
        $uebersprungen = [];
        $akteur = new ZeitAkteur('system', null, 'System');

        $eintraege = ZeitEintrag::query()
            // whereDate: die Spalte ist ein Datum, SQLite (Tests) speichert sie mit Uhrzeit.
            ->whereDate('tag', $tag)
            ->where('person_typ', DispoZeitBezug::PERSON_TYP)
            ->where('bezug_typ', DispoZeitBezug::BEZUG_TYP)
            ->whereNotNull('kommen_at')
            ->whereNotNull('soll_von_at')
            ->when($teamId !== null, fn ($q) => $q->where('team_id', $teamId))
            ->orderBy('id')
            ->get();

        foreach ($eintraege as $e) {
            if (!$e->kommen_at->lt($e->soll_von_at)) {
                continue;
            }
            $kopf = ['eintrag' => (int) $e->id, 'einbuchung' => (int) $e->bezug_id, 'akte' => (int) $e->person_id];
            $grund = $this->hindernis($e);
            if ($grund !== null) {
                $uebersprungen[] = $kopf + ['grund' => $grund];
                continue;
            }

            $zeile = $kopf + ['alt' => ZeitAnzeige::uhrzeit($e->kommen_at), 'neu' => ZeitAnzeige::uhrzeit($e->soll_von_at)];
            if (!$schreiben) {
                $geaendert[] = $zeile;
                continue;
            }

            $bezug = new ZeitBezug(
                (string) $e->person_typ,
                (int) $e->person_id,
                (string) $e->bezug_typ,
                (int) $e->bezug_id,
                $tag,
                CarbonImmutable::instance($e->soll_von_at),
                $e->soll_bis_at === null ? null : CarbonImmutable::instance($e->soll_bis_at),
                $e->team_id === null ? null : (int) $e->team_id,
            );
            $status = $this->uhr->korrigieren($bezug, $akteur, ['kommen_at' => $e->soll_von_at], self::GRUND);
            if ($status === 'ok') {
                $geaendert[] = $zeile;
            } elseif ($status !== 'unveraendert') {
                // Zwischen Lesen und Schreiben geaendert (gesperrt, Ende gesetzt): nichts geschrieben.
                $uebersprungen[] = $kopf + ['grund' => $status === 'gesperrt' ? 'gesperrt' : 'ende_vor_beginn'];
            }
        }

        return ['geaendert' => $geaendert, 'uebersprungen' => $uebersprungen];
    }

    private function hindernis(ZeitEintrag $e): ?string
    {
        if ($e->istGesperrt()) {
            return 'gesperrt';
        }
        if ($e->getAttribute('zas_exported_at') !== null) {
            return 'an_zas';
        }
        // Nur ein Stempel wird angeglichen. Steht zuletzt eine Korrektur am Kommen (oder gar kein Verlauf),
        // hat jemand die Zeit von Hand gesetzt — die bleibt.
        $letzte = ZeitVerlauf::query()
            ->where('rec_zeit_eintrag_id', $e->getKey())
            ->where('feld', 'kommen_at')
            ->orderByDesc('id')
            ->first();
        if ($letzte === null || !in_array($letzte->art, [Stempeluhr::ART_SELBST, Stempeluhr::ART_STELLVERTRETEND], true)) {
            return 'von_hand';
        }
        if ($e->gehen_at !== null && $e->gehen_at->lt($e->soll_von_at)) {
            return 'ende_vor_beginn';
        }
        if ($this->regeln->runde($e->soll_von_at)->getTimestamp() !== $e->soll_von_at->getTimestamp()) {
            return 'beginn_krumm';
        }

        return null;
    }
}
