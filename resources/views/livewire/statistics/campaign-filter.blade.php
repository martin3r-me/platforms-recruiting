{{-- Filter im Kampagnen-Fenster (Clara, 17.12.2026). Alle wirken zusammen;
     gesendet wird nur an Personen, die sichtbar UND angehakt sind. --}}
@php
    $feld = 'mt-0.5 w-full rounded border border-[var(--ui-border)] bg-[var(--ui-surface)] px-2 py-1 text-xs text-[color:var(--ui-secondary)]';
@endphp
<div class="mb-3 rounded-lg border border-[var(--ui-border)]/60 px-3 py-2 text-xs text-[color:var(--ui-muted)]">
    <div class="grid grid-cols-2 gap-2 md:grid-cols-3">
        @if (!$campaignNurBuchung)
            <label>Nachricht
                <select class="{{ $feld }}" wire:model.live="campaignFilter.nachricht">
                    <option value="">beide</option>
                    <option value="A">nur „{{ $labelAngaben }}“</option>
                    <option value="B">nur „{{ $labelTermine }}“</option>
                </select>
            </label>
        @endif
        <label>Beworben von
            <input type="date" class="{{ $feld }}" wire:model.live.debounce.500ms="campaignFilter.von" />
        </label>
        <label>bis
            <input type="date" class="{{ $feld }}" wire:model.live.debounce.500ms="campaignFilter.bis" />
        </label>
        <label title="{{ $campaignNurBuchung ? '' : 'Findet auch Bewerber, die über die Anzeige einer anderen Filiale kamen. ' }}Ohne Angabe im Formular zählt der Ort der Stelle.">Wunschort ⓘ
            <select class="{{ $feld }}" wire:model.live="campaignFilter.wunschort">
                <option value="">{{ $campaignNurBuchung ? 'alle' : 'wie Kachel' }}</option>
                @foreach ($campaignFilterOptionen['wunschorte'] as $wert => $text)
                    <option value="{{ $wert }}">{{ $text }}</option>
                @endforeach
            </select>
        </label>
        <label title="Angabe aus dem Bewerbungsformular. Wer mehrere angekreuzt hat, erscheint bei jeder davon.">Tätigkeit ⓘ
            <select class="{{ $feld }}" wire:model.live="campaignFilter.taetigkeit">
                <option value="">alle</option>
                @foreach ($campaignFilterOptionen['taetigkeiten'] as $wert => $text)
                    <option value="{{ $wert }}">{{ $text }}</option>
                @endforeach
                <option value="{{ \Platform\Recruiting\Support\CampaignFilter::OHNE_ANGABE }}">keine Angabe</option>
            </select>
        </label>
        <label title="Zählt Nachrichten aus diesem Fenster, nicht die automatischen Erinnerungen.">Schon angeschrieben ⓘ
            <select class="{{ $feld }}" wire:model.live="campaignFilter.kontakt">
                <option value="">egal</option>
                <option value="{{ \Platform\Recruiting\Support\CampaignFilter::KONTAKT_NIE }}">noch nie</option>
                @foreach (\Platform\Recruiting\Support\CampaignFilter::KONTAKT_TAGE as $tage)
                    <option value="{{ $tage }}">nicht in den letzten {{ $tage }} Tagen</option>
                @endforeach
            </select>
        </label>
    </div>
    <div class="mt-2 flex flex-wrap items-center gap-x-4 gap-y-1">
        <label class="flex items-center gap-1.5">
            <input type="checkbox" class="h-4 w-4 rounded border-[var(--ui-border)]" wire:model.live="campaignFilter.warteliste" />
            steht auf der Warteliste
        </label>
        <label class="flex items-center gap-1.5" title="Blendet Personen aus, die „{{ $labelTermine }}“ bekämen, aber keinen freien Termin finden.">
            <input type="checkbox" class="h-4 w-4 rounded border-[var(--ui-border)]" wire:model.live="campaignFilter.freier_termin" />
            nur mit freiem Termin ⓘ
        </label>
        @if ($campaignFilterAktiv)
            <button type="button" class="underline" wire:click="resetCampaignFilter">Filter zurücksetzen</button>
        @endif
    </div>
</div>
