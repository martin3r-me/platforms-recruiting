<?php

namespace Platform\Recruiting\Http\Controllers;

use Illuminate\Http\Response;
use Illuminate\Routing\Controller;
use Platform\Recruiting\Livewire\Public\EmployeeAssignments;
use Platform\Recruiting\Models\RecEmployee;
use Platform\Recruiting\Services\Zas\Dispo\DispoIdentityResolver;
use Platform\Recruiting\Services\Zas\Dispo\EinsatzKalender;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * Kalender-Datei zu einem Einsatz (Sebastian 10.12.2026) — token-only wie die Einsatz-Seite und ihr
 * Anhang-Download. Geliefert wird NUR, was die Seite dieser Person gerade zeigt
 * (EmployeeAssignments::sichtbareEinsaetze): keine fremden, abgesagten, vergangenen oder noch nicht
 * versendeten Einsaetze. Portalsperre -> 403, sonst unbekannt -> 404.
 */
class EinsatzKalenderController extends Controller
{
    public function __invoke(string $token, int $eventId): Response
    {
        $employee = RecEmployee::query()->where('portal_token', $token)->first();
        if ($employee === null) {
            throw new NotFoundHttpException();
        }
        $ids = app(DispoIdentityResolver::class)->groupFor((int) $employee->id);
        if (RecEmployee::query()->whereIn('id', $ids)->whereNotNull('portal_locked_at')->exists()) {
            throw new HttpException(403);
        }

        $einsaetze = EmployeeAssignments::sichtbareEinsaetze($ids, now())
            ->filter(fn ($a) => (int) $a->rec_dispo_event_id === $eventId && $a->event !== null)
            ->values();
        if ($einsaetze->isEmpty()) {
            throw new NotFoundHttpException();
        }
        $event = $einsaetze->first()->event;

        $ics = EinsatzKalender::ics(
            [
                'name' => $event->name ?? $event->einsatz_ref,
                'adresse' => $event->venue_text,
                'zusatz_ort' => $event->ort,
                'vorlauf_minuten' => (int) ($event->vorlauf_minuten ?? 0),
            ],
            $einsaetze->map(fn ($a) => [
                'assignment_id' => (int) $a->id,
                'datum' => $a->datum->format('Y-m-d'),
                'von' => $a->von,
                'bis' => $a->bis,
                'taetigkeit' => $a->taetigkeit,
            ])->all(),
            now()
        );

        return new Response($ics, 200, [
            'Content-Type' => 'text/calendar; charset=utf-8',
            'Content-Disposition' => 'inline; filename="einsatz.ics"',
            'Cache-Control' => 'private, no-store',
            'X-Robots-Tag' => 'noindex, nofollow',
        ]);
    }
}
