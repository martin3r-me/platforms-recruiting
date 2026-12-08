<?php

namespace Platform\Recruiting\Tests\Unit;

use PHPUnit\Framework\TestCase;

/**
 * Platzierungs-Vertraege Runde 2 „Jobs anbieten“ — die Livewire-Komponenten
 * booten in dieser Suite nicht; das Verhalten steht in den Bausteinen-Tests.
 */
final class DispoJobsRunde2WiringTest extends TestCase
{
    private static function datei(string $rel): string
    {
        return (string) file_get_contents(dirname(__DIR__, 2) . '/' . $rel);
    }

    /** 02.12.2026: Die Frage VOR dem Austragen sagt bei eingeschaltetem Schalter nicht mehr „bitte in ZAS austragen“. */
    public function test_austragen_frage_kennt_den_zas_schalter(): void
    {
        $src = self::datei('src/Livewire/Dispo/Jobs/Show.php');
        $this->assertStringContainsString("'austragenAutomatisch' =>", $src);
        $this->assertStringContainsString('ZasAustragenSchalter::class)->aktiv()', $src);

        $view = self::datei('resources/views/livewire/dispo/jobs/show.blade.php');
        $this->assertStringContainsString('$zasAuto = ($austragenAutomatisch ?? false)', $view);
        $this->assertStringContainsString('geht mit dem nächsten Abruf automatisch an ZAS, bitte dort nicht von Hand austragen.', $view);
        // Handarbeit nur noch im Zweig ohne Automatik
        $this->assertMatchesRegularExpression('/\$zasAuto\s*\?\s*\'[^\']*automatisch[^\']*\'\s*:\s*\'[^\']*bitte dort auch austragen/', $view);
    }

    public function test_rueckmeldungen_laden_die_entscheidungshilfe_einmal_fuer_alle(): void
    {
        $src = self::datei('src/Livewire/Dispo/Jobs/Show.php');
        $this->assertStringContainsString('DispoJobZusagenInfo::laden(', $src);
        $this->assertStringNotContainsString("'kontakte' =>", $src);

        $view = self::datei('resources/views/livewire/dispo/jobs/show.blade.php');
        // Spaltenköpfe sind seit Sheran 07.12.2026 Sortier-Knöpfe.
        foreach (["\$zusageKopf('einsaetze', 'Einsätze'", "\$zusageKopf('taetigkeit', 'Tätigkeit'", "\$zusageKopf('bewertung', 'Bewertung'", 'DispoJobZusagenInfo::passt(', 'DispoJobZusagenInfo::bewertung('] as $s) {
            $this->assertStringContainsString($s, $view, $s);
        }
        $this->assertStringNotContainsString("\$rueck['kontakte']", $view);
    }

    public function test_fortschritt_steht_ueber_den_schichten_und_offene_kommen_zuerst(): void
    {
        $src = self::datei('src/Livewire/Dispo/Jobs/Show.php');
        $this->assertStringContainsString('DispoJobFortschritt::berechnen($this->schichten)', $src);

        $view = self::datei('resources/views/livewire/dispo/jobs/show.blade.php');
        $kopf = strpos($view, '<strong>{{ $fortschritt[\'besetzt\'] }}</strong> von {{ $fortschritt[\'gesucht\'] }} {{ $plaetze }} besetzt');
        $this->assertStringContainsString('@if ($fortschritt[\'zugesagt\'] > $fortschritt[\'besetzt\'])', $view);
        $this->assertStringContainsString('{{ $fortschritt[\'zugesagt\'] }} Zusagen insgesamt', $view);
        $this->assertStringContainsString('$fortschritt[\'prozent\'] >= 100 ? \'bg-green-500\'', $view, 'gruen erst, wenn jeder Platz besetzt ist');
        $liste = strpos($view, 'array_merge($fortschritt[\'offen\'], $fortschritt[\'voll\'])');
        $this->assertNotFalse($kopf);
        $this->assertNotFalse($liste);
        $this->assertLessThan($liste, $kopf, 'Fortschritt vor der Liste');
        $this->assertStringContainsString("\$kopfKlasse = \$voll ? '-mx-4 -mt-4 rounded-t-lg bg-green-50 px-4 pt-4 pb-2' : '';", $view, 'volle Schicht: Kopf gruen hinterlegt');
        $this->assertStringContainsString('<div class="flex flex-wrap items-center justify-between gap-2 {{ $kopfKlasse }}">', $view);
    }

    public function test_eintragen_knoepfe_haengen_am_baustein(): void
    {
        $src = self::datei('src/Livewire/Dispo/Jobs/Show.php');
        $this->assertStringContainsString('DispoJobZasHaken::alle($this->anfrage(), $shiftId', $src);
        $this->assertStringContainsString('DispoJobZasHaken::umschalten($this->anfrage(), $offerShiftId', $src);

        $view = self::datei('resources/views/livewire/dispo/jobs/show.blade.php');
        $this->assertStringContainsString('wire:click="alleEintragen({{ (int) $s->id }})"', $view);
        $this->assertStringContainsString('public function alleEintragen(int $shiftId): void', $src);
        $this->assertStringNotContainsString('abweichung', $src);
        $this->assertStringContainsString('DispoJobZasListe::text(', $view);
        $this->assertStringContainsString('navigator.clipboard.writeText', $view);
    }

    public function test_neue_anfrage_hat_drei_schritte(): void
    {
        $src = self::datei('src/Livewire/Dispo/Jobs/Create.php');
        $this->assertStringContainsString('if ($this->schritt >= 3) {', $src);
        $this->assertStringContainsString("if (\$this->schritt !== 3) {", $src);
        $this->assertStringContainsString('$this->schritt = 2;', $src, '?event= springt zu den Schichten');
        $this->assertStringNotContainsString('$this->schritt === 5', $src);
        $this->assertMatchesRegularExpression('/function updatedVon\(\): void\s*\{\s*\$this->hakenAngleichen\(\);/', $src);
        $this->assertMatchesRegularExpression('/function updatedBis\(\): void\s*\{\s*\$this->hakenAngleichen\(\);/', $src);
        $this->assertStringContainsString('DispoJobCreateState::hakenAngleichen($this->eventIds', $src);

        $view = self::datei('resources/views/livewire/dispo/jobs/create.blade.php');
        $this->assertStringContainsString('@if ($schritt === 3)', $view);
        $this->assertStringNotContainsString('@if ($schritt === 4)', $view);
        $this->assertStringContainsString('wire:model.live="filialNr"', $view);
        $this->assertStringContainsString('Wähle zuerst eine Filiale.', $view);

        $doku = self::datei('docs/anleitungen/dispo-jobs-anbieten.md');
        $this->assertStringContainsString('in drei Schritten', $doku);
        $this->assertStringNotContainsString('fünf Schritten', $doku);
    }

    public function test_endzeit_wird_ueberall_als_spanne_gezeigt(): void
    {
        $this->assertStringContainsString('DispoJobZeit::problem($von, $bis)', self::datei('src/Livewire/Dispo/Jobs/Create.php'));
        $this->assertStringContainsString('wire:model="neuBis"', self::datei('resources/views/livewire/dispo/jobs/create.blade.php'));
        $this->assertStringContainsString('DispoJobZeit::spanne($s->von, $s->bis)', self::datei('resources/views/livewire/dispo/jobs/show.blade.php'));
        // Seit Spec 2026-11-13 §6.5 rechnet JobOffersLaden die Angebote (aus JobOffers::angebote() verschoben).
        $this->assertStringContainsString('DispoJobZeit::spanne($shift->von, $shift->bis)', self::datei('src/Services/Zas/Dispo/Jobs/JobOffersLaden.php'));
        $this->assertStringContainsString("\$shift['zeit']", self::datei('resources/views/livewire/public/job-offers.blade.php'));
    }

    public function test_badge_in_der_sidebar_haengt_am_zaehler(): void
    {
        $sidebar = self::datei('resources/views/livewire/sidebar.blade.php');
        $this->assertStringContainsString('DispoJobOffeneZusagen::count()', $sidebar);
        $this->assertStringContainsString('{{ $dispoJobsOffen }}', $sidebar);
        $this->assertStringContainsString("DispoJobOffeneZusagen::count(\$this->teamId())", self::datei('src/Livewire/Dispo/Jobs/Index.php'));
    }

    public function test_mitarbeiter_kann_zusagen_nicht_selbst_zuruecknehmen(): void
    {
        $src = self::datei('src/Livewire/Public/JobOffers.php');
        $this->assertStringNotContainsString('zuruecknehmen', $src);
        $this->assertStringNotContainsString('JobOffersRuecknahme', $src);

        $view = self::datei('resources/views/livewire/public/job-offers.blade.php');
        $this->assertStringNotContainsString('zuruecknehmen', $view);
        $this->assertStringNotContainsString('Doch nicht', $view);
        $this->assertStringContainsString('✓ Du bist dabei</div>', $view);
        $this->assertStringNotContainsString('zurückgezogen', self::datei('resources/views/livewire/dispo/jobs/show.blade.php'));
    }

    /** Markus 12.11.2026: bei „dringend“ gruen/rot unter der Schicht statt kleinem Link. */
    public function test_dringend_hat_zwei_knoepfe_statt_link(): void
    {
        $view = self::datei('resources/views/livewire/public/job-offers.blade.php');
        $this->assertStringNotContainsString('btn-link', $view);
        // Seit 20.11.2026 oeffnet „Ich bin dabei“ erst das Fenster „verbindlich gebucht“ (zusageFragen), gespeichert wird mit OK.
        $this->assertMatchesRegularExpression('/class="btn-ja" wire:click="zusageFragen\(.+?\)"[^>]*>Ich bin dabei</', $view);
        $this->assertMatchesRegularExpression('/class="btn-rot" wire:click="absageOeffnen\(.+?\)"[^>]*>Ich kann nicht</', $view);
        // Andere Anlaesse behalten ihren einen Knopf.
        $this->assertStringContainsString("@if (!\$shift['dringend'])", $view);
    }

    /** Janine 12.11.2026: festes Weiss ergab im Dunkelmodus helle Schrift auf weissem Grund. */
    public function test_absage_box_hat_keine_festen_hintergruende(): void
    {
        $view = self::datei('resources/views/livewire/public/job-offers.blade.php');
        $this->assertStringNotContainsString('background:#fff', $view);
        // Die Absage-Box selbst ohne feste dunkle Toene; die Abdunkelung hinter dem Zusage-Fenster
        // (20.11.2026) ist in beiden Modi dunkel gewollt.
        preg_match_all('/\.absage[^{]*\{[^}]*\}/', $view, $regeln);
        $this->assertNotEmpty($regeln[0]);
        foreach ($regeln[0] as $regel) {
            $this->assertStringNotContainsString('rgba(0,0,0', $regel);
        }
        $this->assertMatchesRegularExpression('/\.absage textarea\{[^}]*background:var\(--surface\); color:var\(--ink\)/', $view);
    }

    /** Markus 12.11.2026: die Abfrage allein reicht nicht — Liste und Ansicht muessen sie nutzen. */
    public function test_va_liste_zeigt_bestaetigung_versendet(): void
    {
        $this->assertStringContainsString('$this->mitVersandStand($query);', self::datei('src/Livewire/Dispo/Events/Index.php'));
        $view = self::datei('resources/views/livewire/dispo/events/index.blade.php');
        $this->assertStringContainsString('>Bestätigung versendet</th>', $view);
        $this->assertSame(2, substr_count($view, 'Carbon::parse($event->reminder_last_sent_at)'), 'Tabelle und Handy-Karte');
        $this->assertStringContainsString('colspan="9"', $view);
    }

    /** Markus 12.11.2026: je Schicht die Liste zum persoenlichen Ansprechen — nur auf Klick geladen. */
    public function test_schicht_hat_liste_wer_ist_frei(): void
    {
        $src = self::datei('src/Livewire/Dispo/Jobs/Show.php');
        $this->assertStringContainsString('DispoJobFreieListe::laden($teamId, $this->vorgang, $schicht)', $src);
        $this->assertStringContainsString('public function freiUmschalten(int $shiftId): void', $src);

        $view = self::datei('resources/views/livewire/dispo/jobs/show.blade.php');
        $this->assertStringContainsString('wire:click="freiUmschalten({{ (int) $s->id }})"', $view);
        $this->assertStringContainsString('$frei = $freiHier ? $this->freieListe : null;', $view, 'geschlossen wird nichts geladen');
        $this->assertStringContainsString('angeschrieben, keine Antwort', $view);
        // Suche im Browser (Sebastian 12.11.2026): jede Zeile traegt Suchtext und Stand.
        $this->assertStringContainsString('x-model="q"', $view);
        $this->assertStringContainsString('data-suche="{{ $fzSuche }}" data-stand="{{ $fzStand }}" x-show="passt($el)"', $view);
        $this->assertStringContainsString("preg_replace('/^\\+49/', '0', \$fz['phone'])", $view, 'Nummer auch mit fuehrender 0 suchbar');
    }

    public function test_uebersicht_hat_filter_quote_und_noch_in_zas(): void
    {
        $src = self::datei('src/Livewire/Dispo/Jobs/Index.php');
        $this->assertMatchesRegularExpression('/#\[Url\]\s+public string \$filter = \'offen\';/', $src);
        $this->assertStringContainsString('DispoJobUebersichtZahlen::laden(', $src);

        $view = self::datei('resources/views/livewire/dispo/jobs/index.blade.php');
        $this->assertStringContainsString(">Besetzt</th>", $view);
        $this->assertStringNotContainsString(">Zusagen</th>", $view);
        $this->assertStringContainsString(">Noch in ZAS</th>", $view);
        $this->assertStringContainsString("{{ \$z['besetzt'] }} / {{ \$z['gesucht'] }}", $view);
        $this->assertStringContainsString("\$z['gesucht'] > 0 && \$z['besetzt'] >= \$z['gesucht']", $view);
        $this->assertStringContainsString("(+{{ \$z['zugesagt'] - \$z['besetzt'] }})", $view);
        $this->assertStringNotContainsString("{{ \$z['zugesagt'] }} / {{ \$z['gesucht'] }}", $view);
        $this->assertStringContainsString("\$set('filter', '{{ \$wert }}')", $view);
    }

    public function test_inaktive_und_status_ma_sind_in_den_views_verdrahtet(): void
    {
        $create = self::datei('resources/views/livewire/dispo/jobs/create.blade.php');
        $show = self::datei('resources/views/livewire/dispo/jobs/show.blade.php');
        foreach ([$create, $show] as $view) {
            $this->assertStringContainsString("\$b['inaktiv'] > 0", $view);
            $this->assertStringContainsString('inaktiv (werden nicht angeschrieben)', $view);
            $this->assertStringContainsString('mit Status MA (brauchen neuen Vertrag)', $view);
        }
        $this->assertStringContainsString("\$zahlen['ohne_vertrag'] > 0", $create);
        $this->assertStringContainsString("\$wz['ohne_vertrag'] > 0", $show);
        $this->assertStringContainsString("\$info['ohne_vertrag']", $show);
        $this->assertStringContainsString('Status MA – braucht neuen Vertrag', $show);
    }

    /** Freigabe (Spec 2026-11-13 §6.4): Knoepfe nur fuer den Freigeber, Entscheidung im Dienst, Zaehler in Uebersicht und Sidebar. */
    public function test_freigabe_ist_in_show_index_und_sidebar_verdrahtet(): void
    {
        $src = self::datei('src/Livewire/Dispo/Jobs/Show.php');
        $this->assertStringContainsString('DispoJobFreigabe::freigeben($this->anfrage(), auth()->user(), $this->teamId())', $src);
        $this->assertStringContainsString('DispoJobFreigabe::ablehnen($this->anfrage(), auth()->user(), $this->ablehnGrund)', $src);
        $this->assertStringContainsString('DispoJobFreigabe::insPortal($this->anfrage(), $this->teamId(),', $src);
        $this->assertStringContainsString('DispoJobVersandweg::istFreigeber(RecApplicantSettings::getOrCreateForTeam($this->teamId()), auth()->user())', $src);
        $this->assertStringContainsString('$vorlagenProblem = $request->istPortal() ? null', $src, 'Vorlage nur im WhatsApp-Weg pruefen');

        $view = self::datei('resources/views/livewire/dispo/jobs/show.blade.php');
        $this->assertStringContainsString("'Mit der Freigabe gehen alle Wellen dieser Anfrage per WhatsApp raus, auch die automatischen Folgewellen. Welle 1 startet sofort an ' . \$freigabeN . '.'", $view);
        $this->assertStringContainsString('wire:click="freigeben" wire:confirm="{{ $freigabeText }}"', $view);
        $freigeberIf = strpos($view, '@if ($this->istFreigeber)');
        $this->assertNotFalse($freigeberIf);
        $this->assertLessThan(strpos($view, 'wire:click="freigeben"'), $freigeberIf, 'Knopf nur im Freigeber-Zweig');
        $this->assertLessThan(strpos($view, 'wire:click="ablehnen"'), $freigeberIf);
        $this->assertStringContainsString('>Stattdessen im Portal bereitstellen</button>', $view);
        $this->assertStringContainsString('@if ($offen && $darfSenden)', $view, '„Neue Welle“ erst nach der Freigabe');
        $this->assertStringContainsString("\$standVerb = \$istPortal ? 'im Portal bereitgestellt' : 'angeschrieben';", $view);
        $this->assertStringContainsString('· Weg: {{ $wegLabel }}', $view);

        $index = self::datei('src/Livewire/Dispo/Jobs/Index.php');
        $this->assertStringContainsString("'wartendFreigabe' => DispoJobFreigabe::wartend(\$this->teamId())", $index);
        $this->assertLessThan(strpos($index, "->orderByDesc('id')"), strpos($index, '->orderByRaw(\'CASE WHEN freigabe_pflicht'), 'wartende zuerst');
        $indexView = self::datei('resources/views/livewire/dispo/jobs/index.blade.php');
        $this->assertStringContainsString("{{ \$wartendFreigabe === 1 ? 'Anfrage wartet' : 'Anfragen warten' }} auf Freigabe", $indexView);
        $this->assertStringContainsString("\$statusText = 'wartet auf Freigabe';", $indexView);
        $this->assertStringContainsString("\$statusText = 'Freigabe abgelehnt';", $indexView);

        $sidebar = self::datei('resources/views/livewire/sidebar.blade.php');
        $this->assertStringContainsString('$dispoJobsFreigabe = \\Platform\\Recruiting\\Services\\Zas\\Dispo\\Jobs\\DispoJobFreigabe::wartend();', $sidebar);
        $this->assertStringContainsString('@if ($dispoJobsFreigabe > 0)', $sidebar);

        $create = self::datei('resources/views/livewire/dispo/jobs/create.blade.php');
        $this->assertStringContainsString("\$zahlenKopf = \$wegFreigabe ? 'Nach der Freigabe an' : 'Sendet jetzt an';", $create);
        $this->assertStringContainsString("\$wannKopf = \$wegFreigabe ? 'Wann senden (nach der Freigabe)?' : 'Wann senden?';", $create);
        $this->assertStringContainsString("\$jetztLabel = \$wegFreigabe ? 'Sofort nach der Freigabe' : 'Jetzt senden';", $create);
    }

    /** Gesamtpruefung 13.11.2026: I2 (Abbrechen erst nach Freigabe), I3 (kuenftiger Start im Dialog), Minor 1 (Weg nur wenn relevant). */
    public function test_show_kopf_abbrechen_und_dialog_nach_gesamtpruefung(): void
    {
        $view = self::datei('resources/views/livewire/dispo/jobs/show.blade.php');

        $this->assertStringContainsString("@if (\$w['wartet'] && \$darfSenden)", $view, 'Abbrechen-Link erst, wenn gesendet werden darf');
        $this->assertStringNotContainsString("@if (\$w['wartet'])\n", $view);

        $this->assertStringContainsString('$freigabeStart = $wartetFreigabe && $this->istFreigeber ? $this->startGeplant() : null;', $view);
        $this->assertStringContainsString("Welle 1 startet am '\n            . \$freigabeStart->format('d.m.') . ' um ' . \$freigabeStart->format('H:i') . ' Uhr an ' . \$freigabeN . '.';", $view);
        $this->assertLessThan(strpos($view, 'wire:confirm="{{ $freigabeText }}"'), strpos($view, '$freigabeStart = '));

        $this->assertStringContainsString('$wegZeigen = $istPortal || $anfrage->freigabe_beantragt_at !== null;', $view);
        $wegIf = strpos($view, '@if ($wegZeigen)');
        $this->assertNotFalse($wegIf);
        $this->assertLessThan(strpos($view, '· Weg: {{ $wegLabel }}'), $wegIf, 'Weg nur im @if');
    }
}
