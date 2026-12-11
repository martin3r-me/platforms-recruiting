{{--
    Vorschuss im Portal (Markus/Clara 20.11.2026). Bekommt ALLES als Variable (vorschuss,
    vorschussMeldung, duzen) — kein $this-> hier. null = ausgeschaltet, dann keine Ausgabe.
--}}
@if ($vorschuss !== null && $vorschuss !== [])
    {{-- data-tour: die Kurze Tour hebt den ganzen Vorschuss-Bereich hervor (Sebastian 11.12.2026). --}}
    <div data-tour="vorschuss">
    <div class="sec-label">Vorschuss</div>
    @foreach ($vorschuss as $vs)
        <div class="card kachel" style="margin-top:11px" wire:key="vorschuss-{{ $vs['id'] }}">
            @if (count($vorschuss) > 1)
                <div class="t">{{ $vs['firma'] }}</div>
            @endif
            @if ($vs['hinweis'] !== null)
                <p>{{ $vs['hinweis'] }}</p>
            @else
                <p>{{ $duzen ? 'Du kannst' : 'Sie können' }} für {{ $vs['monat'] }} bis zu <strong>{{ $vs['verfuegbar'] }} €</strong> anfordern.</p>
                {{-- Untereinander (08.12.2026): der Knopf ist im Portal immer volle Breite — nebeneinander
                     blieb dem Betragsfeld am Handy nur ein schmaler Rest. --}}
                <div style="display:flex; flex-direction:column; gap:8px; margin-top:8px">
                    <input type="text" inputmode="decimal" wire:model="vorschussEuro.{{ $vs['id'] }}" placeholder="Betrag in €" aria-label="Betrag in Euro"
                           style="width:100%; box-sizing:border-box; padding:12px 14px; border:1px solid #d1d5db; border-radius:8px; font-size:16px">
                    <button type="button" class="btn primary" wire:click="vorschussAnfordern({{ $vs['id'] }})" wire:loading.attr="disabled">Anfordern</button>
                </div>
            @endif
            @foreach ($vs['eintraege'] as $ve)
                <p class="klein">{{ $ve['wann'] }} · {{ $ve['betrag'] }} € · {{ $ve['status'] }}</p>
            @endforeach
        </div>
    @endforeach
    @if ($vorschussMeldung !== null)
        <p class="klein" style="margin-top:8px">{{ $vorschussMeldung }}</p>
    @endif
    </div>
@endif
