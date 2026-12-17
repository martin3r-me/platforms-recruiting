<?php

namespace Platform\Recruiting\Services;

use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Platform\Core\Models\CoreExtraFieldDefinition;
use Platform\Core\Models\CoreExtraFieldValue;
use Platform\Recruiting\Models\RecApplicant;
use Platform\Recruiting\Models\RecPosting;

/**
 * Zusatzfragen je Ausschreibung (Markus/Clara 17.12.2026).
 *
 * Gespeichert als normale Extra-Felder mit context_type = RecPosting — damit
 * laufen Formular, Akte und Vollstaendigkeits-Pruefung ohne Core-Aenderung. Der
 * Bewerber erbt sie ueber RecApplicant::extraFieldParents().
 *
 * PFLICHT heisst: Pflicht im ERSTEN Schritt (options.required_in_phase_orders),
 * nicht is_required. Sonst wuerde eine nachtraeglich angelegte Frage Bewerber
 * wieder unvollstaendig machen, die laengst in einem spaeteren Schritt sind.
 */
class PostingQuestions
{
    /**
     * Namens-Vorsatz gegen Zusammenstoesse mit Feldern der Stelle: bei gleichem
     * Namen gewinnt das Phasen-Feld, die Frage waere unsichtbar.
     */
    private const VORSATZ = 'zf_';

    /** Hinter allen Feldern der Stelle (deren order beginnt je Phase bei 1). */
    private const ORDER_AB = 1000;

    public const TYPEN = [
        'number' => 'Zahl',
        'ja_nein' => 'Ja / Nein',
        'select' => 'Auswahl',
        'text' => 'Kurzer Text',
        'textarea' => 'Langer Text',
    ];

    /** @var array<int, Collection<int, CoreExtraFieldDefinition>> Team-ID → Fragen */
    private array $gelesen = [];

    /** @return array<string, array{titel:string, fragen:list<array{label:string, typ:string, nur_bei_ja?:bool, hat_folgefrage?:bool}>}> */
    public static function vorlagen(): array
    {
        return [
            'tage_tagsueber' => [
                'titel' => 'Tage tagsüber',
                'fragen' => [['label' => 'An wie vielen Tagen kannst du tagsüber arbeiten?', 'typ' => 'number']],
            ],
            'messeerfahrung' => [
                'titel' => 'Messeerfahrung',
                'fragen' => [
                    ['label' => 'Hast du schon auf Messen gearbeitet?', 'typ' => 'ja_nein', 'hat_folgefrage' => true],
                    ['label' => 'Wo und als was hast du auf Messen gearbeitet?', 'typ' => 'textarea', 'nur_bei_ja' => true],
                ],
            ],
            'minijob' => [
                'titel' => 'Anderer Minijob',
                'fragen' => [['label' => 'Hast du zurzeit einen anderen Minijob?', 'typ' => 'ja_nein']],
            ],
        ];
    }

    /** @return Collection<int, CoreExtraFieldDefinition> */
    public function fuer(RecPosting $posting): Collection
    {
        return $this->abfrage($posting)->orderBy('order')->orderBy('id')->get();
    }

    /**
     * Was DIESER Bewerber gefragt wird bzw. schon beantwortet hat:
     *  - alle Fragen seiner Ausschreibungen, deren Stelle den Schalter an hat
     *  - dazu beantwortete Fragen anderer Ausschreibungen (Stelle oder
     *    Ausschreibung gewechselt, Schalter aus) — eine Antwort darf nie aus der
     *    Akte verschwinden.
     * Gleiche Frage in zwei Ausschreibungen: einmal, die beantwortete gewinnt.
     *
     * @return Collection<int, CoreExtraFieldDefinition>
     */
    public function fuerBewerber(RecApplicant $applicant): Collection
    {
        $alle = $this->alleImTeam((int) $applicant->team_id);
        if ($alle->isEmpty()) {
            return collect(); // der Normalfall: kein Aufwand je Bewerber
        }

        $werte = $applicant->relationLoaded('extraFieldValues')
            ? $applicant->extraFieldValues->whereNotNull('value')
            : $applicant->extraFieldValues()->whereNotNull('value');
        $beantwortet = $werte->pluck('definition_id')->map(fn ($id) => (int) $id);
        $postingIds = $this->fragendeAusschreibungen($applicant);

        return $alle
            ->filter(fn ($d) => in_array((int) $d->context_id, $postingIds, true) || $beantwortet->contains((int) $d->id))
            ->sortBy(fn ($d) => $beantwortet->contains((int) $d->id) ? 0 : 1)
            ->unique('name')
            ->sortBy('order')
            ->values();
    }

    /**
     * Alle Zusatzfragen des Teams, je Request einmal gelesen (der Dienst ist im
     * ServiceProvider als scoped gebunden). Listen mit hunderten Bewerbern zahlen
     * so eine Abfrage statt einer je Person.
     *
     * @return Collection<int, CoreExtraFieldDefinition>
     */
    private function alleImTeam(int $teamId): Collection
    {
        return $this->gelesen[$teamId] ??= CoreExtraFieldDefinition::query()
            ->forTeam($teamId)
            ->where('context_type', RecPosting::class)
            ->orderBy('order')
            ->orderBy('id')
            ->get();
    }

    /**
     * Ausschreibungen des Bewerbers, deren Stelle Zusatzfragen erlaubt. Der
     * Schalter wird am Modell gelesen, nicht per SQL-Bedingung: fehlt die Spalte
     * zwischen Deploy und migrate noch, heisst das „aus“ statt 500.
     *
     * @return list<int>
     */
    public function fragendeAusschreibungen(RecApplicant $applicant): array
    {
        $postings = $applicant->relationLoaded('postings')
            ? $applicant->postings->loadMissing('position')
            : $applicant->postings()->with('position')->get();

        return $postings
            ->filter(fn (RecPosting $p) => (bool) $p->position?->zusatzfragen_aktiv)
            ->pluck('id')
            ->map(fn ($id) => (int) $id)
            ->values()
            ->all();
    }

    /** @param list<string> $auswahl */
    public function anlegen(RecPosting $posting, string $label, string $typ, array $auswahl, bool $pflicht, ?int $userId = null): CoreExtraFieldDefinition
    {
        return $this->speichere($posting, $label, $typ, $auswahl, $pflicht, $this->freierName($posting, $label), null, $userId);
    }

    /** @return int Zahl der neu angelegten Fragen (schon vorhandene bleiben unberuehrt) */
    public function vorlageUebernehmen(RecPosting $posting, string $key, ?int $userId = null): int
    {
        $vorhanden = $this->fuer($posting)->pluck('name')->all();
        $neu = 0;
        $ausgang = null;

        foreach (self::vorlagen()[$key]['fragen'] ?? [] as $frage) {
            $name = $this->name($frage['label']);
            $ausgang ??= $name;
            if (in_array($name, $vorhanden, true)) {
                continue;
            }
            $bedingung = ($frage['nur_bei_ja'] ?? false) ? $this->nurBeiJa($ausgang) : null;
            $neueFrage = $this->speichere($posting, $frage['label'], $frage['typ'], [], true, $name, $bedingung, $userId);
            if ($frage['hat_folgefrage'] ?? false) {
                // Das Formular blendet Beantwortetes aus und kennt den Wert dann
                // nicht mehr: steht „Ja“ schon in der Akte, hielte es die Folgefrage
                // fuer versteckt und verwuerfe die Antwort. Deshalb bleibt die
                // Ausgangsfrage im ersten Schritt sichtbar.
                $neueFrage->update(['options' => ['always_show_in_form' => true] + $neueFrage->options]);
            }
            $neu++;
        }

        return $neu;
    }

    /** @return int Zahl der uebernommenen Fragen; gleichnamige am Ziel bleiben, wie sie sind */
    public function uebernehmen(RecPosting $von, RecPosting $nach, ?int $userId = null): int
    {
        $vorhanden = $this->fuer($nach)->pluck('name')->all();
        $order = $this->naechsteOrder($nach);
        $neu = 0;

        foreach ($this->fuer($von) as $frage) {
            if (in_array($frage->name, $vorhanden, true)) {
                continue;
            }
            CoreExtraFieldDefinition::create([
                'team_id' => $nach->team_id,
                'created_by_user_id' => $userId,
                'context_type' => RecPosting::class,
                'context_id' => $nach->id,
                'name' => $frage->name,
                'label' => $frage->label,
                'type' => $frage->type,
                'is_required' => false,
                'options' => $frage->options,
                'visibility_config' => $frage->visibility_config,
                'order' => $order++,
            ]);
            $neu++;
        }

        $this->gelesen = [];

        return $neu;
    }

    public function aendern(RecPosting $posting, int $id, string $label, bool $pflicht): void
    {
        $frage = $this->abfrage($posting)->find($id);
        if (!$frage) {
            return;
        }
        // Der Name bleibt: an ihm haengen Folgefrage und „schon uebernommen“.
        $frage->update(['label' => $this->label($label), 'options' => $this->optionen($frage->options['choices'] ?? null, $pflicht, $frage->options ?? [])]);
        $this->gelesen = [];
    }

    /** Loescht auch die gegebenen Antworten (FK-Cascade) — die Oberflaeche nennt vorher die Zahl. */
    public function loeschen(RecPosting $posting, int $id): void
    {
        $frage = $this->abfrage($posting)->find($id);
        if (!$frage) {
            return;
        }

        DB::transaction(function () use ($posting, $frage) {
            foreach ($this->fuer($posting) as $andere) {
                if (($andere->visibility_config['groups'][0]['conditions'][0]['field'] ?? null) === $frage->name) {
                    $andere->update(['visibility_config' => null]);
                }
            }
            $frage->delete();
        });
        $this->gelesen = [];
    }

    public static function istPflicht(CoreExtraFieldDefinition $frage): bool
    {
        return in_array(1, $frage->options['required_in_phase_orders'] ?? [], true);
    }

    public static function typName(CoreExtraFieldDefinition $frage): string
    {
        $jaNein = $frage->type === 'select' && ($frage->options['choices'] ?? []) === ['Ja', 'Nein'];

        return self::TYPEN[$jaNein ? 'ja_nein' : $frage->type] ?? $frage->type;
    }

    /** @return array<int, int> Frage-ID → Zahl der Antworten */
    public function antworten(RecPosting $posting): array
    {
        return CoreExtraFieldValue::query()
            ->whereIn('definition_id', $this->abfrage($posting)->select('id'))
            ->whereNotNull('value')
            ->groupBy('definition_id')
            ->selectRaw('definition_id, COUNT(*) as anzahl')
            ->pluck('anzahl', 'definition_id')
            ->map(fn ($n) => (int) $n)
            ->all();
    }

    private function abfrage(RecPosting $posting)
    {
        return CoreExtraFieldDefinition::query()
            ->forTeam($posting->team_id)
            ->where('context_type', RecPosting::class)
            ->where('context_id', $posting->id);
    }

    private function speichere(RecPosting $posting, string $label, string $typ, array $auswahl, bool $pflicht, string $name, ?array $bedingung, ?int $userId): CoreExtraFieldDefinition
    {
        $choices = match ($typ) {
            'ja_nein' => ['Ja', 'Nein'],
            'select' => array_values($auswahl),
            default => null,
        };

        $this->gelesen = [];

        return CoreExtraFieldDefinition::create([
            'team_id' => $posting->team_id,
            'created_by_user_id' => $userId,
            'context_type' => RecPosting::class,
            'context_id' => $posting->id,
            'name' => $name,
            'label' => $this->label($label),
            'type' => $typ === 'ja_nein' ? 'select' : $typ,
            'is_required' => false,
            'options' => $this->optionen($choices, $pflicht),
            'visibility_config' => $bedingung,
            'order' => $this->naechsteOrder($posting),
        ]);
    }

    private function optionen(?array $choices, bool $pflicht, array $bisher = []): ?array
    {
        $optionen = $bisher;
        unset($optionen['choices'], $optionen['required_in_phase_orders']);
        if ($choices !== null) {
            $optionen['choices'] = $choices;
        }
        if ($pflicht) {
            $optionen['required_in_phase_orders'] = [1];
        }

        return $optionen ?: null;
    }

    private function naechsteOrder(RecPosting $posting): int
    {
        return max(self::ORDER_AB, (int) $this->abfrage($posting)->max('order')) + 1;
    }

    private function label(string $label): string
    {
        return Str::limit(trim($label), 250, '');
    }

    private function name(string $label): string
    {
        // name ist string(64); Platz fuer Vorsatz und „_2“ lassen.
        return self::VORSATZ . (trim(Str::limit(Str::slug($label, '_', 'de'), 50, ''), '_') ?: 'frage');
    }

    private function freierName(RecPosting $posting, string $label): string
    {
        $basis = $name = $this->name($label);
        $vergeben = $this->fuer($posting)->pluck('name')->all();
        for ($i = 2; in_array($name, $vergeben, true); $i++) {
            $name = $basis . '_' . $i;
        }

        return $name;
    }

    private function nurBeiJa(string $feld): array
    {
        return [
            'enabled' => true,
            'logic' => 'AND',
            'groups' => [[
                'id' => 'group_ja',
                'logic' => 'AND',
                'conditions' => [['id' => 'cond_ja', 'field' => $feld, 'operator' => 'equals', 'value' => 'Ja']],
            ]],
        ];
    }
}
