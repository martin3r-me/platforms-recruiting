<?php

namespace Platform\Recruiting\Livewire\InterviewSchedule;

use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Platform\Recruiting\Models\RecInterview;
use Platform\Recruiting\Models\RecInterviewType;
use Platform\Recruiting\Observers\RecInterviewWaitlistObserver;
use Platform\Recruiting\Support\SlotPlaner;

/**
 * „Mehrere Termine“ — ein Zeitfenster, viele Einzeltermine (Messe, 17.12.2026).
 *
 * Nutzt fuer alles, was fuer ALLE Slots gilt (Titel, Stelle, Ort, Erinnerung,
 * Gespraechsfuehrer), dieselben Eigenschaften wie der einzelne Termin. Was
 * entsteht, sind normale RecInterview-Zeilen: Buchung, Erinnerung, Statistik und
 * Nachbereitung wissen nichts von Slots.
 */
trait WithSlotAnlage
{
    public bool $showSlotModal = false;
    public array $slotTage = [''];
    public $slotVon = '10:00';
    public $slotBis = '16:00';
    public $slotDauer = 30;
    public $slotPause = 0;
    public $slotPlaetze = 1;

    /** Nur Abweichungen vom Vorschlag: Slot-Schluessel → gewaehlt? */
    public array $slotWahl = [];

    public function openSlotModal(): void
    {
        $this->resetForm();
        $this->resetErrorBag();
        $this->reset(['slotTage', 'slotVon', 'slotBis', 'slotDauer', 'slotPause', 'slotPlaetze', 'slotWahl']);
        $this->interview_type_id = (string) (RecInterviewType::where('team_id', auth()->user()->currentTeam->id)
            ->where('is_active', true)
            ->where('als_zeitslots', true)
            ->orderBy('sort_order')
            ->value('id') ?? '');
        $this->showSlotModal = true;
    }

    public function closeSlotModal(): void
    {
        $this->showSlotModal = false;
    }

    public function slotTagHinzufuegen(): void
    {
        if (count($this->slotTage) < 31) {
            $this->slotTage[] = '';
        }
    }

    public function slotTagEntfernen(int $index): void
    {
        unset($this->slotTage[$index]);
        $this->slotTage = array_values($this->slotTage) ?: [''];
    }

    /**
     * Vorschlag plus eigene Wahl. Gibt es zu der Zeit an dieser Stelle schon
     * einen Termin, ist der Slot abgewaehlt — antippen nimmt ihn trotzdem (zwei
     * Gespraechsfuehrer parallel kommen vor).
     *
     * @return list<array{key:string, start:\Illuminate\Support\Carbon, ende:\Illuminate\Support\Carbon, belegt:bool, vorbei:bool, gewaehlt:bool}>
     */
    public function slotPlan(): array
    {
        $tage = array_filter(array_map('strval', $this->slotTage), fn ($t) => preg_match('/^\d{4}-\d{2}-\d{2}$/', $t));
        $vorhanden = $tage === [] ? [] : RecInterview::where('team_id', auth()->user()->currentTeam->id)
            ->where('rec_position_id', $this->rec_position_id ?: null)
            ->where('is_active', true)
            ->where('status', '!=', 'cancelled')
            ->whereBetween('starts_at', [min($tage) . ' 00:00:00', max($tage) . ' 23:59:59'])
            ->get(['id', 'starts_at', 'ends_at'])
            ->map(fn ($i) => ['start' => $i->starts_at, 'ende' => $i->ends_at])
            ->all();

        $plan = SlotPlaner::plan($tage, (string) $this->slotVon, (string) $this->slotBis, (int) $this->slotDauer, (int) $this->slotPause, $vorhanden, now());

        return array_map(
            fn ($s) => $s + ['gewaehlt' => !$s['vorbei'] && ($this->slotWahl[$s['key']] ?? !$s['belegt'])],
            $plan
        );
    }

    public function slotUmschalten(string $key): void
    {
        foreach ($this->slotPlan() as $slot) {
            if ($slot['key'] !== $key || $slot['vorbei']) {
                continue;
            }
            $neu = !$slot['gewaehlt'];
            // Zurueck auf den Vorschlag = keine eigene Wahl mehr. Bliebe hier ein
            // „ja“ stehen, wuerde der Slot auch dann angelegt, wenn inzwischen
            // jemand anderes die Zeit belegt hat.
            if ($neu === !$slot['belegt']) {
                unset($this->slotWahl[$key]);
            } else {
                $this->slotWahl[$key] = $neu;
            }
        }
    }

    public function saveSlots(): void
    {
        if (!$this->showSlotModal) {
            return; // zweiter Klick auf den schon erledigten Knopf
        }

        $this->validate(
            Arr::except($this->rules(), ['starts_at', 'ends_at', 'min_participants', 'max_participants', 'status', 'is_active', 'title', 'rec_position_id']) + [
                'title' => 'required|string|max:255',
                'rec_position_id' => array_merge(['required'], array_slice($this->rules()['rec_position_id'], 1)),
                'slotVon' => 'required|date_format:H:i',
                'slotBis' => 'required|date_format:H:i|after:slotVon',
                'slotDauer' => 'required|integer|min:5|max:480',
                'slotPause' => 'required|integer|min:0|max:240',
                'slotPlaetze' => 'required|integer|min:1|max:500',
            ],
            [
                'title.required' => 'Bitte einen Titel eintragen, den sieht der Bewerber.',
                'rec_position_id.required' => 'Bitte die Stelle wählen, sonst sieht kein Bewerber die Termine.',
                'slotBis.after' => 'Das Ende muss nach dem Beginn liegen.',
            ],
        );

        $gewaehlt = array_values(array_filter($this->slotPlan(), fn ($s) => $s['gewaehlt']));
        if ($gewaehlt === []) {
            $this->addError('slotTage', 'Es ist keine Zeit ausgewählt. Bitte Tag und Zeitfenster prüfen.');
            return;
        }

        $gemeinsam = [
            'title' => $this->title,
            'description' => $this->description ?: null,
            'interview_type_id' => $this->interview_type_id ?: null,
            'rec_position_id' => (int) $this->rec_position_id,
            'rec_posting_id' => $this->rec_posting_id !== '' ? (int) $this->rec_posting_id : null,
            'location' => $this->location ?: null,
            'max_participants' => (int) $this->slotPlaetze,
            'status' => 'planned',
            'language' => $this->language,
            'is_active' => true,
            'reminder_wa_template_id' => $this->reminder_wa_template_id ?: null,
            'reminder_hours_before' => $this->reminder_hours_before ?: null,
            'reminder_wa_template_variables' => $this->reminder_wa_template_id ? array_filter($this->reminder_wa_template_variables) : null,
            'team_id' => auth()->user()->currentTeam->id,
            'created_by_user_id' => auth()->id(),
        ];

        RecInterviewWaitlistObserver::gebuendelt(fn () => DB::transaction(function () use ($gewaehlt, $gemeinsam) {
            foreach ($gewaehlt as $slot) {
                $termin = RecInterview::create($gemeinsam + ['starts_at' => $slot['start'], 'ends_at' => $slot['ende']]);
                $termin->interviewers()->sync($this->selectedInterviewers);
            }
        }));

        $anzahl = count($gewaehlt);
        session()->flash('success', $anzahl === 1 ? '1 Termin angelegt!' : "{$anzahl} Termine angelegt!");
        $this->showSlotModal = false;
        $this->resetForm();
    }
}
