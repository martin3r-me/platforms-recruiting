@php
    $genusOptions = [
        'm' => 'der (maskulin)',
        'f' => 'die (feminin, z. B. Vorstellungsrunde)',
        'n' => 'das (neutrum, z. B. Einzelgespräch)',
    ];
@endphp
<x-ui-page>
    <x-slot name="navbar">
        <x-ui-page-navbar title="Gesprächsarten" icon="heroicon-o-chat-bubble-left-right" />
    </x-slot>

    <x-slot name="actionbar">
        <x-ui-page-actionbar :breadcrumbs="[
            ['label' => 'Recruiting', 'href' => route('recruiting.dashboard'), 'icon' => 'briefcase'],
            ['label' => 'Gesprächsarten'],
        ]">
            <x-ui-button variant="primary" size="sm" wire:click="openCreateModal">
                @svg('heroicon-o-plus', 'w-4 h-4')
                <span>Neue Gesprächsart</span>
            </x-ui-button>
        </x-ui-page-actionbar>
    </x-slot>

    <x-ui-page-container width="full">
        <div class="px-4 sm:px-6 lg:px-8">
            <x-ui-panel title="Übersicht" subtitle="Gesprächsarten verwalten">
                <div class="flex justify-between items-center mb-4">
                    <x-ui-input-text name="search" placeholder="Suchen…" wire:model.live.debounce.300ms="search" class="max-w-xs" />
                </div>
                <div class="overflow-x-auto">
                    <table class="w-full table-auto border-collapse text-sm">
                        <thead>
                            <tr class="text-left text-[var(--ui-muted)] border-b border-[var(--ui-border)]/60 text-xs uppercase tracking-wide">
                                <th class="px-4 py-2">Code</th>
                                <th class="px-4 py-2">Name</th>
                                <th class="px-4 py-2">Artikel</th>
                                <th class="px-4 py-2">Sortierung</th>
                                <th class="px-4 py-2">Status</th>
                                <th class="px-4 py-2"></th>
                            </tr>
                        </thead>
                        <tbody class="divide-y divide-[var(--ui-border)]/60">
                            @forelse($items as $item)
                                <tr class="hover:bg-gray-50">
                                    <td class="px-4 py-2 font-medium text-[var(--ui-secondary)]">{{ $item->code ?? '—' }}</td>
                                    <td class="px-4 py-2">
                                        <div>
                                            <div class="font-medium">{{ $item->name }}</div>
                                            @if($item->description)
                                                <div class="text-xs text-[var(--ui-muted)]">{{ Str::limit($item->description, 50) }}</div>
                                            @endif
                                        </div>
                                    </td>
                                    <td class="px-4 py-2 text-[var(--ui-muted)]">{{ ['m' => 'der', 'f' => 'die', 'n' => 'das'][$item->genus] ?? '—' }}</td>
                                    <td class="px-4 py-2">{{ $item->sort_order }}</td>
                                    <td class="px-4 py-2">
                                        <x-ui-badge variant="{{ $item->is_active ? 'success' : 'secondary' }}" size="xs">
                                            {{ $item->is_active ? 'Aktiv' : 'Inaktiv' }}
                                        </x-ui-badge>
                                    </td>
                                    <td class="px-4 py-2">
                                        <div class="flex gap-2">
                                            <x-ui-button variant="secondary-outline" size="xs" wire:click="openEditModal({{ $item->id }})">
                                                Bearbeiten
                                            </x-ui-button>
                                            <x-ui-button variant="danger-outline" size="xs" wire:click="delete({{ $item->id }})">
                                                Löschen
                                            </x-ui-button>
                                        </div>
                                    </td>
                                </tr>
                            @empty
                                <tr>
                                    <td colspan="6" class="px-4 py-8 text-center text-[var(--ui-muted)]">
                                        @svg('heroicon-o-chat-bubble-left-right', 'w-10 h-10 text-[var(--ui-muted)] mx-auto mb-2')
                                        <div class="text-sm">Keine Gesprächsarten gefunden</div>
                                    </td>
                                </tr>
                            @endforelse
                        </tbody>
                    </table>
                </div>
            </x-ui-panel>
        </div>
    </x-ui-page-container>

    <x-slot name="sidebar">
        <x-ui-page-sidebar title="Übersicht" width="w-80" :defaultOpen="true">
            <div class="p-6 space-y-6">
                <div>
                    <h3 class="text-sm font-bold text-[var(--ui-secondary)] uppercase tracking-wider mb-4">Statistiken</h3>
                    <div class="space-y-3">
                        <div class="flex justify-between items-center p-3 bg-[var(--ui-muted-5)] rounded-lg">
                            <span class="text-sm text-[var(--ui-muted)]">Gesamt</span>
                            <span class="font-semibold text-[var(--ui-secondary)]">{{ $items->count() }}</span>
                        </div>
                    </div>
                </div>
            </div>
        </x-ui-page-sidebar>
    </x-slot>

    <x-slot name="activity">
        <x-ui-page-sidebar title="Aktivitäten" width="w-80" :defaultOpen="false" storeKey="activityOpen" side="right">
            <div class="p-4 space-y-4">
                <div class="text-sm text-[var(--ui-muted)]">Letzte Aktivitäten</div>
                <div class="space-y-3 text-sm">
                    <div class="p-2 rounded border border-[var(--ui-border)]/60 bg-[var(--ui-muted-5)]">
                        <div class="font-medium text-[var(--ui-secondary)] truncate">Gesprächsarten-Übersicht geladen</div>
                        <div class="text-[var(--ui-muted)]">{{ now()->format('d.m.Y H:i') }}</div>
                    </div>
                </div>
            </div>
        </x-ui-page-sidebar>
    </x-slot>

    {{-- Modals --}}
    <x-ui-modal wire:model="showCreateModal">
        <x-slot name="header">Neue Gesprächsart anlegen</x-slot>
        <div class="space-y-4">
            <x-ui-input-text name="name" label="Name *" wire:model="name" required />
            <x-ui-input-select name="genus" label="Artikel (für Bewerber-Texte)" :options="$genusOptions" :nullable="true" nullLabel='— nicht gesetzt (Fallback „Termin") —' wire:model="genus" />
            <label class="flex cursor-pointer items-start gap-2 text-sm text-[var(--ui-secondary)]">
                <input type="checkbox" wire:model="als_zeitslots" class="mt-0.5 rounded border-gray-300">
                <span>Bewerber wählen erst den Tag, dann die Uhrzeit
                    <span class="block text-xs text-[var(--ui-muted)]">Für kurze Einzelgespräche. Ohne Haken erscheint jeder Termin als eigene Karte, wie bei Schulungen.</span>
                </span>
            </label>
            <x-ui-input-text name="code" label="Code" wire:model="code" />
            <x-ui-input-textarea name="description" label="Beschreibung" wire:model="description" />
            <div class="grid grid-cols-2 gap-4">
                <x-ui-input-text name="sort_order" label="Sortierung" wire:model="sort_order" type="number" />
                <div class="space-y-2">
                    <x-ui-input-checkbox model="is_active" name="is_active" wire:model="is_active" checked-label="Aktiv" unchecked-label="Inaktiv" />
                </div>
            </div>
        </div>
        <x-slot name="footer">
            <x-ui-button variant="secondary" wire:click="closeModals">Abbrechen</x-ui-button>
            <x-ui-button variant="primary" wire:click="save">Speichern</x-ui-button>
        </x-slot>
    </x-ui-modal>

    <x-ui-modal wire:model="showEditModal">
        <x-slot name="header">Gesprächsart bearbeiten</x-slot>
        <div class="space-y-4">
            <x-ui-input-text name="name" label="Name *" wire:model="name" required />
            <x-ui-input-select name="genus" label="Artikel (für Bewerber-Texte)" :options="$genusOptions" :nullable="true" nullLabel='— nicht gesetzt (Fallback „Termin") —' wire:model="genus" />
            <label class="flex cursor-pointer items-start gap-2 text-sm text-[var(--ui-secondary)]">
                <input type="checkbox" wire:model="als_zeitslots" class="mt-0.5 rounded border-gray-300">
                <span>Bewerber wählen erst den Tag, dann die Uhrzeit
                    <span class="block text-xs text-[var(--ui-muted)]">Für kurze Einzelgespräche. Ohne Haken erscheint jeder Termin als eigene Karte, wie bei Schulungen.</span>
                </span>
            </label>
            <x-ui-input-text name="code" label="Code" wire:model="code" />
            <x-ui-input-textarea name="description" label="Beschreibung" wire:model="description" />
            <div class="grid grid-cols-2 gap-4">
                <x-ui-input-text name="sort_order" label="Sortierung" wire:model="sort_order" type="number" />
                <div class="space-y-2">
                    <x-ui-input-checkbox model="is_active" name="is_active" wire:model="is_active" checked-label="Aktiv" unchecked-label="Inaktiv" />
                </div>
            </div>
        </div>
        <x-slot name="footer">
            <x-ui-button variant="secondary" wire:click="closeModals">Abbrechen</x-ui-button>
            <x-ui-button variant="primary" wire:click="save">Speichern</x-ui-button>
        </x-slot>
    </x-ui-modal>
</x-ui-page>
