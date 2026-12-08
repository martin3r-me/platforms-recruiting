<?php

namespace Platform\Recruiting\Services\Zas\Dispo;

use Platform\Recruiting\Models\RecEmployee;

/**
 * ZWEITE Tuer vom Dispo-Code zum Recruiting-Personal (neben
 * DispoEmployeeDirectory, Entkopplungs-Leitplanke 3): liefert Kontaktdaten
 * fuer den Bestaetigungs-Versand. Beim Staffing-Auszug wird diese Klasse
 * gegen den dortigen Personen-Adapter getauscht.
 */
class DispoEmployeeGateway
{
    /** @return array<int, array{name: string, first_name: string, phone: ?string, portal_token: string, personnel_number: string, company: string}> */
    /**
     * MA-Ids zu einem Suchbegriff (Vor-/Nachname oder Personalnummer) —
     * Grundlage der Kommunikations-Suche (Befund 07.09., Oliver Gruenewald:
     * die Liste laedt nur die 200 neuesten Threads, die Suche muss deshalb
     * VOR dem Limit in der Datenbank ansetzen).
     *
     * @return list<int>
     */
    public function searchIds(string $term): array
    {
        $term = trim($term);
        if ($term === '') {
            return [];
        }
        $teamId = (int) (config('recruiting.zas.inbound_team_id') ?: auth()->user()?->currentTeam?->id);

        return RecEmployee::query()
            ->when($teamId > 0, fn ($q) => $q->where('team_id', $teamId))
            ->where('is_active', true)
            ->where(fn ($q) => $q
                ->where('first_name', 'like', '%' . $term . '%')
                ->orWhere('last_name', 'like', '%' . $term . '%')
                ->orWhere('personnel_number', 'like', '%' . $term . '%'))
            ->limit(50)
            ->pluck('id')
            ->map(fn ($v) => (int) $v)
            ->all();
    }

    public function contacts(array $employeeIds): array
    {
        if ($employeeIds === []) {
            return [];
        }

        return RecEmployee::query()
            ->whereIn('id', $employeeIds)
            ->get(['id', 'first_name', 'last_name', 'phone', 'portal_token', 'personnel_number', 'company'])
            ->mapWithKeys(fn ($e) => [(int) $e->id => [
                'name'              => trim($e->first_name . ' ' . $e->last_name),
                'first_name'        => trim((string) $e->first_name),
                'last_name'         => trim((string) $e->last_name),
                // Sendewege bekommen IMMER E.164 (Befund 01.09.: nationale ZAS-Formate
                // -> Meta 131026); unparsebare Rohnummer geht unveraendert raus und
                // faellt als failed auf (nicht schlechter als vorher).
                'phone'             => ($e->phone !== null && trim($e->phone) !== '')
                    ? (\Platform\Recruiting\Support\PhoneE164::normalize($e->phone) ?? trim($e->phone))
                    : null,
                'portal_token'      => (string) $e->portal_token,
                'personnel_number'  => (string) ($e->personnel_number ?? ''),
                'company'           => (string) ($e->company ?? ''),
            ]])
            ->all();
    }

    /** @return array<int, ?string> employee_id => phone */
    public function phones(array $employeeIds): array
    {
        return array_map(fn ($c) => $c['phone'], $this->contacts($employeeIds));
    }

    /**
     * Qualifikations-Werte je MA + Label-Map (Lookup 'qualifikation') — fuer den
     * Crew-Info-Filter der VA-Seite (Kunde 03.09.). Werte sind die stabilen
     * Lookup-values; Anzeige uebersetzt via labels.
     *
     * @param list<int> $employeeIds
     * @return array{byEmployee: array<int, list<string>>, labels: array<string, string>}
     */
    public function qualifications(array $employeeIds): array
    {
        if ($employeeIds === []) {
            return ['byEmployee' => [], 'labels' => []];
        }

        $lookupId = \Illuminate\Support\Facades\DB::table('core_lookups')->where('name', 'qualifikation')->value('id');
        $labels = $lookupId
            ? \Illuminate\Support\Facades\DB::table('core_lookup_values')->where('lookup_id', $lookupId)->pluck('label', 'value')->map(fn ($v) => (string) $v)->all()
            : [];

        $byEmployee = [];
        foreach (RecEmployee::query()->with('hrData')->whereIn('id', $employeeIds)->get() as $e) {
            $quals = $e->hrData?->qualifications;
            if (is_string($quals)) {
                $decoded = json_decode($quals, true);
                $quals = is_array($decoded) ? $decoded : [];
            }
            $byEmployee[(int) $e->id] = array_values(array_map('strval', is_array($quals) ? $quals : []));
        }

        return ['byEmployee' => $byEmployee, 'labels' => $labels];
    }

    /**
     * Personal-Kaertchen fuer das Crew-Modal der VA-Seite (Kunde 02.09.):
     * abgespeckte Sicht statt Link in die volle MA-Akte. Liefert je id Name,
     * PNr, die fuenf Termin-Bewertungen EINZELN (Fallback: star_rating-Zeile),
     * die Taetigkeiten aus ZAS (`dispo_taetigkeiten`, Klarnamen) plus deren
     * Stand und die Selfie-URL
     * (Thumbnail-Variante bevorzugt, Muster InterviewBookings::selfies()).
     *
     * @param list<int> $employeeIds
     * qualifications_synced_at ist ROH ('Y-m-d H:i:s', sortierbar), nicht in Anzeigeform.
     *
     * @return array<int, array{name:string, personnel_number:string, ratings:array<string,int>, qualifications:list<string>, qualifications_synced_at:?string, selfie_url:?string, selfie_full_url:?string}>
     */
    public function profileCards(array $employeeIds): array
    {
        if ($employeeIds === []) {
            return [];
        }

        $employees = RecEmployee::query()->with('hrData')->whereIn('id', $employeeIds)->get();

        // Selfies: ContextFiles + Thumbnail-Variante in zwei Queries fuer alle ids.
        $fileIds = $employees->pluck('selfie_file_id')->filter()->map(fn ($v) => (int) $v)->unique()->values()->all();
        $files = $fileIds === [] ? collect() : \Platform\Core\Models\ContextFile::whereIn('id', $fileIds)->get()->keyBy('id');
        $variants = $fileIds === [] ? collect() : \Platform\Core\Models\ContextFileVariant::whereIn('context_file_id', $fileIds)
            ->where('variant_type', 'like', 'thumbnail_%')
            ->orderBy('id')
            ->get()
            ->groupBy('context_file_id')
            ->map(fn ($group) => $group->firstWhere('variant_type', 'thumbnail_4_3') ?? $group->first());

        $cards = [];
        foreach ($employees as $e) {
            $hr = $e->hrData;

            // TERMIN-Bewertung (Kunde 02.09.): die fuenf Kriterien EINZELN —
            // kein Gesamtschnitt. Altbestand ohne Termin-Bewertung zeigt
            // ersatzweise star_rating als eigene Zeile.
            $ratings = [];
            if ($hr !== null) {
                foreach ([
                    'Erscheinungsbild & Hygiene'        => $hr->rating_erscheinungsbild,
                    'Fachliche Grundkompetenz'          => $hr->rating_fachkompetenz,
                    'Auffassungsgabe & Lernbereitschaft' => $hr->rating_auffassungsgabe,
                    'Auftreten & Kommunikation'         => $hr->rating_auftreten,
                    'Teamintegration & Verhalten'       => $hr->rating_teamintegration,
                ] as $label => $value) {
                    if ($value !== null && (int) $value >= 1 && (int) $value <= 5) {
                        $ratings[$label] = (int) $value;
                    }
                }
                if ($ratings === [] && $hr->star_rating !== null && (int) $hr->star_rating >= 1 && (int) $hr->star_rating <= 5) {
                    $ratings['Sternebewertung (Altbestand)'] = (int) $hr->star_rating;
                }
            }

            // Taetigkeiten aus ZAS ({Dispo5}), NICHT das handgepflegte Feld
            // 'qualifications' — jenes ist praktisch leer und speist nur noch
            // den Filter im Info-Versand (siehe qualifications() darueber).
            // Hier stehen Klarnamen, keine Lookup-Werte: die Uebersetzung ueber
            // core_lookup_values entfaellt ersatzlos.
            $quals = $hr?->dispo_taetigkeiten;
            if (is_string($quals)) {
                $decoded = json_decode($quals, true);
                $quals = is_array($decoded) ? $decoded : [];
            }
            $qualLabels = array_values(array_map('strval', is_array($quals) ? $quals : []));

            $selfieUrl = null;
            $selfieFullUrl = null;
            if ($e->selfie_file_id) {
                $file = $files->get((int) $e->selfie_file_id);
                if ($file && $file->isImage()) {
                    $selfieUrl = $variants->get((int) $e->selfie_file_id)?->url ?? $file->url;
                    // Original fuers Vergroessern (Teamleiter muss das Gesicht zuordnen koennen).
                    $selfieFullUrl = $file->url;
                }
            }

            $cards[(int) $e->id] = [
                'name'             => trim($e->first_name . ' ' . $e->last_name),
                'personnel_number' => (string) ($e->personnel_number ?? ''),
                'ratings'          => $ratings,
                'qualifications'   => $qualLabels,
                // Roh und sortierbar. crewCard() muss ueber die Gruppe den
                // juengsten Stand bestimmen; 'd.m. H:i' sortiert sich als
                // String falsch (09.11. < 10.10.).
                'qualifications_synced_at' => $hr?->dispo_taetigkeiten_synced_at?->format('Y-m-d H:i:s'),
                'selfie_url'       => $selfieUrl,
                'selfie_full_url'  => $selfieFullUrl,
            ];
        }

        return $cards;
    }

    /**
     * Sperrt das MA-Portal (Eskalations-Stufe 3: 16-Uhr-Rausnahme). Idempotent —
     * ein bereits gesperrter MA wird NICHT ueberschrieben (Grund/Zeitpunkt der
     * ERSTEN Sperre bleiben erhalten). Kein Employee zu einer ID -> no-op fuer
     * diese ID. Nimmt eine einzelne id ODER mehrere (Dispo-Identitaetsgruppe,
     * damit z. B. RG- und MA-Datensatz derselben Person gemeinsam gesperrt werden).
     *
     * @param int|list<int> $employeeIds
     */
    /**
     * Hebt Dispo-Sperren auf — GRUPPENWEIT aufrufen (alle Datensaetze der
     * Person, Woettki-Lehre 04.09.). Fremde Sperren (Grund nicht 'Dispo…')
     * bleiben bewusst stehen.
     */
    public function unlockPortal(int|array $employeeIds): void
    {
        foreach ((array) $employeeIds as $employeeId) {
            $employee = RecEmployee::find($employeeId);
            if ($employee === null || $employee->portal_locked_at === null) {
                continue;
            }
            if (!str_starts_with((string) $employee->portal_locked_reason, 'Dispo')) {
                continue;
            }

            $employee->portal_locked_at = null;
            $employee->portal_locked_reason = null;
            $employee->save();
        }
    }

    public function lockPortal(int|array $employeeIds, string $reason): void
    {
        foreach ((array) $employeeIds as $employeeId) {
            $employee = RecEmployee::find($employeeId);
            if ($employee === null || $employee->portal_locked_at !== null) {
                continue;
            }

            $employee->portal_locked_at = now();
            $employee->portal_locked_reason = $reason;
            $employee->save();
        }
    }

    /** @return array<int, ?string> employee_id => Roh-Telefonnummer (nur aktive MA mit Nummer) */
    public function phoneDirectory(): array
    {
        // Team-Anker wie Resolver/Settings — Cross-Tenant-Nummern duerfen weder matchen noch Ambiguitaet ausloesen.
        $teamId = (int) (config('recruiting.zas.inbound_team_id') ?: auth()->user()?->currentTeam?->id);

        return RecEmployee::query()
            ->when($teamId > 0, fn ($q) => $q->where('team_id', $teamId))
            ->where('is_active', true)
            ->whereNotNull('phone')
            ->where('phone', '!=', '')
            ->pluck('phone', 'id')
            ->map(fn ($p) => (string) $p)
            ->all();
    }
}
