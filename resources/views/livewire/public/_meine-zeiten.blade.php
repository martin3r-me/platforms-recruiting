{{--
    „Meine Zeiten“ im Portal (Spec 2026-11-16 §3). Bekommt ALLES als Variable
    (meineZeiten, duzen) — kein $this-> hier. Uhrzeiten kommen fertig als
    Ortszeit aus PortalStempeln::meineZeiten(). Ohne Zeilen keine Ausgabe.
    Wäsche je Einsatz nur zum Ansehen (Markus/Clara 20.11.2026).
--}}
@if (!empty($meineZeiten))
    <div class="sec-label">Meine Zeiten</div>
    @foreach ($meineZeiten as $zeit)
        @php
            $zeitTitel = $zeit['name'] !== null ? $zeit['tag'] . ' · ' . $zeit['name'] : $zeit['tag'];
            $zeitSpanne = $zeit['kommen'] . ' – ' . ($zeit['gehen'] ?? '…');
            $zeitDetail = '';
            if ($zeit['gehen'] !== null) {
                $zeitDetail = 'Pause ' . (int) $zeit['pause'] . ' Min, Arbeitszeit ' . $zeit['arbeitszeit'] . ' Std';
            }
        @endphp
        <div class="card kachel" style="margin-top:11px">
            <div class="t">{{ $zeitTitel }}</div>
            <p>{{ $zeitSpanne }} · {{ $zeit['zustand'] }}</p>
            @if ($zeitDetail !== '')
                <p class="klein">{{ $zeitDetail }}</p>
            @endif
            @if ($zeit['vermerk'] !== null)
                <p class="klein">{{ $zeit['vermerk'] }}</p>
            @endif
            @if (!empty($zeit['waesche']))
                <p class="klein" style="margin-top:6px"><strong>Wäsche</strong></p>
                @foreach ($zeit['waesche'] as $wz)
                    <p class="klein">
                        {{ $wz['text'] }}
                        @if ($wz['offen'] > 0)
                            · <span style="color:#b45309">{{ $wz['offen'] }} noch nicht zurück</span>
                        @else
                            · zurück
                        @endif
                    </p>
                @endforeach
                <p class="klein">Abzug vom Lohn: {{ $zeit['waesche_abzug'] }} €</p>
            @endif
        </div>
    @endforeach
@endif
