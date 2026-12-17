<?php

namespace Platform\Recruiting\Support;

use Illuminate\Support\Carbon;

/** Teilt ein Zeitfenster an einem oder mehreren Tagen in gleich lange Termine auf. Ohne Datenbank. */
final class SlotPlaner
{
    /** Obergrenze je Durchgang — eine „3“ statt „30“ Minuten darf keine Tausend Termine ergeben. */
    public const MAX = 200;

    /**
     * Unfertige oder unsinnige Eingaben ergeben eine leere Liste: die Vorschau
     * rechnet bei jedem Tastendruck mit.
     *
     * @param list<string> $tage  Y-m-d
     * @param list<array{start: Carbon, ende: ?Carbon}> $vorhanden
     * @return list<array{key: string, start: Carbon, ende: Carbon, belegt: bool, vorbei: bool}>
     */
    public static function plan(array $tage, string $von, string $bis, int $dauer, int $pause, array $vorhanden, Carbon $jetzt): array
    {
        $uhrzeit = '/^([01]\d|2[0-3]):[0-5]\d$/';
        if ($dauer < 1 || $pause < 0 || !preg_match($uhrzeit, $von) || !preg_match($uhrzeit, $bis)) {
            return [];
        }

        $tage = array_unique(array_filter($tage, fn ($t) => preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', (string) $t, $m)
            && checkdate((int) $m[2], (int) $m[3], (int) $m[1])));
        sort($tage);

        $plan = [];
        foreach ($tage as $tag) {
            $start = Carbon::parse("{$tag} {$von}");
            $schluss = Carbon::parse("{$tag} {$bis}");
            while (($ende = $start->copy()->addMinutes($dauer))->lte($schluss)) {
                if (count($plan) >= self::MAX) {
                    return $plan;
                }
                $plan[] = [
                    'key' => $start->format('Y-m-d H:i'),
                    'start' => $start,
                    'ende' => $ende,
                    'belegt' => self::ueberschneidet($start, $ende, $vorhanden),
                    'vorbei' => $start->lte($jetzt),
                ];
                $start = $ende->copy()->addMinutes($pause);
            }
        }

        return $plan;
    }

    private static function ueberschneidet(Carbon $start, Carbon $ende, array $vorhanden): bool
    {
        foreach ($vorhanden as $v) {
            $vEnde = $v['ende'] ?? $v['start']->copy()->addMinute();
            if ($v['start']->lt($ende) && $vEnde->gt($start)) {
                return true;
            }
        }

        return false;
    }
}
