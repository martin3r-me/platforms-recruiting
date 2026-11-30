{{-- Einstellungen Vorschuss und Wäsche-Preise (Sebastian 30.11.2026: raus aus den Dispo-Einstellungen). --}}
@php
    $gesperrt = $this->gesperrt();
@endphp
<div class="space-y-4">
    <div class="rounded-lg border border-gray-200 bg-white p-4 space-y-3">
        <h2 class="text-base font-semibold">Wäsche-Preise</h2>
        <p class="text-xs text-gray-500">Zurückgegeben: Reinigung in den Lohn. Nicht zurück: der Preis. Jacke und Weste: keine Reinigung im Lohn, der Kunde zahlt die Leihgebühr. Gilt für neu ausgegebene Teile.</p>
        <div class="grid grid-cols-3 gap-2 text-sm">
            <span class="text-xs font-medium text-gray-500">Artikel</span>
            <span class="text-xs font-medium text-gray-500">Preis €</span>
            <span class="text-xs font-medium text-gray-500">Reinigung €</span>
            @foreach (\Platform\Recruiting\Services\Zeit\Waesche\WaescheArtikel::fest() as $wKey => $wArt)
                <span class="self-center text-gray-700">{{ $wArt->name }}</span>
                <input type="text" inputmode="decimal" wire:model="waeschePreise.{{ $wKey }}.preis" {{ $gesperrt ? 'disabled' : '' }}
                       class="rounded border border-gray-300 px-2 py-1 text-sm disabled:bg-gray-100 disabled:text-gray-500">
                @if ($wArt->leiheKunde)
                    <span class="self-center text-xs text-gray-400">Leihgebühr an den Kunden</span>
                @else
                    <input type="text" inputmode="decimal" wire:model="waeschePreise.{{ $wKey }}.reinigung" {{ $gesperrt ? 'disabled' : '' }}
                           class="rounded border border-gray-300 px-2 py-1 text-sm disabled:bg-gray-100 disabled:text-gray-500">
                @endif
            @endforeach
        </div>
        @error('waeschePreise') <span class="text-xs text-red-600">{{ $message }}</span> @enderror
    </div>

    <div class="rounded-lg border border-gray-200 bg-white p-4 space-y-3">
        <h2 class="text-base font-semibold">Vorschuss</h2>
        <label class="flex items-start gap-2 text-sm">
            <input type="checkbox" wire:model="vorschussAktiv" class="mt-0.5 rounded border-gray-300" {{ $gesperrt ? 'disabled' : '' }}>
            <span>
                <span class="block font-medium text-gray-700">Vorschuss im Mitarbeiter-Portal</span>
                <span class="block text-xs text-gray-500">Erst einschalten, wenn die Übergabe an ZAS steht – sonst wird ein ausgezahlter Vorschuss nicht vom Lohn abgezogen.</span>
            </span>
        </label>
        <label class="flex items-start gap-2 text-sm">
            <input type="checkbox" wire:model="vorschussOhneFreigabe" class="mt-0.5 rounded border-gray-300" {{ $gesperrt ? 'disabled' : '' }}>
            <span>
                <span class="block font-medium text-gray-700">Ohne Freigabe auszahlen</span>
                <span class="block text-xs text-gray-500">Aus: jede Anforderung muss im HCM freigegeben werden. An: Anforderungen gehen direkt in die SEPA-Datei.</span>
            </span>
        </label>
        <div class="flex flex-wrap gap-4 text-sm">
            <label class="block">
                <span class="mb-1 block text-gray-700">Anteil der Stunden in %</span>
                <input type="text" inputmode="numeric" wire:model="vorschussProzent" {{ $gesperrt ? 'disabled' : '' }}
                       class="w-20 rounded border border-gray-300 px-2 py-1 text-sm disabled:bg-gray-100 disabled:text-gray-500">
            </label>
            <label class="block">
                <span class="mb-1 block text-gray-700">bei Steuerklasse 6 in %</span>
                <input type="text" inputmode="numeric" wire:model="vorschussProzentStkl6" {{ $gesperrt ? 'disabled' : '' }}
                       class="w-20 rounded border border-gray-300 px-2 py-1 text-sm disabled:bg-gray-100 disabled:text-gray-500">
            </label>
        </div>
        @error('vorschussProzent') <span class="text-xs text-red-600">{{ $message }}</span> @enderror
        <label class="block text-sm">
            <span class="mb-1 block font-medium text-gray-700">Hinweis auf die SEPA-Datei um 17 Uhr an</span>
            <textarea wire:model="vorschussMail" rows="2" placeholder="name@rheingedeck.de" {{ $gesperrt ? 'disabled' : '' }}
                      class="w-full rounded-lg border border-gray-300 px-3 py-2 font-mono text-sm disabled:bg-gray-100 disabled:text-gray-500"></textarea>
            <span class="mt-1 block text-xs text-gray-500">Eine Adresse pro Zeile. Die Mail enthält keine Kontodaten, nur den Link zum Download im HCM.</span>
        </label>
        <div class="rounded border border-gray-200 p-3 space-y-2">
            <div class="text-sm font-medium text-gray-700">Schutz bei neuer Bankverbindung</div>
            <p class="text-xs text-gray-500">Ist die IBAN eines Mitarbeiters neu, geht sein Vorschuss erst nach dieser Frist automatisch raus – vorher nur mit Freigabe. Der Mitarbeiter bekommt eine Nachricht, sobald eine neue IBAN auffällt, egal wer sie geändert hat.</p>
            <div class="flex flex-wrap items-end gap-4 text-sm">
                <label class="block">
                    <span class="mb-1 block text-gray-700">Frist in Tagen</span>
                    <input type="text" inputmode="numeric" wire:model="ibanFristTage" {{ $gesperrt ? 'disabled' : '' }}
                           class="w-20 rounded border border-gray-300 px-2 py-1 text-sm disabled:bg-gray-100 disabled:text-gray-500">
                </label>
                <label class="block flex-1 min-w-[14rem]">
                    <span class="mb-1 block text-gray-700">Vorlage „Bankverbindung geändert“ (WhatsApp, mit Knopf ins Portal)</span>
                    <select wire:model="ibanHinweisVorlage" {{ $gesperrt ? 'disabled' : '' }} class="w-full rounded border border-gray-300 px-2 py-1 text-sm disabled:bg-gray-100">
                        <option value="">— keine (Hinweis nur auf der Seite „Vorschüsse“) —</option>
                        @foreach ($this->vorlagen() as $vl)
                            <option value="{{ $vl['id'] }}">{{ $vl['name'] }} (#{{ $vl['id'] }})</option>
                        @endforeach
                    </select>
                </label>
            </div>
            @error('ibanFristTage') <span class="text-xs text-red-600">{{ $message }}</span> @enderror
            @error('ibanHinweisVorlage') <span class="text-xs text-red-600">{{ $message }}</span> @enderror
        </div>
        @foreach (\Platform\Recruiting\Services\Vorschuss\VorschussEinstellungen::FIRMEN as $fKey => $fName)
            <div class="rounded border border-gray-200 p-3">
                <div class="mb-2 text-sm font-medium text-gray-700">Zahlendes Konto {{ $fName }}</div>
                <div class="grid grid-cols-1 gap-2 sm:grid-cols-3">
                    <input type="text" wire:model="vorschussKonten.{{ $fKey }}.inhaber" placeholder="Kontoinhaber" maxlength="70" {{ $gesperrt ? 'disabled' : '' }}
                           class="rounded border border-gray-300 px-2 py-1 text-sm disabled:bg-gray-100 disabled:text-gray-500">
                    <input type="text" wire:model="vorschussKonten.{{ $fKey }}.iban" placeholder="IBAN" {{ $gesperrt ? 'disabled' : '' }}
                           class="rounded border border-gray-300 px-2 py-1 font-mono text-sm disabled:bg-gray-100 disabled:text-gray-500">
                    <input type="text" wire:model="vorschussKonten.{{ $fKey }}.bic" placeholder="BIC (optional)" {{ $gesperrt ? 'disabled' : '' }}
                           class="rounded border border-gray-300 px-2 py-1 font-mono text-sm disabled:bg-gray-100 disabled:text-gray-500">
                </div>
                @error('vorschussKonten.' . $fKey . '.inhaber') <span class="text-xs text-red-600">{{ $message }}</span> @enderror
                @error('vorschussKonten.' . $fKey . '.iban') <span class="text-xs text-red-600">{{ $message }}</span> @enderror
                @error('vorschussKonten.' . $fKey . '.bic') <span class="text-xs text-red-600">{{ $message }}</span> @enderror
            </div>
        @endforeach
        @error('vorschussKonten') <p class="text-sm text-red-600">{{ $message }}</p> @enderror
        @if ($gesperrt)
            <p class="text-xs text-gray-500">Nur der Freigeber kann das ändern.</p>
        @else
            <p class="text-xs text-gray-500">Die Konten kann nur der Freigeber ändern (Einstellungen → Zugriffe). Jede Änderung geht per Mail an die Hinweis-Empfänger und den Freigeber.</p>
        @endif
    </div>

    @error('gesperrt') <p class="text-sm text-red-600">{{ $message }}</p> @enderror
    @if (!$gesperrt)
        <div class="flex items-center gap-3">
            <button type="button" wire:click="save" class="rounded bg-blue-600 px-4 py-2 text-sm font-medium text-white hover:bg-blue-700">Speichern</button>
            @if ($saved)
                <span class="text-sm text-green-700">Gespeichert.</span>
            @endif
        </div>
    @endif
</div>
