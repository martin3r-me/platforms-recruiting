{{-- Einstellungen (Sebastian 30.11.2026): ein Menüpunkt, unterteilt nach Thema. Jeder Reiter bindet die
     bestehende Einstellungs-Komponente ein; gespeichert wird je Reiter mit dessen eigenem Knopf. --}}
<div class="p-6 max-w-5xl space-y-6">
    <div>
        <h1 class="text-xl font-semibold">Einstellungen</h1>
        <p class="text-sm text-gray-500">Jeder Kasten hat seinen eigenen „Speichern“-Knopf – bitte vor dem Wechseln des Reiters speichern.</p>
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
        <livewire:recruiting.applicant.applicant-settings-modal :eingebettet="true" bereich="bewerbung" wire:key="einst-bewerbung" />
    @elseif ($tab === 'disposition')
        <div class="space-y-6">
            <div class="flex items-center gap-2 text-sm text-gray-600">
                Hilfe zu diesem Reiter
                @include('recruiting::anleitungen._hilfe', ['route' => 'recruiting.dispo.settings'])
            </div>
            <livewire:recruiting.dispo.settings :eingebettet="true" bereich="disposition" wire:key="einst-disposition" />
            <div>
                <h2 class="mb-2 text-base font-semibold">Vertragsprüfung bei Einsätzen</h2>
                <livewire:recruiting.applicant.applicant-settings-modal :eingebettet="true" bereich="disposition" wire:key="einst-disposition-vertrag" />
            </div>
        </div>
    @elseif ($tab === 'mitarbeiter')
        <div class="space-y-8">
            <section>
                <h2 class="mb-2 text-base font-semibold">Mitarbeiterkonto, Lohn, Kommunikation und Portal</h2>
                <livewire:recruiting.applicant.applicant-settings-modal :eingebettet="true" bereich="mitarbeiter" wire:key="einst-mitarbeiter" />
            </section>
            <section>
                <livewire:recruiting.dispo.settings :eingebettet="true" bereich="mitarbeiter" wire:key="einst-zeit" />
            </section>
            <section>
                <h2 class="mb-2 text-base font-semibold">Vorschuss und Wäsche</h2>
                <livewire:recruiting.vorschuss.einstellungen wire:key="einst-vorschuss" />
            </section>
        </div>
    @else
        <livewire:recruiting.dispo.settings :eingebettet="true" bereich="zugriffe" wire:key="einst-zugriffe" />
    @endif
</div>
