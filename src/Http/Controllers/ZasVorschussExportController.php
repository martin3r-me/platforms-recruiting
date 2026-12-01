<?php

namespace Platform\Recruiting\Http\Controllers;

use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Platform\Recruiting\Services\Zas\Dispo\ZasDispoBookingExport;
use Platform\Recruiting\Services\Zas\ZasCsvBuilder;
use Platform\Recruiting\Services\Zas\ZasVorschussExport;
use Symfony\Component\HttpFoundation\Response;

/**
 * ZAS-Abruf: bezahlte Vorschüsse als Zusatzlohn „Vorschuss“ (Olaf 01.12.2026), `PNr;Datum;Betrag`.
 * Jede Zahlung genau einmal — der Abruf beansprucht die Zeilen VOR dem Ausliefern.
 *
 * ?dry_run   Datei liefern, nichts markieren (auch ohne Wert; nur 0/false/no/off/nein heisst scharf)
 */
class ZasVorschussExportController extends Controller
{
    public function __construct(
        protected ZasVorschussExport $export,
        protected ZasCsvBuilder $csvBuilder,
    ) {}

    public function __invoke(Request $request): Response
    {
        $dryRun = ZasDispoBookingExport::dryRun($request->query());
        $zeilen = $this->export->ermitteln();
        if (!$dryRun) {
            $zeilen = $this->export->beanspruchen($zeilen);
        }

        return response($this->export->csv($zeilen, $this->csvBuilder), 200)
            ->header('Content-Type', 'text/csv; charset=utf-8')
            ->header('Content-Disposition', 'attachment; filename="rheingedeck-vorschuss.csv"')
            ->header('Cache-Control', 'no-store')
            ->header('X-Records-Count', (string) count($zeilen))
            ->header('X-Dry-Run', $dryRun ? '1' : '0');
    }
}
