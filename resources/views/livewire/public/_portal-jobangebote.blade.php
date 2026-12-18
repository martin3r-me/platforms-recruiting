{{--
    Karte „Jobangebote“ (Sebastian 18.12.2026) — Übergang: auf offene Schichten bewirbt man sich
    vorerst noch im bisherigen Portal der Webseite. Adresse aus den Dispo-Einstellungen
    (PortalJobangebote); ohne Adresse gibt es die Karte nicht. noreferrer: die Adresse dieser Seite
    trägt den persönlichen Portal-Link — die fremde Seite soll davon nichts erfahren.
--}}
@if (($jobangeboteUrl ?? null) !== null)
    <div class="sec-label" style="margin-top:18px">Jobangebote</div>
    <div class="card kachel" style="margin-top:11px">
        <p>{{ $duzen
            ? 'Auf offene Schichten meldest du dich vorerst noch im bisherigen Mitarbeiterportal. Dort meldest du dich mit deinen bisherigen Zugangsdaten an.'
            : 'Auf offene Schichten melden Sie sich vorerst noch im bisherigen Mitarbeiterportal. Dort melden Sie sich mit Ihren bisherigen Zugangsdaten an.' }}</p>
        <a href="{{ $jobangeboteUrl }}" target="_blank" rel="noopener noreferrer" class="btn">Zum bisherigen Portal</a>
    </div>
@endif
