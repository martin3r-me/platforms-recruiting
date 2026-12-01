<?php

namespace Platform\Recruiting\Services\Zas;

use Illuminate\Support\Facades\Log;
use Platform\Recruiting\Models\RecEmployee;
use Platform\Recruiting\Models\RecVorschuss;
use Platform\Recruiting\Services\Zeit\Waesche\WaescheRechner;
use Platform\Recruiting\Services\Zeit\ZeitAnzeige;
use Platform\Recruiting\Support\ZasPersonnelNumber;

/**
 * Vorschüsse an ZAS (Olaf 01.12.2026: „Auch Zusatzlohn: Vorschuss“; Format von uns: `PNr;Datum;Betrag`).
 * ZAS zieht jede Zeile als Zusatzlohn „Vorschuss“ vom Lohn ab.
 *
 *  - Nur BEZAHLTE Vorschüsse (die SEPA-Datei ist bei der Bank, Markus hat „bezahlt“ gesetzt). Freigegebene
 *    in einer noch offenen Datei können verworfen werden — die abzuziehen hieße, Geld abzuziehen, das nie floss.
 *  - Jede Zahlung genau einmal (Marker `zas_exported_at`, beanspruchen vor dem Ausliefern wie bei den Buchungen).
 *  - Datum = der Tag der Anforderung (Ortszeit). Er liegt im Monat, gegen den der Vorschuss im HCM zählt
 *    (`monat`) — so rechnen ZAS und HCM denselben Monat. Bis zum Stichtag (5. des Folgemonats) zählt ein
 *    Vorschuss noch für den Vormonat (VorschussRechner::monat); dann steht der letzte Tag dieses Monats da.
 *  - Betrag in Euro mit Komma (150,00), immer positiv; ZAS bucht ihn als Abzug.
 *  - Ohne gültige Personalnummer (RG/MA) bleibt die Zeile liegen und kommt, sobald die Nummer da ist.
 *    Testpersonen nie.
 */
class ZasVorschussExport
{
    public const COLUMNS = ['PNr', 'Datum', 'Betrag'];

    /**
     * @return list<array{id:int, PNr:string, Datum:string, Betrag:string}>
     */
    public function ermitteln(): array
    {
        $teamId = (int) (config('recruiting.zas.inbound_team_id') ?: 0);
        $vorschuesse = RecVorschuss::query()
            ->where('status', RecVorschuss::BEZAHLT)
            ->whereNull('zas_exported_at')
            ->when($teamId > 0, fn ($q) => $q->where(fn ($t) => $t->whereNull('team_id')->orWhere('team_id', $teamId)))
            ->orderBy('id')
            ->get();
        if ($vorschuesse->isEmpty()) {
            return [];
        }
        $ma = RecEmployee::query()->whereIn('id', $vorschuesse->pluck('rec_employee_id')->unique()->values()->all())
            ->get(['id', 'personnel_number', 'is_test'])->keyBy('id');

        $zeilen = [];
        foreach ($vorschuesse as $v) {
            $e = $ma->get((int) $v->rec_employee_id);
            $pnr = trim((string) ($e?->personnel_number ?? ''));
            if ($e === null || (bool) $e->is_test || !ZasPersonnelNumber::hasPrefix($pnr)) {
                continue;
            }
            $cent = (int) ($v->betrag_cent ?? 0);
            if ($cent <= 0) {
                continue;
            }
            $zeilen[] = [
                'id'     => (int) $v->id,
                'PNr'    => $pnr,
                'Datum'  => self::datum($v),
                'Betrag' => WaescheRechner::euro($cent),
            ];
        }

        return $zeilen;
    }

    /**
     * Beanspruchen vor dem Ausliefern: bedingter UPDATE je Zeile, nur Zeilen, die DIESER Abruf markiert hat.
     *
     * @param list<array<string, mixed>> $zeilen
     * @return list<array<string, mixed>>
     */
    public function beanspruchen(array $zeilen): array
    {
        $jetzt = now();
        $geliefert = [];
        foreach ($zeilen as $z) {
            $n = RecVorschuss::query()->whereKey((int) $z['id'])
                ->where('status', RecVorschuss::BEZAHLT)->whereNull('zas_exported_at')
                ->update(['zas_exported_at' => $jetzt]);
            if ($n === 1) {
                $geliefert[] = $z;
            }
        }
        if ($geliefert !== []) {
            Log::info('ZAS Vorschuss: Vorschüsse übergeben', ['anzahl' => count($geliefert), 'ids' => array_column($geliefert, 'id')]);
        }

        return $geliefert;
    }

    /** @param list<array<string, mixed>> $zeilen */
    public function csv(array $zeilen, ZasCsvBuilder $builder): string
    {
        return $builder->build($zeilen, self::COLUMNS);
    }

    private static function datum(RecVorschuss $v): string
    {
        $tag = ZeitAnzeige::ortszeit($v->created_at);
        $monat = (string) $v->monat;
        if ($tag !== null && $tag->format('Y-m') === $monat) {
            return $tag->format('d.m.Y');
        }
        // Vor dem Stichtag (bis 5. des Folgemonats) angefordert, zählt für den Vormonat → dessen letzter Tag.
        if (preg_match('/^\d{4}-\d{2}$/', $monat)) {
            return \Carbon\CarbonImmutable::parse($monat . '-01')->endOfMonth()->format('d.m.Y');
        }

        return $tag?->format('d.m.Y') ?? '';
    }
}
