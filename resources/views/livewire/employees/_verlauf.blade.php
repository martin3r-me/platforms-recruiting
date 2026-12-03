{{-- Verlauf der Akte (02.12.2026): letzte Aenderungen an gefuehrten Feldern.
     Erwartet $verlauf = AktenVerlaufAnzeige::zeilen(...). Vertragsfrei (kein $this). --}}
@php
    $verlaufZeilen = $verlauf ?? [];
    $verlaufLeer = $verlaufZeilen === [];
@endphp
<div class="mt-6 border-t border-gray-200 pt-4" data-akten-verlauf>
    <h3 class="mb-2 text-sm font-semibold text-gray-700">Änderungen an der Akte</h3>
    @if ($verlaufLeer)
        <p class="text-xs text-gray-500">Noch keine Änderungen festgehalten.</p>
    @else
        <ul class="space-y-3">
            @foreach ($verlaufZeilen as $verlaufZeile)
                @php
                    $verlaufWer = $verlaufZeile['wer'] !== '' ? $verlaufZeile['weg'] . ' · ' . $verlaufZeile['wer'] : $verlaufZeile['weg'];
                    $verlaufHinweis = $verlaufZeile['hinweis'];
                @endphp
                <li class="text-xs text-gray-700">
                    <div class="font-medium text-gray-900">{{ $verlaufZeile['feld'] }}</div>
                    <div><span class="text-gray-500 line-through">{{ $verlaufZeile['alt'] }}</span> → <span>{{ $verlaufZeile['neu'] }}</span></div>
                    <div class="text-gray-500">{{ $verlaufZeile['wann'] }} · {{ $verlaufWer }}</div>
                    @if ($verlaufHinweis !== '')
                        <div class="text-gray-400">{{ $verlaufHinweis }}</div>
                    @endif
                </li>
            @endforeach
        </ul>
    @endif
</div>
