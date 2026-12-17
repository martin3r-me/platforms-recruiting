<?php

namespace Platform\Recruiting\Livewire\Posting;

use Platform\Recruiting\Models\RecPosting;
use Platform\Recruiting\Services\PostingQuestions;

/**
 * Abschnitt „Zusatzfragen“ auf der Ausschreibungsseite. Speichert SOFORT, nicht
 * erst mit „Speichern“ — die Fragen sind eigene Datensaetze, kein Feld der
 * Ausschreibung. Jede Aktion prueft den Schalter der Stelle selbst: der
 * ausgeblendete Abschnitt allein haelt keinen direkten Livewire-Aufruf auf.
 */
trait WithPostingQuestions
{
    public string $frageLabel = '';
    public string $frageTyp = 'text';
    public string $frageAuswahl = '';
    public bool $fragePflicht = true;
    public string $frageQuelleId = '';
    public ?int $frageBearbeitenId = null;
    public string $frageBearbeitenLabel = '';

    public function zusatzfragenErlaubt(): bool
    {
        return (int) $this->posting->team_id === (int) auth()->user()->currentTeam->id
            && (bool) $this->posting->position?->zusatzfragen_aktiv;
    }

    public function frageHinzufuegen(): void
    {
        $this->resetErrorBag(['frageLabel', 'frageAuswahl']);
        if (!$this->zusatzfragenErlaubt() || !isset(PostingQuestions::TYPEN[$this->frageTyp])) {
            return;
        }
        if (trim($this->frageLabel) === '') {
            $this->addError('frageLabel', 'Bitte die Frage eintragen.');
            return;
        }

        $auswahl = array_values(array_unique(array_filter(
            array_map('trim', preg_split('/\R/u', $this->frageAuswahl) ?: []),
            fn ($a) => $a !== ''
        )));
        if ($this->frageTyp === 'select' && count($auswahl) < 2) {
            $this->addError('frageAuswahl', 'Bitte mindestens zwei Antworten eintragen, eine pro Zeile.');
            return;
        }
        // Der Core prueft die Auswahl mit „in:a,b,c“: ein Komma oder ein fuehrendes
        // Anfuehrungszeichen zerlegt die Antwort, und niemand koennte absenden.
        if ($this->frageTyp === 'select' && array_filter($auswahl, fn ($a) => str_contains($a, ',') || str_starts_with($a, '"')) !== []) {
            $this->addError('frageAuswahl', 'Bitte ohne Komma und ohne Anführungszeichen am Anfang, z. B. „Ja gerne“ statt „Ja, gerne“.');
            return;
        }

        $this->fragen()->anlegen($this->posting, $this->frageLabel, $this->frageTyp, $auswahl, $this->fragePflicht, auth()->id());
        $this->reset(['frageLabel', 'frageTyp', 'frageAuswahl', 'fragePflicht']);
    }

    public function frageVorlage(string $key): void
    {
        if ($this->zusatzfragenErlaubt()) {
            $this->fragen()->vorlageUebernehmen($this->posting, $key, auth()->id());
        }
    }

    public function fragenUebernehmen(): void
    {
        $id = (int) $this->frageQuelleId;
        if (!$this->zusatzfragenErlaubt() || !array_key_exists($id, $this->frageQuellen())) {
            return;
        }
        $this->fragen()->uebernehmen(RecPosting::findOrFail($id), $this->posting, auth()->id());
        $this->frageQuelleId = '';
    }

    /** @return array<int, string> andere Ausschreibungen des Teams, die Fragen haben — neueste zuerst */
    public function frageQuellen(): array
    {
        return RecPosting::forTeam($this->posting->team_id)
            ->whereKeyNot($this->posting->id)
            ->whereIn('id', \Platform\Core\Models\CoreExtraFieldDefinition::query()
                ->where('context_type', RecPosting::class)
                ->select('context_id'))
            ->orderByDesc('id')
            ->pluck('title', 'id')
            ->all();
    }

    public function fragePflichtUmschalten(int $id): void
    {
        $frage = $this->zusatzfragenErlaubt() ? $this->fragen()->fuer($this->posting)->firstWhere('id', $id) : null;
        if ($frage) {
            $this->fragen()->aendern($this->posting, $id, $frage->label, !PostingQuestions::istPflicht($frage));
        }
    }

    public function frageBearbeiten(int $id): void
    {
        $frage = $this->fragen()->fuer($this->posting)->firstWhere('id', $id);
        $this->frageBearbeitenId = $frage?->id;
        $this->frageBearbeitenLabel = (string) $frage?->label;
    }

    public function frageSpeichern(): void
    {
        $frage = $this->zusatzfragenErlaubt() ? $this->fragen()->fuer($this->posting)->firstWhere('id', $this->frageBearbeitenId) : null;
        if ($frage && trim($this->frageBearbeitenLabel) !== '') {
            $this->fragen()->aendern($this->posting, $frage->id, $this->frageBearbeitenLabel, PostingQuestions::istPflicht($frage));
        }
        $this->reset(['frageBearbeitenId', 'frageBearbeitenLabel']);
    }

    public function frageLoeschen(int $id): void
    {
        if ($this->zusatzfragenErlaubt()) {
            $this->fragen()->loeschen($this->posting, $id);
        }
    }

    private function fragen(): PostingQuestions
    {
        return app(PostingQuestions::class);
    }
}
