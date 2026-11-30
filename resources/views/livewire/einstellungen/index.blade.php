{{-- Einstellungen (Sebastian 30.11.2026): ein Menüpunkt, unterteilt nach Thema. Jeder Reiter bindet die
     bestehende Einstellungs-Komponente ein; gespeichert wird je Reiter mit dessen eigenem Knopf. --}}
<div class="p-6 max-w-5xl space-y-6">
    <div>
        <h1 class="text-xl font-semibold">Einstellungen</h1>
        <p class="text-sm text-gray-500">Jeder Reiter speichert für sich – bitte vor dem Wechseln speichern.</p>
    </div>

    <nav class="flex flex-wrap gap-2 border-b border-gray-200 pb-2" aria-label="Einstellungen">
        @foreach (\Platform\Recruiting\Livewire\Einstellungen\Index::REITER as $rKey => $rName)
            <button type="button" wire:click="wechseln('{{ $rKey }}')"
                    class="rounded px-3 py-1.5 text-sm {{ $tab === $rKey ? 'bg-blue-600 text-white' : 'border border-gray-300 text-gray-700 hover:bg-gray-50' }}">
                {{ $rName }}
            </button>
        @endforeach
    </nav>

    @if ($tab === 'bewerbung')
        <livewire:recruiting.applicant.applicant-settings-modal :eingebettet="true" wire:key="einst-bewerbung" />
    @elseif ($tab === 'disposition')
        <livewire:recruiting.dispo.settings :eingebettet="true" wire:key="einst-disposition" />
    @elseif ($tab === 'mitarbeiter')
        <div class="space-y-6">
            <h2 class="text-base font-semibold">Vorschuss und Wäsche</h2>
            <livewire:recruiting.vorschuss.einstellungen wire:key="einst-vorschuss" />
        </div>
    @else
        <p class="text-sm text-gray-500">Die Zugriffs-Listen liegen noch in „Disposition“ und ziehen im nächsten Schritt hierher.</p>
    @endif
</div>
