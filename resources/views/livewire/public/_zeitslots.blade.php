{{-- Einzelgespräche: erst Tag, dann Uhrzeit, dann bestätigen. Erwartet $slotGruppe aus InterviewBooking::slotGruppen(). --}}
@php
    $slotTage = $slotGruppe['tage'];
    $slotAktiverTag = $slotGruppe['aktiverTag'];
    $slotZeiten = $slotAktiverTag !== null ? $slotTage[$slotAktiverTag] : [];
    $slotGewaehlt = collect($slotZeiten)->firstWhere('id', $this->slotId);
    $slotKnopf = 'rounded-xl border px-4 py-3 text-sm font-semibold transition-colors ';
    $slotAn = 'border-blue-600 bg-blue-600 text-white';
    $slotAus = 'border-gray-200 bg-gray-50 text-gray-700 hover:border-blue-300 hover:bg-blue-50';
@endphp
<div class="applicant-card p-6" wire:key="slots-{{ $slotGruppe['key'] }}">
    <h3 class="text-lg font-bold text-gray-900">{{ $slotGruppe['titel'] }}</h3>
    @if($slotGruppe['art'] !== $slotGruppe['titel'])
        <p class="mt-1 text-sm text-gray-600">{{ $slotGruppe['art'] }}</p>
    @endif
    @if($slotGruppe['ort'] !== '')
        <p class="mt-1 text-sm text-gray-600">{{ $slotGruppe['ort'] }}</p>
    @endif
    @if($slotGruppe['beschreibung'] !== '')
        <p class="mt-3 text-sm text-gray-500">{{ $slotGruppe['beschreibung'] }}</p>
    @endif

    @if($this->slotVergeben === $slotGruppe['key'])
        <div role="alert" class="mt-4 rounded-xl border border-amber-200 bg-amber-50 px-4 py-3 text-sm text-amber-800">
            {{ $duzen ? 'Diese Uhrzeit wurde gerade vergeben. Bitte such dir eine andere aus.' : 'Diese Uhrzeit wurde gerade vergeben. Bitte wählen Sie eine andere.' }}
        </div>
    @endif

    @if($slotTage === [])
        <p class="mt-4 text-sm font-semibold text-gray-900">Alle Uhrzeiten sind vergeben.</p>
        @if($this->waitlistEnabled && $this->ortResolvable)
            @if($this->waitlistEntry && !$this->waitlistEntry->notified_at)
                <p class="mt-2 text-sm text-gray-600">{{ $duzen ? 'Du stehst auf der Warteliste. Wir melden uns per WhatsApp, sobald etwas frei wird.' : 'Sie stehen auf der Warteliste. Wir melden uns per WhatsApp, sobald etwas frei wird.' }}</p>
            @else
                @if($this->waitlistEntry)
                    <p class="mt-2 text-sm text-gray-600">{{ $duzen ? 'Der freie Platz ist leider schon wieder weg. Trag dich erneut ein, dann melden wir uns beim nächsten.' : 'Der freie Platz ist leider schon wieder weg. Tragen Sie sich erneut ein, dann melden wir uns beim nächsten.' }}</p>
                @endif
                <button type="button" wire:click="joinWaitlist" wire:loading.attr="disabled" class="applicant-btn-primary mt-4">
                    <span wire:loading.remove wire:target="joinWaitlist">Benachrichtigt mich, sobald etwas frei wird</span>
                    <span wire:loading wire:target="joinWaitlist">Wird eingetragen…</span>
                </button>
            @endif
        @endif
    @else
        <p class="mt-5 mb-2 text-sm font-semibold text-gray-900">1. {{ $duzen ? 'Wähle einen Tag' : 'Wählen Sie einen Tag' }}</p>
        <div class="flex flex-wrap gap-2">
            @foreach($slotTage as $tag => $zeiten)
                <button type="button" wire:key="tag-{{ $slotGruppe['key'] }}-{{ $tag }}" wire:click="tagWaehlen('{{ $slotGruppe['key'] }}', '{{ $tag }}')" aria-pressed="{{ $tag === $slotAktiverTag ? 'true' : 'false' }}" class="{{ $slotKnopf }}{{ $tag === $slotAktiverTag ? $slotAn : $slotAus }}">{{ $zeiten[0]->starts_at->translatedFormat('l, d.m.') }}</button>
            @endforeach
        </div>

        @if($slotZeiten !== [])
            <p class="mt-5 mb-2 text-sm font-semibold text-gray-900">2. {{ $duzen ? 'Wähle eine Uhrzeit' : 'Wählen Sie eine Uhrzeit' }}</p>
            <div class="grid grid-cols-3 gap-2 sm:grid-cols-4">
                @foreach($slotZeiten as $zeit)
                    <button type="button" wire:key="zeit-{{ $zeit->id }}" wire:click="slotWaehlen({{ $zeit->id }})" aria-pressed="{{ $slotGewaehlt?->id === $zeit->id ? 'true' : 'false' }}" class="{{ $slotKnopf }}{{ $slotGewaehlt?->id === $zeit->id ? $slotAn : $slotAus }}">{{ $zeit->starts_at->format('H:i') }}</button>
                @endforeach
            </div>
        @endif

        @if($slotGewaehlt)
            <div class="mt-5 rounded-xl border border-blue-200 bg-blue-50 p-4">
                <p class="text-sm text-blue-900">
                    {{ $slotGewaehlt->starts_at->translatedFormat('l, d.m.') }} um {{ $slotGewaehlt->starts_at->format('H:i') }} Uhr{{ $slotGewaehlt->ends_at ? ', bis ' . $slotGewaehlt->ends_at->format('H:i') . ' Uhr' : '' }}
                </p>
                <button type="button" wire:click="bookSlot" wire:loading.attr="disabled" wire:target="bookSlot" class="applicant-btn-primary mt-3 w-full">
                    <span wire:loading.remove wire:target="bookSlot">Termin buchen</span>
                    <span wire:loading wire:target="bookSlot">Wird gebucht…</span>
                </button>
            </div>
        @endif
    @endif
</div>
