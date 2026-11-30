{{-- Bewerber-Einstellungen: als Fenster (alter Einstieg) oder eingebettet auf der Seite „Einstellungen“ (Sebastian 30.11.2026). --}}
<div>
@if ($eingebettet)
    <div class="rounded-lg border border-gray-200 bg-white">
        @include('recruiting::livewire.applicant._applicant-settings-inhalt')
        <div class="flex items-center gap-3 border-t border-gray-100 px-4 py-3">
            <x-ui-button variant="success" wire:click="save">Speichern</x-ui-button>
            @if ($gespeichert)
                <span class="text-sm text-green-700">Gespeichert.</span>
            @elseif ($errors->any())
                <span class="text-sm text-red-600">Nicht gespeichert: {{ $errors->first() }}</span>
            @endif
        </div>
    </div>
@else
<x-ui-modal size="lg" model="modalShow">
    <x-slot name="header">
        Bewerber-Einstellungen
    </x-slot>

    @include('recruiting::livewire.applicant._applicant-settings-inhalt')

    <x-slot name="footer">
        <x-ui-button variant="success" wire:click="save">Speichern</x-ui-button>
    </x-slot>
</x-ui-modal>
@endif
</div>
