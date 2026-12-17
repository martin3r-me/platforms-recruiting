<?php

namespace Platform\Recruiting\Tests\Unit;

use Illuminate\Filesystem\Filesystem;
use Illuminate\View\Compilers\BladeCompiler;
use PHPUnit\Framework\TestCase;

/**
 * Portal als App am Handy (Baustein D) — Verdrahtung und Texte der Pflicht-Seite. Was am echten Handy
 * passiert (Ablage, Benachrichtigung), ist hier NICHT belegt: das braucht den Gerätetest.
 */
class PortalAppPflichtWiringTest extends TestCase
{
    private function quelle(string $rel): string
    {
        return (string) file_get_contents(dirname(__DIR__, 2) . '/' . $rel);
    }

    private function seite(bool $duzen = true, string $appPflicht = 'pflicht', bool $pushAktiv = true, array $stempelZeilen = [], string $vapidPublic = 'BKtest'): string
    {
        $php = (new BladeCompiler(new Filesystem(), sys_get_temp_dir()))
            ->compileString($this->quelle('resources/views/livewire/public/_portal-app-pflicht.blade.php'));
        ob_start();
        (static function () use ($php, $duzen, $appPflicht, $pushAktiv, $stempelZeilen, $vapidPublic) {
            eval('?>' . $php);
        })();

        return (string) ob_get_clean();
    }

    public function test_die_seite_haengt_im_angemeldeten_portal_und_nur_bei_eingeschaltetem_schalter(): void
    {
        $shell = $this->quelle('resources/views/livewire/public/portal-shell.blade.php');
        $this->assertSame(1, preg_match("~@if \\(\\\$appPflicht !== 'aus'\\)\\s*@include\\('recruiting::livewire.public._portal-app-pflicht'\\)\\s*@endif~", $shell));
        // Der Melder („läuft als App“) steht am Ende der App-Karte, die immer im angemeldeten Portal hängt —
        // so kennt die Übersicht den Stand vorab.
        $this->assertStringContainsString("@include('recruiting::livewire.public._portal-app-karte')", $shell);
    }

    public function test_pflicht_seite_in_du_form_mit_ausweg(): void
    {
        $html = $this->seite();
        foreach ([
            'Leg dir das Portal als App aufs Handy',
            'Jetzt als App ablegen',
            'Geht bei mir nicht',
            'Ich finde das Symbol oder den Menüpunkt nicht',
            'Bei mir gibt es den Menüpunkt nicht',
            'Ich habe kein eigenes Handy dafür',
            'Etwas anderes',
            'Trotzdem weiter im Browser',
            'Zum Home-Bildschirm',
            'Öffne das Portal in Safari',
            'Du hast das Portal als App – öffne es am besten dort.',
        ] as $text) {
            $this->assertStringContainsString($text, $html, $text);
        }
        $this->assertStringNotContainsString('Ihnen', $html);
    }

    public function test_pflicht_seite_in_sie_form(): void
    {
        $html = $this->seite(false);
        foreach (['Legen Sie sich das Portal als App aufs Handy', 'Sie haben das Portal als App – öffnen Sie es am besten dort.', 'Öffnen Sie das Portal in Safari'] as $text) {
            $this->assertStringContainsString($text, $html, $text);
        }
        $this->assertStringNotContainsString('Leg dir', $html);
    }

    public function test_der_stand_kommt_vom_server_und_der_ausweg_ruft_den_server(): void
    {
        $html = $this->seite(true, 'hinweis');
        $this->assertStringContainsString("stand: 'hinweis'", $html);
        $this->assertStringContainsString('$wire.appGehtNicht(this.grund, this.geraet)', $html);
        // Durchgelassen wird VOR der Antwort des Servers: niemand wartet vor verschlossener Tür.
        $this->assertSame(1, preg_match('~weiter\(\)\s*\{\s*this\.durch = true;~', $html));
        // Nur für diesen Besuch: kein Merken im Browser-Speicher.
        $this->assertStringNotContainsString('localStorage', $html);
        $this->assertStringNotContainsString('sessionStorage', $html);
    }

    public function test_pflicht_nur_am_beruehrungsgeraet_ausserhalb_der_app(): void
    {
        $html = $this->seite();
        $this->assertStringContainsString("get zeigePflicht() { return this.stand === 'pflicht' && !this.einsatz && this.beruehrung && !this.alsApp && !this.durch; }", $html);
        $this->assertStringContainsString("get zeigeHinweis() { return this.stand === 'hinweis' && this.beruehrung && !this.alsApp && !this.hinweisWeg; }", $html);
    }

    public function test_benachrichtigungs_seite_nur_mit_push_dienst_und_mit_spaeter(): void
    {
        $mit = $this->seite(true, 'pflicht', true);
        $this->assertStringContainsString('Benachrichtigungen einschalten', $mit);
        $this->assertStringContainsString('Wir sagen dir Bescheid, wenn es neue Einsätze gibt oder du noch eingecheckt bist.', $mit);
        $this->assertStringContainsString('Später', $mit);
        $this->assertStringContainsString("new CustomEvent('rg-push-einschalten')", $mit);
        $this->assertStringContainsString('pushServer: true', $mit);
        // Ohne öffentlichen Schlüssel kann die Karte nicht einschalten — dann auch keine Seite dazu.
        $this->assertStringContainsString('pushServer: false', $this->seite(true, 'pflicht', true, [], ''));

        $ohne = $this->seite(true, 'pflicht', false);
        $this->assertStringContainsString('pushServer: false', $ohne);
        $this->assertStringNotContainsString('Wir sagen dir Bescheid, wenn es neue Einsätze gibt', $ohne);
    }

    /**
     * Prüf-Lauf 17.12. (im Browser gemessen): x-show nimmt beim Einblenden das eigene display weg — ein
     * Element mit x-show UND display:flex verliert Abstände und Zentrierung. Deshalb nie beides am selben Element.
     */
    public function test_kein_element_traegt_x_show_und_flex_zugleich(): void
    {
        $html = $this->seite();
        preg_match_all('~<[a-z0-9]+\b[^>]*\bx-show="[^"]*"[^>]*>~', $html, $m);
        $this->assertGreaterThan(10, count($m[0]));
        foreach ($m[0] as $tag) {
            $this->assertStringNotContainsString('display:flex', $tag, $tag);
        }
    }

    /** Prüf-Lauf 17.12.: am Einsatztag liegt nichts über der Stempel-Kachel — einchecken geht vor. */
    public function test_mit_stempel_zeile_kommt_die_pflicht_seite_nicht(): void
    {
        $this->assertStringContainsString('einsatz: false', $this->seite());
        $this->assertStringContainsString('einsatz: true', $this->seite(true, 'pflicht', true, [['id' => 1]]));
    }

    /** Prüf-Lauf 17.12.: wer die Karte früher weggeklickt hat, bekommt bei Pflicht trotzdem den Ablage-Knopf. */
    public function test_ablage_nachfrage_wird_bei_pflicht_auch_nach_wegklicken_aufgefangen(): void
    {
        $html = $this->seite();
        $this->assertStringContainsString('window.rgAppPflichtAn = true;', $html);
        $this->assertStringContainsString("window.addEventListener('beforeinstallprompt', (e) => { e.preventDefault(); window.rgInstallNachfrage = e; this.nachfrage = e; });", $html);
        $layout = $this->quelle('resources/views/layouts/portal.blade.php');
        $this->assertStringContainsString("if (!window.rgAppPflichtAn && localStorage.getItem('rg-portal-app-karte') === 'weg') { return; }", $layout);
        $karte = $this->quelle('resources/views/livewire/public/_portal-app-karte.blade.php');
        $this->assertStringContainsString("window.addEventListener('beforeinstallprompt', (e) => { if (this.weg && !this.pflichtAn) { return; }", $karte);
    }

    /** Prüf-Lauf 17.12.: scheitert das Einschalten, bleibt die Seite stehen und sagt es. */
    public function test_benachrichtigungs_seite_bleibt_bei_fehler_stehen(): void
    {
        $html = $this->seite();
        $this->assertStringContainsString('Das hat nicht geklappt. Versuch es bitte noch einmal.', $html);
        $this->assertStringContainsString("if (s === 'an' || s === 'abgelehnt') { this.pushSpaeter = true; }", $html);
        $this->assertStringContainsString("if (s === 'fehler' || s === 'aus') { this.pushFehler = true; }", $html);
        $this->assertSame(0, preg_match('~pushEinschalten\(\)\s*\{[^}]*pushSpaeter = true~', $html), 'nicht sofort wegblenden');
    }

    /** Prüf-Lauf 17.12.: „Benachrichtigungen an“ heißt gespeichertes Abo, nicht bloß erteilte Erlaubnis. */
    public function test_an_wird_nur_mit_gespeichertem_abo_gemeldet(): void
    {
        $karte = $this->quelle('resources/views/livewire/public/_portal-app-karte.blade.php');
        $this->assertStringNotContainsString("Notification.permission === 'granted' ? 'an'", $karte);
        $this->assertStringContainsString(".then((meins) => { if (meins === true) { this.push = 'an'; } this.meldeStand(); })", $karte);
        $this->assertSame(1, preg_match("~this\.push = 'aus';\s*this\.meldeStand\(\);\s*\} catch~", $karte), 'Ausschalten meldet');
        $this->assertSame(1, preg_match("~\} catch \(e\) \{\s*this\.push = 'fehler';\s*this\.meldeStand\(\);~", $karte), 'Fehler beim Einschalten meldet');
        $this->assertStringContainsString("var stand = s === 'an' ? 'an' : (s === 'abgelehnt' ? 'abgelehnt' : (s === 'aus' ? 'offen' : null));", $karte);
    }

    /**
     * Tour und App-Seite zugleich (17.12.): die Tour startet nicht unter der Seite, sondern sobald sie zu ist.
     */
    public function test_tour_wartet_bis_die_app_seite_zu_ist(): void
    {
        $html = $this->seite();
        $this->assertStringContainsString('var offen = this.zeigePflicht || this.zeigePush;', $html);
        $this->assertStringContainsString("if (war && !offen) { window.dispatchEvent(new Event('rg-tour-auto')); }", $html);
        $this->assertStringContainsString('x-effect="tourAbstimmen()"', $html);
        $tour = $this->quelle('resources/views/livewire/public/_portal-tour.blade.php');
        $this->assertStringContainsString("if (document.querySelector('.upload-overlay') || window.rgAppSeiteOffen === true) { return; }", $tour);
        $this->assertStringContainsString('@rg-tour-auto.window="autoStart(tab)"', $tour);
    }

    public function test_app_karte_laesst_bei_pflicht_den_ablage_teil_weg_und_hoert_auf_einschalten(): void
    {
        $karte = $this->quelle('resources/views/livewire/public/_portal-app-karte.blade.php');
        $this->assertStringContainsString("pflichtAn: @js((\$appPflicht ?? 'aus') !== 'aus')", $karte);
        $this->assertStringContainsString('get installTeil() { return !this.pflichtAn && !this.alsApp &&', $karte);
        $this->assertStringContainsString("window.addEventListener('rg-push-einschalten', () => { this.einschalten(); });", $karte);
        $this->assertStringContainsString("window.dispatchEvent(new CustomEvent('rg-push-stand', { detail: this.push }))", $karte);
    }

    public function test_melder_meldet_nur_aus_der_app(): void
    {
        $melder = $this->quelle('resources/views/livewire/public/_portal-app-karte.blade.php');
        $this->assertStringContainsString('if (!alsApp) { return; }', $melder);
        $this->assertStringContainsString('this.$wire.appStand(true, push)', $melder);
        $this->assertStringContainsString("window.addEventListener('rg-push-stand'", $melder);
    }
}
