{{-- Kasten „Vorschuss“ in der Akte. Bekommt $vk (null = Vorschuss aus; der Haken lässt sich dann auch nicht setzen). --}}
@if ($vk !== null)
    <div class="mt-4 rounded-lg border border-gray-200 bg-white p-4 text-sm">
        <div class="mb-2 flex items-baseline justify-between gap-2">
            <h3 class="font-semibold">Vorschuss</h3>
            @if ($vk['verfuegbar'] !== null)
                <span class="text-gray-600">für {{ $vk['monat'] ?? '' }} verfügbar: <strong>{{ $vk['verfuegbar'] }} €</strong></span>
            @endif
        </div>
        @if (($vk['iban'] ?? null) !== null)
            <p class="mb-1 text-xs font-medium text-red-700">⚠ {{ $vk['iban'] }} – Vorschüsse gehen bis zum Ende der Frist nur mit Freigabe raus.</p>
        @endif
        @if ($vk['rechnung'] !== null)
            <p class="text-xs text-gray-500">{{ $vk['rechnung'] }}</p>
            @if ($vk['ueberzogen'] !== null)
                <p class="mt-1 text-xs text-red-700">Vorschüsse und Wäsche liegen {{ $vk['ueberzogen'] }} € über der Grenze (z. B. weil Stunden nachträglich gekürzt wurden).</p>
            @endif
        @elseif ($vk['hinweis'] !== null)
            <p class="text-xs text-amber-700">Kein Vorschuss möglich: {{ $vk['hinweis'] }}</p>
        @endif
        <div class="mt-3 border-t border-gray-100 pt-3">
            <div class="flex flex-wrap items-center gap-2">
                <span class="text-gray-700">Überzahlung aus Vormonaten: <strong>{{ $vk['ueberzahlung'] }} €</strong></span>
                <input type="text" inputmode="decimal" wire:model="vorschussUeberzahlung" placeholder="neuer Betrag, 0 = keine"
                       class="w-40 rounded border border-gray-300 px-2 py-1 text-sm">
                <button type="button" wire:click="vorschussUeberzahlungSetzen" class="rounded border border-gray-300 px-3 py-1 text-xs hover:bg-gray-50">Übernehmen</button>
            </div>
            @error('vorschussUeberzahlung') <span class="text-xs text-red-600">{{ $message }}</span> @enderror
            <p class="mt-1 text-xs text-gray-500">Wird vom verfügbaren Vorschuss abgezogen, bis der Betrag hier wieder auf 0 steht.</p>
        </div>
        <div class="mt-3 border-t border-gray-100 pt-3">
            @if ($vk['gesperrt'])
                <p class="text-gray-700">Haken „kein Vorschuss“ ist gesetzt{{ $vk['grund'] !== '' ? ': ' . $vk['grund'] : '' }}.</p>
                <button type="button" wire:click="keinVorschussSetzen(false)" class="mt-2 rounded border border-gray-300 px-3 py-1 text-xs hover:bg-gray-50">Haken entfernen</button>
            @else
                <div class="flex flex-wrap items-center gap-2">
                    <input type="text" wire:model="keinVorschussGrund" maxlength="255" placeholder="Grund, z. B. Pfändung (nur intern)"
                           class="min-w-[14rem] flex-1 rounded border border-gray-300 px-2 py-1 text-sm">
                    <button type="button" wire:click="keinVorschussSetzen(true)" class="rounded border border-gray-300 px-3 py-1 text-xs hover:bg-gray-50">Kein Vorschuss</button>
                </div>
                <p class="mt-1 text-xs text-gray-500">Mit dem Haken kann diese Anstellung im Portal keinen Vorschuss anfordern. Der Grund ist nur intern sichtbar.</p>
            @endif
        </div>
    </div>
@endif
