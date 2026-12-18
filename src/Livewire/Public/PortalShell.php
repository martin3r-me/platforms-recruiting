<?php

namespace Platform\Recruiting\Livewire\Public;

use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Livewire\Attributes\Locked;
use Livewire\Attributes\On;
use Livewire\Component;
use Livewire\WithFileUploads;
use Platform\Core\Models\CoreLookup;
use Platform\Core\Services\ContextFileService;
use Platform\Recruiting\Models\RecContract;
use Platform\Recruiting\Models\RecEmployee;
use Platform\Recruiting\Models\RecPushAbo;
use Platform\Recruiting\Models\RecTrainingCertificate;
use Platform\Recruiting\Services\DokumentAutoZustellung;
use Platform\Recruiting\Services\OffenePunkte;
use Platform\Recruiting\Services\DokumentLeser;
use Platform\Recruiting\Services\DokumentUnterschrift;
use Platform\Recruiting\Services\VertragLeser;
use Platform\Recruiting\Support\DokumentKategorie;
use Platform\Recruiting\Support\DokumentStatus;
use Platform\Recruiting\Services\PersonSchwestern;
use Platform\Recruiting\Services\PersonScopeResolver;
use Platform\Recruiting\Services\PortalAuth;
use Platform\Recruiting\Services\PortalProfileWriter;
use Platform\Recruiting\Services\Push\PortalPush;
use Platform\Recruiting\Services\Push\PushAbos;
use Platform\Recruiting\Services\ProofReader;
use Platform\Recruiting\Services\ProofWriter;
use Platform\Recruiting\Support\PortalBoolValue;
use Platform\Recruiting\Support\PortalCompleteness;
use Platform\Recruiting\Support\PortalFieldAccess;
use Platform\Recruiting\Support\PortalFieldRelevance;
use Platform\Recruiting\Support\PortalGroupSummary;
use Platform\Recruiting\Support\PortalMandatory;
use Platform\Recruiting\Support\PersonDatensatz;
use Platform\Recruiting\Support\PortalSectionHints;
use Platform\Recruiting\Support\ProofChecklist;
use Platform\Recruiting\Support\ProofTypes;
use Platform\Recruiting\Support\ProofUploadRules;
use Platform\Recruiting\Support\TrainingCertificatePortalRows;
use Platform\Recruiting\Support\TrainingCertificateWaTemplate;

/**
 * Das neue Mitarbeiterportal — die Huelle.
 *
 * Vier Bereiche (Start / Einsaetze / Dokumente / Profil) hinter einer
 * Anmeldung. Die Optik ist der am 24.08.2026 abgenommene Entwurf
 * (resources/mockups/crew-portal.html), das Layout bringt dessen CSS mit.
 *
 * Diese Komponente ist bewusst duenn: sie klaert WER da ist (PortalAuth) und
 * WAS ansteht (ProofReader), alles Weitere haengt in den Bereichen. So kann
 * Canvas 68 die Anmeldung spaeter gegen Nummer+Passwort tauschen, ohne die
 * Bereiche anzufassen.
 *
 * Das alte EmployeePortal bleibt unberuehrt daneben stehen. Wer hier landet,
 * entscheidet rec_employees.portal_v2_since — gesetzt vom Kommando
 * recruiting:portal-umstellen. Ohne Stempel: 404, als gaebe es die Seite nicht.
 *
 * Sicherheit: dieselbe Lehre wie aus dem Auth-Bypass vom 09/2026 — alles, was
 * ueber Identitaet oder Zustand entscheidet, ist #[Locked]. $wire.set kommt
 * daran nicht vorbei.
 */
class PortalShell extends Component
{
    use WithFileUploads;

    #[Locked] public string $token = '';
    #[Locked] public ?int $employeeId = null;
    #[Locked] public string $state = 'unverified';
    #[Locked] public string $displayName = '';
    #[Locked] public string $initialen = '';
    #[Locked] public bool $duzen = true;
    /** Kurzmeldung der Stempel-Kachel (Spec 2026-11-16 §3); nur der Server setzt sie. */
    #[Locked] public ?string $stempelMeldung = null;

    /** Vorschuss (Markus/Clara 20.11.2026): Eingabe je Anstellung (Euro-Text) und Ergebnis der letzten Anforderung. */
    public array $vorschussEuro = [];
    #[Locked] public ?string $vorschussMeldung = null;

    /** Eingaben der Anmeldung — bewusst NICHT gesperrt, sie kommen ja vom Menschen. */
    public string $birthDate = '';
    public string $idLast4 = '';
    public string $fehler = '';

    /**
     * Eingaben des Upload-Formulars — ebenfalls NICHT gesperrt, der Mensch
     * waehlt Nachweisart, Datum und Datei ja selbst. Die Sicherheit steckt
     * nicht darin, dass diese Felder unveraenderlich waeren, sondern darin,
     * dass speichereNachweis() bei JEDEM Aufruf erneut ueber
     * berechtigterMitarbeiter() prueft, ob ueberhaupt geschrieben werden darf.
     */
    public ?string $uploadCode = null;
    public string $uploadGueltigBis = '';
    public $uploadDatei = null;
    /**
     * Zweite, OPTIONALE Datei fuer die vier zweiseitigen Arten (Ausweis,
     * Aufenthaltstitel, Arbeitsgenehmigung, Fiktionsbescheinigung). Welche das
     * sind, sagt der Katalog ueber die Zahl seiner Altspalten — zwei
     * Eintraege heissen Vorder- und Rueckseite. Ohne dieses Feld gab es fuer
     * die Rueckseite im neuen Portal gar keinen Weg, und das Doppelschreiben
     * loeschte sie bei jedem Upload (M1).
     */
    public $uploadDateiRueckseite = null;
    public string $uploadFehler = '';

    /**
     * Welche Gruppe gerade im Profil-Blatt offen ist.
     *
     * #[Locked], weil sie entscheidet, WELCHE Felder geschrieben werden --
     * dieselbe Lehre wie aus dem Auth-Bypass. Gesetzt wird sie nur von
     * oeffneGruppe(), und die prueft den Namen gegen die fuer DIESEN Menschen
     * sichtbaren Gruppen (R27/R29/R30). Die Gruppe "Arbeitgeber" (Markus
     * 24.09.2026) ist seit dem 25.09.2026 eine Gruppe wie jede andere --
     * speichereArbeitgeber() und ihre drei Formularfelder sind entfallen.
     */
    #[Locked] public ?string $profilGruppe = null;

    /**
     * Portal-Passwort zur Bestätigung einer neuen Bankverbindung (08.12.2026, IbanSelbstBestaetigung).
     * Lebt nur für EINE Anfrage: speichereGruppe() liest es und leert es sofort wieder, damit es nie im
     * Schnappschuss der Antwort steht. Nicht gesperrt — es kommt vom Menschen.
     */
    public string $profilPasswort = '';

    /**
     * Die Eingaben des offenen Profil-Blatts -- NICHT gesperrt, sie kommen
     * vom Menschen. Die Sicherheit sitzt in speichereGruppe() ueber
     * berechtigterMitarbeiter() und im Schnitt auf die offene Gruppe
     * (PortalProfileWriter::speichere()).
     */
    public array $profilWerte = [];

    /**
     * Welches Feld im offenen Blatt den Fokus bekommt -- gesetzt nur von
     * oeffneAngabe() (Klick in "Das fehlt noch"), reine Anzeigehilfe.
     * #[Locked], damit der Schnappschuss nur Werte traegt, die der Server
     * gesetzt hat.
     */
    #[Locked] public ?string $profilFokus = null;
    public string $profilFehler = '';
    public string $profilMeldung = '';

    /** Meldung, wenn das offene Blatt beim naechsten Klick nicht mehr sichtbar ist. Fuer jede unsichtbare ID gleich -- kein Existenz-Orakel. */
    public const MELDUNG_ZURUECKGEZOGEN = 'Dieses Dokument wurde zurückgezogen.';

    /**
     * Das offene Dokument-Blatt (Spec Dokumente §5.3). dokumentId ist die
     * Empfaenger-ID und bewusst NICHT #[Locked]: jede Aktion prueft sie bei
     * JEDEM Aufruf ueber DokumentLeser::empfaenger() gegen den Scope des
     * angemeldeten Menschen. Ein fremder Wert fuehrt zu nichts -- nicht zu
     * einem Fehler, sondern zu keiner Schreibung (Lehre aus dem Auth-Bypass).
     */
    public ?int $dokumentId = null;
    public bool $dokumentGelesen = false;
    public string $dokumentUnterschrift = '';
    public string $dokumentFehler = '';
    public string $dokumentMeldung = '';

    /** Bestaetigung nach einem Nachweis-Upload (Pilot-Review 28.10.: das Blatt schloss sich stumm). */
    public string $nachweisMeldung = '';

    /**
     * Infos (Spec 2026-10-16 §5.1/§5.2). Reiner Anzeige-Zustand, nichts davon
     * steht in der DB.
     *
     * infoKastenZu: "Schliessen" klappt den Kasten fuer diese Sitzung zu —
     * die Eingabe des Menschen, deshalb offen.
     * infoKastenIds: die Infos des Kastens, festgelegt EINMAL beim
     * Seitenaufbau (identitaetLaden, also mount mit gueltiger Sitzung oder
     * verify) und dort als gesehen gestempelt. Spaetere Renders stempeln
     * nichts: eine Info, die HR waehrend der Sitzung zustellt, bleibt
     * ungesehen, bis der naechste Seitenaufbau sie zeigt (Review Task 4, M1).
     * #[Locked], weil an ihr haengt, was als gesehen gilt; gelesen wird sie
     * trotzdem nur als Filter auf DokumentLeser::sichtbare().
     * infoOffen: die im Reiter aufgeklappte Info, nur von infoAufklappen()
     * nach der Scope-Pruefung gesetzt — #[Locked].
     */
    public bool $infoKastenZu = false;
    #[Locked] public array $infoKastenIds = [];
    #[Locked] public ?int $infoOffen = null;

    /**
     * Reiter beim Oeffnen (Spec 2026-11-13 §6.5, Push-Tipp): `?tab=jobs`
     * oeffnet „Einsätze“. Nur die vier bekannten Namen, sonst die
     * Startseite — nie der Rohwert der Adresse ins Alpine-x-data.
     * #[Locked], einmal in mount() gesetzt.
     */
    #[Locked] public string $startReiter = 'start';

    public const REITER = ['start', 'jobs', 'docs', 'me'];

    /**
     * Kurze Tour durch das Portal (Sebastian 11.12.2026). Freigegeben per
     * recruiting:portal-tour: dann steht im Profil „Kurze Tour ansehen“, und
     * solange sie nicht gesehen ist, startet sie einmal von selbst ($tourAuto).
     * #[Locked]: der Server entscheidet, nicht der Browser.
     */
    #[Locked] public bool $tourFreigegeben = false;
    #[Locked] public bool $tourAuto = false;

    /**
     * Portal als App am Handy (Check-in-Nachbesserungen 12/2026, Baustein D): aus | pflicht | hinweis |
     * frei (PortalAppRegel::stand). #[Locked]: der Server entscheidet. Ob das Geraet ein Handy ist und
     * ob das Portal gerade als App laeuft, weiss nur der Browser — er zeigt die Seite entsprechend.
     */
    #[Locked] public string $appPflicht = 'aus';

    /** Request-Cache fuer lookupOptionen() -- ein Lookup wird pro Aufruf hoechstens einmal gelesen. */
    private array $lookupCache = [];

    public function mount(string $token, PortalAuth $auth): void
    {
        $this->token = $token;
        $this->startReiter = self::startReiter(app()->bound('request') ? request()->query('tab') : null);

        $employee = $auth->employeeForToken($token);

        // Kein Mitarbeiter ODER noch nicht umgestellt: die Seite existiert
        // fuer diesen Menschen schlicht nicht. Bewusst 404 und nicht
        // „noch nicht freigeschaltet" — das waere eine Auskunft darueber,
        // dass es den Token gibt.
        if (!$employee || $employee->portal_v2_since === null) {
            abort(404);
        }

        $this->employeeId = $employee->id;
        $this->duzen      = $employee->usesInformalAddress();

        if ($auth->isLocked($employee)) {
            $this->state = 'gesperrt';

            return;
        }

        if (PortalAuth::sitzungGueltig((int) $employee->id)) {
            $this->identitaetLaden($employee);
            $this->state = 'verified';

            return;
        }

        $this->state = $auth->isRateLimited($token) ? 'rateLimited' : 'unverified';

        // KONTO-INHABER GEHOEREN AUF DIE KONTO-ANMELDUNG (Canvas 68, Spec 2.2:
        // "WhatsApp-Knoepfe fuehren zur Login-Seite und nach dem Passwort
        // direkt zum Ziel"). Saemtliche Portal-WhatsApps tragen den Token-
        // Link; wer ein Konto eingerichtet hat, soll dort nicht die alte
        // Abfrage sehen, sondern Nummer + Passwort — und danach genau hier
        // wieder landen, mitsamt Query (Sprung zum offenen Punkt).
        //
        // NUR aus 'unverified': gesperrt und rate-limitiert bleiben, wie sie
        // sind, und eine gueltige Sitzung ist oben schon abgebogen. Genau
        // das schliesst den Kreis aus: KontoAnmelden oeffnet die Sitzung fuer
        // alle aktiven Anstellungen der Person, beim Ruecksprung greift
        // sitzungGueltig() oben, und dieser Zweig wird nicht mehr erreicht.
        //
        // WAS DER REDIRECT VERRAET: dass es zu diesem Token ein Konto gibt.
        // Der Token selbst ist das Geheimnis — wer ihn hat, sieht ohnehin
        // die Anmeldung dieses Menschen. Das ist hingenommen. Ins Log kommt
        // hier nichts: die Adressen tragen den Token.
        if ($this->state === 'unverified' && $auth->kontoOeffnetAnstellung($employee)) {
            $this->redirect(route('recruiting.public.konto', ['weiter' => $this->ruecksprungZiel($token)]));
        }
    }

    /**
     * Wohin die Konto-Anmeldung nach dem Passwort zurueckspringt: diese
     * Seite, als Pfad OHNE Schema und Host — KontoAnmelden::erlaubtesZiel()
     * verwirft jede Adresse mit Host, eine volle URL kaeme dort also nie an.
     * Der Pfad kommt aus der Route und nicht aus der Anfrage, damit der Token
     * genau so drinsteht, wie zieltAufEigenenToken() ihn sucht. Die Query
     * faehrt unveraendert mit.
     */
    private function ruecksprungZiel(string $token): string
    {
        $ziel = route('recruiting.public.portal-shell', ['token' => $token], false);
        $query = (string) request()->getQueryString();

        return $query !== '' ? $ziel . '?' . $query : $ziel;
    }

    public function verify(PortalAuth $auth): void
    {
        if ($this->state !== 'unverified') {
            return;
        }

        $employee = $auth->employeeForToken($this->token);
        if (!$employee || $employee->id !== $this->employeeId || $employee->portal_v2_since === null) {
            // Auch die Weiche gilt weiter: wird der Pilot waehrend einer
            // offenen Anmeldeseite zurueckgenommen, endet der Versuch hier.
            $this->state = 'weg';

            return;
        }

        // Erneut pruefen — zwischen mount() und verify() koennen Minuten
        // liegen, und der Eskalations-Cron laeuft unabhaengig vom Request.
        // Dieser Waechter stand schon im alten Portal; beim Herausloesen der
        // Anmeldeschicht ist er zunaechst verlorengegangen.
        if ($auth->isLocked($employee)) {
            $this->state = 'gesperrt';

            return;
        }

        // Leere Eingaben kosten keinen Versuch. Ueber die Oberflaeche sind sie
        // durch `required` kaum zu treffen, ueber $wire.call('verify') aber
        // trivial — fuenf Leeraufrufe wuerden den Token 15 Minuten sperren.
        if (trim($this->birthDate) === '' || trim($this->idLast4) === '') {
            $this->fehler = 'Bitte beide Felder ausfüllen.';

            return;
        }

        $ergebnis = $auth->attempt($employee, $this->token, $this->birthDate, $this->idLast4);

        if ($ergebnis['status'] === PortalAuth::OK) {
            // Neue Sitzungskennung (Session Fixation), CSRF-Token bleibt.
            PortalAuth::erneuereSitzungskennung();
            session()->put(PortalAuth::sessionKey($employee->id), PortalAuth::anmeldeWert());

            // Denselben Stempel wie das alte Portal setzen — an ihm haengt die
            // Frage „wer nutzt das Portal ueberhaupt?", mit der die Groesse
            // der Umstellung bestimmt wird. Ueber den Query Builder, damit
            // kein Modell-Ereignis und damit kein Export-Marker entsteht.
            DB::table('rec_employees')->where('id', $employee->id)
                ->update(['portal_verified_at' => now()]);

            $this->identitaetLaden($employee);
            $this->state = 'verified';
            $this->fehler = '';
            $this->birthDate = '';
            $this->idLast4 = '';

            return;
        }

        if ($ergebnis['status'] === PortalAuth::GESPERRT) {
            $this->state = 'rateLimited';
            $this->fehler = '';

            return;
        }

        $this->fehler = $this->duzen
            ? "Das passt noch nicht zusammen. Du hast noch {$ergebnis['verbleibend']} Versuche."
            : "Das passt noch nicht zusammen. Sie haben noch {$ergebnis['verbleibend']} Versuche.";
        $this->idLast4 = '';
    }

    /**
     * Abmelden. Wichtig auf geteilten Geraeten: ohne das bleibt der Naechste,
     * der den Link oeffnet, angemeldet — und weil beide Portale sich den
     * Sitzungsschluessel teilen, auch gleich im alten.
     *
     * Kam die Sitzung aus dem KONTO (Demo-Fund 13.10.), endet die ganze
     * Konto-Anmeldung — alle Anstellungen, die sie geoeffnet hat, nach
     * derselben Regel wie KontoAnmelden::abmelden() — und es geht zurueck
     * auf die Konto-Anmeldung statt vor die alte Token-Maske.
     */
    public function logout(): void
    {
        $kontoAnmeldung = null;

        if ($this->employeeId !== null) {
            $kontoAnmeldung = PortalAuth::kontoAnmeldungVon($this->employeeId);
            if ($kontoAnmeldung !== null) {
                PortalAuth::beendeKontoAnmeldung($kontoAnmeldung);
            }
            session()->forget(PortalAuth::sessionKey($this->employeeId));
        }

        $this->state = 'unverified';
        $this->displayName = '';
        $this->initialen = '';
        $this->fehler = '';
        $this->birthDate = '';
        $this->idLast4 = '';
        // Offene Gruppe/Dokument tragen Daten in den Snapshot — mit weg.
        $this->profilGruppe = null;
        $this->profilWerte = [];
        $this->dokumentId = null;

        if ($kontoAnmeldung !== null) {
            $this->redirect(route('recruiting.public.konto'));
        }
    }

    /**
     * Eine Aufgabe antippen — oeffnet das Formular fuer genau diese Art.
     *
     * Unbekannte Codes (kaputter Link, veraltetes Snapshot) fuehren still ins
     * Leere statt in einen Fehler: $uploadCode bleibt null, das Formular
     * zeigt sich nicht.
     */
    public function oeffneUpload(string $code): void
    {
        $this->uploadCode = ProofTypes::exists($code) ? $code : null;
        $this->nachweisMeldung = '';
        $this->uploadGueltigBis = '';
        $this->uploadDatei = null;
        $this->uploadDateiRueckseite = null;
        $this->uploadFehler = '';
    }

    /** Das Formular schliessen, ohne zu speichern — z. B. „Abbrechen". */
    public function schliesseUpload(): void
    {
        $this->uploadCode = null;
        $this->uploadGueltigBis = '';
        $this->uploadDatei = null;
        $this->uploadDateiRueckseite = null;
        $this->uploadFehler = '';
    }

    /**
     * Den Nachweis speichern.
     *
     * berechtigterMitarbeiter() ist hier keine Formalitaet: sie ist der
     * einzige Grund, warum $wire.call('speichereNachweis') ohne Anmeldung
     * (state manipuliert, Anmeldung nie erfolgt) ins Leere laeuft.
     */
    public function speichereNachweis(): void
    {
        $employee = $this->berechtigterMitarbeiter();
        if ($employee === null || $this->uploadCode === null) {
            return;
        }

        $fehler = ProofUploadRules::pruefeDatum(
            $this->uploadCode,
            $this->uploadGueltigBis,
            now()->toDateString(),
            $this->duzen,
        );
        if ($fehler !== null) {
            $this->uploadFehler = $fehler;

            return;
        }

        $dateiRegel = 'file|mimes:' . implode(',', ProofUploadRules::MIME_TYPES)
            . '|max:' . ProofUploadRules::MAX_KB;

        try {
            $this->validate([
                'uploadDatei' => 'required|' . $dateiRegel,
                // Die Rueckseite ist freiwillig — aber wenn eine kommt, gelten
                // dieselben Regeln. „nullable" statt „required".
                'uploadDateiRueckseite' => 'nullable|' . $dateiRegel,
            ]);
        } catch (\Illuminate\Validation\ValidationException $e) {
            // Livewire legt die Meldung in die Fehler-Ablage, die diese
            // Ansicht aber nirgends anzeigt (nur $uploadFehler) — ohne den
            // Fang saehe der Mensch gar nichts, das Fenster bliebe stumm offen.
            $this->uploadFehler = 'Diese Datei können wir nicht annehmen. Erlaubt sind '
                . 'Fotos und PDF bis ' . (int) round(ProofUploadRules::MAX_KB / 1024) . ' MB.';

            return;
        }

        try {
            $ergebnis = app(ContextFileService::class)->uploadForContext(
                $this->uploadDatei, 'rec_employee', $employee->id,
                ['team_id' => $employee->team_id, 'user_id' => null],
            );

            // Beide Dateien VOR dem Schreiben hochladen: sonst haette der
            // Nachweis eine Vorderseite und die Rueckseite fehlte stumm.
            $ergebnisRueckseite = $this->uploadDateiRueckseite !== null
                ? app(ContextFileService::class)->uploadForContext(
                    $this->uploadDateiRueckseite, 'rec_employee', $employee->id,
                    ['team_id' => $employee->team_id, 'user_id' => null],
                )
                : null;
        } catch (\Throwable $e) {
            $this->uploadFehler = $this->duzen
                ? 'Das Hochladen hat nicht geklappt. Bitte versuch es noch einmal.'
                : 'Das Hochladen hat nicht geklappt. Bitte versuchen Sie es noch einmal.';
            report($e);

            return;
        }

        app(ProofWriter::class)->store($employee, $this->uploadCode, [
            'file_id'      => (int) $ergebnis['id'],
            // null heisst hier ausdruecklich „keine Aussage" — ProofWriter
            // laesst eine vorhandene Rueckseite dann in Ruhe (M1).
            'file_back_id' => $ergebnisRueckseite !== null ? (int) $ergebnisRueckseite['id'] : null,
            'valid_until'  => ProofTypes::hasExpiry($this->uploadCode) ? $this->uploadGueltigBis : null,
            'uploaded_via' => 'employee',
        ]);

        $this->uploadCode = null;
        $this->uploadDatei = null;
        $this->uploadDateiRueckseite = null;
        $this->uploadGueltigBis = '';
        $this->uploadFehler = '';
        $this->nachweisMeldung = $this->duzen
            ? 'Danke, dein Nachweis ist angekommen.'
            : 'Danke, Ihr Nachweis ist angekommen.';
    }

    /**
     * Eine Profil-Gruppe antippen -- oeffnet das Blatt fuer genau diese
     * Gruppe und belegt es mit dem aktuellen Stand vor.
     *
     * Unbekannte oder gerade nicht sichtbare Namen (kaputter Link, HR hat
     * waehrenddessen den Status geaendert, oder die Non-EU-Gruppe ist fuer
     * DIESEN Menschen gar keine) fuehren still ins Leere -- $profilGruppe
     * bleibt null, das Blatt zeigt sich nicht (R27/R29/R30).
     */
    public function oeffneGruppe(string $gruppe): void
    {
        $this->nachweisMeldung = '';
        $this->profilFokus = null;
        $this->profilFehler = '';
        $this->profilMeldung = '';
        $this->profilGruppe = null;
        $this->profilWerte = [];

        $employee = $this->berechtigterMitarbeiter();
        if ($employee === null) {
            return;
        }

        $gruppen = $employee->editableFieldGroups();
        $sichtbar = PortalFieldAccess::sichtbareGruppen(
            $gruppen,
            $this->datensatzWerte($employee, $gruppen),
            [],   // beim Oeffnen gibt es noch keine Formulareingaben
        );
        if (!array_key_exists($gruppe, $sichtbar)) {
            return;   // kaputter Link, veraltetes Snapshot -- still ins Leere
        }

        $this->profilGruppe = $gruppe;
        foreach ($sichtbar[$gruppe] as $schluessel => $meta) {
            if (($meta['type'] ?? 'text') === 'file') {
                continue;   // Dateien laufen ueber das Nachweis-Blatt (R20/E8)
            }
            if (ProofTypes::istAblaufSpalte($schluessel)) {
                continue;   // F4: das Ablaufdatum gehoert dem Nachweis, nur lesbar
            }
            $this->profilWerte[$schluessel] = $this->formularwert($employee, $schluessel);
        }
    }

    /**
     * Eine offene Angabe aus "Das fehlt noch" antippen (13.10.2026) --
     * fuehrt DIREKT in das Fenster, in dem sie ausgefuellt wird, ohne
     * Umweg ueber den Profil-Reiter. Der Mensch bleibt auf Start; beide
     * Blaetter stehen ausserhalb der Reiter.
     *
     * Kein zweiter Weg: die Gruppe des Felds kommt aus derselben Quelle wie
     * bei oeffneGruppe() (editableFieldGroups), das Oeffnen selbst --
     * samt Anmelde- und Sichtbarkeitspruefung -- macht oeffneGruppe().
     * Haengt die Angabe an einem Nachweis (Datei-Feld oder sein
     * Ablaufdatum, z. B. der Ersthelfer-Schein), oeffnet oeffneUpload()
     * das Nachweis-Blatt. Unbekannte Felder laufen still ins Leere.
     */
    public function oeffneAngabe(string $feld): void
    {
        $this->profilFokus = null;
        $employee = $this->berechtigterMitarbeiter();
        if ($employee === null) {
            return;
        }

        foreach ($employee->editableFieldGroups() as $gruppe => $felder) {
            if (!array_key_exists($feld, $felder)) {
                continue;
            }

            $nachweis = ($felder[$feld]['type'] ?? 'text') === 'file'
                ? ProofTypes::codeForLegacyColumn($feld)
                : $this->nachweisZumAblaufdatum($feld);
            if ($nachweis !== null) {
                $this->oeffneUpload($nachweis);

                return;
            }
            if (($felder[$feld]['type'] ?? 'text') === 'file') {
                return;   // Datei ohne Nachweisart: kein Blatt, das sie aufnimmt
            }

            $this->oeffneGruppe((string) $gruppe);
            if ($this->profilGruppe !== null && array_key_exists($feld, $this->profilWerte)) {
                $this->profilFokus = $feld;
            }

            return;
        }
    }

    /** Nachweisart, der dieses Ablaufdatum gehoert (F4), sonst null. */
    private function nachweisZumAblaufdatum(string $feld): ?string
    {
        if (!ProofTypes::istAblaufSpalte($feld)) {
            return null;
        }
        foreach (ProofTypes::all() as $code) {
            if (ProofTypes::legacyExpiryColumn($code) === $feld) {
                return $code;
            }
        }

        return null;
    }

    /** Das Profil-Blatt schliessen, ohne zu speichern -- z. B. „Abbrechen". */
    public function schliesseGruppe(): void
    {
        $this->profilFokus = null;
        $this->profilGruppe = null;
        $this->profilWerte = [];
        $this->profilPasswort = '';
        $this->profilFehler = '';
        $this->profilMeldung = '';
    }

    public function oeffneDokument(int $recipientId): void
    {
        $this->nachweisMeldung = '';
        $this->dokumentFehler = '';
        $this->dokumentMeldung = '';
        $this->dokumentGelesen = false;
        $this->dokumentUnterschrift = '';
        $this->dokumentId = null;

        $employee = $this->berechtigterMitarbeiter();
        $z = $employee ? app(DokumentLeser::class)->empfaenger($employee, $recipientId) : null;
        if ($z === null) {
            return;
        }

        app(DokumentUnterschrift::class)->oeffnen($z);
        $this->dokumentId = (int) $z->id;
    }

    /**
     * Klick auf einen offenen Punkt 'vertrag:<id>' (Spec Vertrag aus der Akte
     * §2.5). Die ID kommt aus dem Browser — signierLink() prueft sie gegen die
     * Vertraege DIESER Person; eine fremde ID fuehrt nirgendwohin.
     */
    public function oeffneVertrag(int $vertragId): void
    {
        $employee = $this->berechtigterMitarbeiter();
        $link = $employee ? app(VertragLeser::class)->signierLink($employee, $vertragId) : null;
        if ($link === null) {
            return;
        }

        $this->redirect($link);
    }

    public function infosSchliessen(): void
    {
        $this->infoKastenZu = true;
    }

    /**
     * Klick auf eine Info im Reiter: klappt sie inline auf (kein Download,
     * keine neue Seite) und setzt first_viewed_at, falls leer (§5.2). Die ID
     * geht wie bei oeffneDokument() ueber DokumentLeser::empfaenger() gegen
     * den Scope; PDF-Zeilen werden hier nicht gesehen, die laufen ueber das
     * Dokument-Blatt.
     */
    public function infoAufklappen(int $recipientId): void
    {
        $employee = $this->berechtigterMitarbeiter();
        $z = $employee ? app(DokumentLeser::class)->empfaenger($employee, $recipientId) : null;
        if ($z === null || !DokumentKategorie::istText((string) $z->document->category)) {
            $this->infoOffen = null;

            return;
        }

        app(DokumentUnterschrift::class)->oeffnen($z);
        $this->infoOffen = $this->infoOffen === (int) $z->id ? null : (int) $z->id;
    }

    public function schliesseDokument(): void
    {
        $this->dokumentId = null;
        $this->dokumentGelesen = false;
        $this->dokumentUnterschrift = '';
        $this->dokumentFehler = '';
    }

    public function bestaetigeDokument(): void
    {
        $z = $this->eigeneZustellung();
        if ($z === null) {
            return;
        }
        $fehler = app(DokumentUnterschrift::class)->bestaetigen($z, $this->dokumentGelesen, $this->duzen);
        $this->dokumentAbschliessen($fehler, $this->duzen ? 'Danke, wir haben deine Bestätigung.' : 'Danke, wir haben Ihre Bestätigung.');
    }

    public function unterschreibeDokument(): void
    {
        $z = $this->eigeneZustellung();
        if ($z === null) {
            return;
        }
        $fehler = app(DokumentUnterschrift::class)->unterschreiben($z, $this->dokumentGelesen, (string) $this->dokumentUnterschrift, $this->duzen);
        $this->dokumentAbschliessen($fehler, $this->duzen ? 'Danke, deine Unterschrift ist gespeichert.' : 'Danke, Ihre Unterschrift ist gespeichert.');
    }

    /**
     * Die Zustellung zur dokumentId -- nur wenn sie dem angemeldeten Menschen
     * gehoert; sonst schliesst sich das Blatt. War ein Blatt offen und die
     * Zeile ist nicht mehr sichtbar (HR hat zurueckgezogen, waehrend es offen
     * war), sagt eine Meldung das an der Stelle, wo das Blatt war (Spec §10
     * "Zurueckgezogen waehrend Ansicht", Final-Review Fund 6).
     */
    private function eigeneZustellung(): ?\Platform\Recruiting\Models\RecDocumentRecipient
    {
        $employee = $this->berechtigterMitarbeiter();
        $warOffen = $this->dokumentId !== null;
        $z = ($employee !== null && $warOffen)
            ? app(DokumentLeser::class)->empfaenger($employee, (int) $this->dokumentId)
            : null;
        if ($z === null) {
            $this->schliesseDokument();
            if ($warOffen && $employee !== null) {
                $this->dokumentMeldung = self::MELDUNG_ZURUECKGEZOGEN;
            }
        }

        return $z;
    }

    private function dokumentAbschliessen(?string $fehler, string $meldung): void
    {
        if ($fehler !== null) {
            $this->dokumentFehler = $fehler;

            return;
        }
        $this->schliesseDokument();
        $this->dokumentMeldung = $meldung;
    }

    /** @return list<array> Form von DokumentLeser::fuerMitarbeiter() */
    private function mitarbeiterDokumente(RecEmployee $employee): array
    {
        return app(DokumentLeser::class)->fuerMitarbeiter($employee);
    }

    /** @return ?array{recipient_id:int, title:string, action:string, status:string, download_url:string, gesehen:bool, erledigt:bool} */
    private function dokumentBlatt(RecEmployee $employee): ?array
    {
        if ($this->dokumentId === null) {
            return null;
        }
        $z = app(DokumentLeser::class)->empfaenger($employee, (int) $this->dokumentId);
        if ($z === null) {
            return null;
        }
        $aktion = (string) $z->document->action;

        return [
            'recipient_id' => (int) $z->id,
            'title'        => (string) $z->document->title,
            'action'       => $aktion,
            'status'       => DokumentStatus::fuer($z->zeitstempel(), $aktion),
            'download_url' => route('recruiting.public.dokument', ['uuid' => $z->uuid]),
            'gesehen'      => $z->first_viewed_at !== null,
            'erledigt'     => DokumentStatus::istErledigt($z->zeitstempel(), $aktion),
        ];
    }

    /**
     * Die offene Gruppe speichern -- UEBER DEN GEMEINSAMEN SCHREIBWEG
     * (PortalProfileWriter, also ueber Eloquent), NICHT ueber den Query
     * Builder. Gilt seit 25.09.2026 fuer JEDE Gruppe, nicht mehr nur fuer den
     * Arbeitgeber:
     *
     *  - der Query Builder unterschlaegt den LOHN-TRIGGER: is_main_employer
     *    steht in RecApplicantSettings::DEFAULT_SETTINGS
     *    ['employee_payroll_tracked_fields'] -- an der Angabe haengt die
     *    Steuerklasse. Das alte Portal meldet den Wechsel ans Lohnbuero, ein
     *    Query-Builder-Schreibweg wuerde das verschweigen.
     *  - der ZAS-Schutz bleibt trotzdem: die fuenf Spalten mit Marker-VERBOT
     *    (is_main_employer, other_employer, phone,
     *    erstbescheinigung_file_id, first_aider_certificate_file_id) fehlen
     *    schlicht in RecEmployeeExportObserver::RELEVANT_EMPLOYEE_FIELDS.
     *    Gemessen wird das am Ergebnis (PortalProfileWriterTest), nicht an
     *    der Schreibart.
     *    (Nachtrag 12.10.2026: is_main_employer/other_employer stehen seit
     *    30.09.2026 doch in RELEVANT_EMPLOYEE_FIELDS. Die Regel zwischen zwei
     *    Anstellungen — Markus 12.10., E7/E8 — haengt am selben Eloquent-
     *    Speichern: AnstellungsRegeln im Beobachter, Query-Builder mit
     *    ausdruecklichem Marker UND Lohn-Eintrag, also ohne diese Falle.)
     *
     * berechtigterMitarbeiter() ist auch hier keine Formalitaet: ohne
     * gueltige Anmeldung laeuft $wire.call('speichereGruppe') ins Leere,
     * genau wie bei speichereNachweis().
     *
     * Die Waechter kommen mit dem Schreibweg (PortalProfileGuards) -- seit
     * C1 (Fixrunde 1, Ruling des Koordinators) aber nur noch mit der
     * REICHWEITE der offenen Gruppe, nicht mehr alle drei unabhaengig davon.
     * Vorher blockte eine fehlende Angabe aus einer FREMDEN Gruppe (z. B.
     * Staatsangehoerigkeit) jedes Speichern, auch Bankdaten oder
     * Hemdgroesse -- bei zwei gleichzeitig fehlenden Pflichtangaben ein
     * echter Ping-Pong-Deadlock (siehe PortalProfileGuards-Docblock). Der
     * gruppenlose Pfad dieses Schreibwegs (Vollspeicherung ohne Gruppe)
     * bleibt unveraendert bei allen drei Waechtern -- RICHTIGSTELLUNG
     * (Fixrunde 2, 26.09.2026): das ist NICHT dasselbe wie EmployeePortal::
     * saveAll(). Das alte Portal ruft PortalProfileWriter/PortalProfileGuards
     * gar nicht auf, es hat seine eigene, unberuehrte Kaskade; der
     * gruppenlose Pfad hier hat aktuell keinen Produktionsaufrufer. Ein
     * Waechterfehler haelt das Blatt OFFEN, OHNE die Eingaben neu zu laden --
     * sie bleiben stehen
     * (EmployeePortal.php:288).
     */
    public function speichereGruppe(): void
    {
        // Das Passwort lebt nur in dieser Anfrage — vor allem anderen lesen und leeren.
        $passwort = $this->profilPasswort;
        $this->profilPasswort = '';

        $employee = $this->berechtigterMitarbeiter();
        if ($employee === null || $this->profilGruppe === null) {
            return;
        }

        // Neue Bankverbindung (08.12.2026): Wer ein Konto mit Passwort hat, bestätigt eine GEÄNDERTE IBAN mit
        // seinem Passwort — dafür gilt sie beim Vorschuss sofort als vertraut (keine Frist, kein Freigeber).
        // Ohne Konto (Anmeldung über den Link) oder mit frisch gesetztem Passwort bleibt alles wie bisher:
        // speichern ja, vertraut erst nach der Frist. Bestätigt wird NUR eine IBAN, die dieses Speichern ändert
        // — ein (vom Browser) mitgeschicktes Passwort macht eine schon eingetragene IBAN nicht vertraut.
        $bestaetigung = app(\Platform\Recruiting\Services\Vorschuss\IbanSelbstBestaetigung::class);
        $blattWerte = array_intersect_key($this->profilWerte, $employee->editableFieldGroups()[$this->profilGruppe] ?? []);
        $ibanNeu = $bestaetigung::aendertIban($employee, $blattWerte);
        $bestaetigteIban = '';
        if ($ibanNeu && $bestaetigung->kannBestaetigen($employee, now())) {
            $status = $bestaetigung->pruefe($employee, $passwort);
            if ($status !== $bestaetigung::OK) {
                $this->profilFehler = $bestaetigung::fehlerText($status, $this->duzen);
                $this->profilMeldung = '';

                return;
            }
            $bestaetigteIban = $bestaetigung::ibanAus($blattWerte);
        }

        $ergebnis = app(PortalProfileWriter::class)
            ->speichere($employee, $this->profilWerte, $this->profilGruppe, $this->duzen);

        if (!$ergebnis['ok']) {
            // Blatt bleibt offen, Eingaben bleiben stehen.
            $this->profilFehler = (string) $ergebnis['fehler'];
            $this->profilMeldung = '';

            return;
        }

        if ($bestaetigteIban !== '') {
            // Erst NACH dem Speichern, und nur wo die bestätigte IBAN wirklich steht (vermerke prüft das je Akte).
            try {
                $bestaetigung->vermerke($employee->fresh() ?? $employee, $bestaetigteIban, now());
            } catch (\Throwable $ex) {
                // Die Angabe ist gespeichert; ohne Vermerk gilt schlicht die Frist. Kein Fehler für den Menschen.
                report($ex);
            }
        }

        $this->profilFehler = '';
        $this->profilMeldung = (string) $ergebnis['meldung'];
        $this->profilFokus = null;
        $this->profilGruppe = null;
        $this->profilWerte = [];
    }

    /**
     * Zeigt das offene Blatt das Passwort-Feld zur Bestätigung der Bankverbindung? Nur wenn es die IBAN trägt
     * und der Mensch sie mit seinem Passwort bestätigen kann. Die Pflicht selbst entscheidet speichereGruppe().
     */
    public function ibanPasswortFeld(): bool
    {
        $employee = $this->berechtigterMitarbeiter();
        if ($employee === null || $this->profilGruppe === null) {
            return false;
        }
        if (!array_key_exists('iban', $employee->editableFieldGroups()[$this->profilGruppe] ?? [])) {
            return false;
        }

        return app(\Platform\Recruiting\Services\Vorschuss\IbanSelbstBestaetigung::class)->kannBestaetigen($employee, now());
    }

    /**
     * Das Passwort lebt nur in der Anfrage, die es mitbringt: nach JEDER Anfrage geleert, damit es in keinem
     * Schnappschuss steht — auch wenn eine andere Aktion als speichereGruppe() dazwischenkommt.
     */
    public function dehydrate(): void
    {
        $this->profilPasswort = '';
    }

    /**
     * Lookup-Optionen ['value' => 'label'] fuer einen Lookup-Namen -- das
     * Blade ruft sie beim Rendern des offenen Blatts. Request-Cache je
     * Lookup-Name, unbekannter/gescheiterter Lookup gibt ein leeres Array
     * (wie EmployeePortal::lookupOptionsFor()).
     *
     * @return array<string,string>
     */
    public function lookupOptionen(string $lookup): array
    {
        if (!isset($this->lookupCache[$lookup])) {
            try {
                $eintrag = CoreLookup::where('name', $lookup)->first();
                $this->lookupCache[$lookup] = $eintrag ? $eintrag->getOptionsArray() : [];
            } catch (\Throwable) {
                $this->lookupCache[$lookup] = [];
            }
        }

        return $this->lookupCache[$lookup];
    }

    /**
     * Anzeigename einer Profil-Gruppe. Der Schluessel bleibt (er ist
     * Kennung in oeffneGruppe, Tests und der HR-Akte); nur der sichtbare
     * Titel bekommt seine Umlaute (Pilot-Review 28.10.2026).
     */
    public static function gruppenTitel(string $gruppe): string
    {
        return match ($gruppe) {
            'Persoenliches' => 'Persönliches',
            default         => $gruppe,
        };
    }

    /**
     * Lohnrelevante Angaben (IBAN, Steuer-ID ...) als Zeilen fuer „Das fehlt
     * noch“ — dieselben Punkte, die die WhatsApp-Lohn-Liste nennt (Pilot-
     * Review 28.10.2026). Bisher nur im Start-Kasten, und nur wenn alle
     * Nachweise da waren. Was schon als Pflichtangabe dasteht, kommt nicht
     * doppelt.
     *
     * @param array<string, string> $lohnFehlt Feld => Beschriftung (LohnrelevanteFelder::fehlend)
     * @param list<array{feld:string}> $pflichtAufgaben
     * @return list<array{feld:string, label:string, text:string}>
     */
    public static function lohnAufgaben(array $lohnFehlt, array $pflichtAufgaben, bool $duzen): array
    {
        $schonDa = array_column($pflichtAufgaben, 'feld');
        $zeilen = [];
        foreach ($lohnFehlt as $feld => $label) {
            if (in_array($feld, $schonDa, true)) {
                continue;
            }
            $zeilen[] = [
                'feld'  => (string) $feld,
                'label' => (string) $label,
                'text'  => $duzen ? 'Für deine Abrechnung nötig' : 'Für Ihre Abrechnung nötig',
            ];
        }

        return $zeilen;
    }

    /**
     * Die offenen PFLICHTANGABEN als Aufgabenzeilen fuer den Start-Bereich
     * -- in der Form einer dekorierten Nachweis-Zeile, damit Blade beide
     * gleich rendern kann. Ein Klick fuehrt ins Profil, nicht ins
     * Upload-Formular.
     *
     * Schlussfix F1 (26.09.2026): bis hierher gab es nur EINE solche Zeile,
     * die Arbeitgeber-Frage. Staatsangehoerigkeit und Ersthelfer-Kopplung
     * fehlten im Start-Bereich und im Offen-Zaehler vollstaendig -- der
     * Bildschirm, auf dem der Mensch landet, entlastete ihn also von genau
     * den Angaben, die ihn druecken sollten. Welche Angaben Pflicht sind,
     * steht nicht hier, sondern bei den Waechtern (PortalMandatory).
     *
     * Der Text ist bewusst ANREDEFREI, bis auf die Arbeitgeber-Frage: die
     * traegt ihren eigenen, gewachsenen Satz, weil er die FOLGE nennt (die
     * Steuerklasse) und damit erklaert, warum diese Zeile ganz oben steht.
     * Eine Satz-je-Feld-Tabelle waere die zweite Liste, die wir hier
     * dreimal beseitigt haben -- ein neues Waechterfeld bekaeme darin
     * still keinen Text.
     *
     * @param list<array{feld:string, gruppe:string, label:string}> $pflicht
     * @return list<array{feld:string, code:string, label:string, punkt:string, text:string, offen:bool}>
     */
    public static function pflichtAufgaben(array $pflicht, bool $duzen): array
    {
        return array_map(static function (array $eintrag) use ($duzen): array {
            // 'feld' traegt den Klick in "Das fehlt noch" (oeffneAngabe).
            if ($eintrag['feld'] === 'is_main_employer') {
                return self::arbeitgeberAufgabe($duzen) + ['feld' => 'is_main_employer'];
            }

            return [
                'feld'  => $eintrag['feld'],
                // Praefix, damit der Code niemals versehentlich eine echte
                // Nachweisart trifft und ein Klick das Upload-Formular
                // oeffnet (dieselbe Vorsicht wie bei 'arbeitgeber_frage').
                'code'  => 'pflicht:' . $eintrag['feld'],
                'label' => $eintrag['label'],
                'punkt' => 'crit',
                // Kein Gedankenstrich: die Zeile zeigt schon "Label — Text",
                // zwei Striche hintereinander liest niemand.
                'text'  => 'Pflichtangabe, fehlt noch',
                'offen' => true,
            ];
        }, $pflicht);
    }

    /**
     * Synthetische oberste Aufgabe im Start-Bereich: die Arbeitgeber-
     * Pflichtfrage, solange sie unbeantwortet ist. Kein ProofChecklist-
     * Eintrag -- es ist kein Nachweis, sondern eine Angabe, und ein Klick
     * fuehrt ins Profil statt ins Upload-Formular. Gleiche Form wie eine
     * dekorierte Zeile, damit Blade beide gleich rendern kann.
     */
    public static function arbeitgeberAufgabe(bool $duzen): array
    {
        return [
            'code'  => 'arbeitgeber_frage',
            'label' => 'Hauptarbeitgeber',
            'punkt' => 'crit',
            'text'  => $duzen
                ? 'Bitte gib an, ob wir dein Hauptarbeitgeber sind — daran hängt deine Steuerklasse.'
                : 'Bitte geben Sie an, ob wir Ihr Hauptarbeitgeber sind — daran hängt Ihre Steuerklasse.',
            'offen' => true,
        ];
    }

    /**
     * Was zu dieser Nachweisart schon hinterlegt ist (Portal-Feinschliff
     * 29.10.2026): das Blatt sagte vorher nichts, „Liegt vor“ wirkte wie ein
     * leeres Formular. Nur Datum und Gueltigkeit, keine Datei — die Vorschau
     * braucht einen eigenen, abgesicherten Abruf (spaeter).
     *
     * @return ?array{am:string, bis:?string, altakte:bool}
     */
    private function hinterlegt(RecEmployee $employee, string $code): ?array
    {
        $proof = app(ProofReader::class)->current($employee)
            ->first(fn ($p) => $p->proof_type_code === $code);
        if ($proof === null) {
            return null;
        }

        return [
            'am'  => $proof->created_at?->format('d.m.Y') ?? '',
            'bis' => $proof->valid_until?->format('d.m.Y'),
            'altakte' => $proof->uploaded_via === \Platform\Recruiting\Services\AltaktenNachweise::QUELLE,
        ];
    }

    /** „01.11.2026 – 31.10.2027“ aus den Vertragsfeldern, sonst null (lieber leer als falsch). */
    private static function vertragsZeitraum(RecContract $c): ?string
    {
        try {
            $d = RecContract::resolveContractDates(
                $c->getExtraField('vertragsbeginn') !== null ? (string) $c->getExtraField('vertragsbeginn') : null,
                $c->getExtraField('vertragsende') !== null ? (string) $c->getExtraField('vertragsende') : null,
            );
            if ($d['vertragsbeginn'] === null) {
                return null;
            }
            $von = \Carbon\Carbon::parse($d['vertragsbeginn'])->format('d.m.Y');
            $bis = $d['vertragsende'] !== null ? \Carbon\Carbon::parse($d['vertragsende'])->format('d.m.Y') : null;

            return $bis !== null ? $von . ' – ' . $bis : 'ab ' . $von;
        } catch (\Throwable) {
            return null;
        }
    }

    /**
     * Vertraege und Zertifikate des angemeldeten Mitarbeiters, in EINER
     * Liste — der Weg zur Unterschrift. Ohne diese Methode war das alte
     * Portal (EmployeePortal) der einzige Ort, an dem ein umgestellter
     * Mensch seinen Arbeitsvertrag ueberhaupt unterschreiben konnte.
     *
     * Rumpf WOERTLICH aus EmployeePortal::contracts() (658–701) samt
     * certificateRows() (718–730) uebernommen, nicht neu erfunden — dieselbe
     * Form (list<array{id,display_name,status,signed_at,completed_at,
     * sign_url,pdf_url}>), damit das Blade seine Statuszweige unveraendert
     * uebernehmen kann (siehe portal-shell.blade.php, docs-Bereich).
     *
     * Anlegen von CorePublicFormLink-Zeilen beim ANZEIGEN: je eine pro
     * Vertrag mit Status 'sent' (Signierlink) bzw. 'completed' (PDF-Link) —
     * beide ueber den VERTRAGS-Token. Der Bewerber-Token des alten Portals
     * wird seit Vertrag aus der Akte nicht mehr gebraucht; 'pending' bekommt
     * keinen Link (er liefe ins Leere).
     *
     * KEINE eigene berechtigterMitarbeiter()-Pruefung hier: der Aufrufer
     * (render()) uebergibt bereits den durch berechtigterMitarbeiter()
     * geprueften Mitarbeiter (dasselbe Muster wie profilDaten()). Ein
     * fremder Vertrag ist strukturell nicht erreichbar — die Liste kommt
     * ausschliesslich ueber VertragLeser::vertraege() (Personen-Umfang),
     * nie ueber eine ID aus der Anfrage.
     *
     * Vertraege DER PERSON (Spec Vertrag aus der Akte §2.5): alle Anstellungen
     * des Personen-Umfangs, nicht storniert — ein Vertrag aus der MA-Akte
     * erscheint auch im Portal der RG-Anstellung, dann mit Gesellschaft im
     * Namen ("Arbeitsvertrag · MA"). Keine Bewerbung noetig.
     * sign_url nur bei 'sent' (pending lief ins Leere); pdf_url ueber den
     * VERTRAGS-Token und die Sitzungspruefung von VertragPdfController.
     *
     * @return list<array{id:int|string, display_name:string, status:string, signed_at:mixed, completed_at:mixed, sign_url:?string, pdf_url:?string}>
     */
    private function dokumente(RecEmployee $employee): array
    {
        $leser = app(VertragLeser::class);
        $mehrere = $leser->anstellungsAnzahl($employee) > 1;

        $contractRows = $leser->vertraege($employee)
            // Durch Neu-Ausstellen ersetzt (Portal-Feinschliff 29.10.2026): der
            // Mitarbeiter braucht nur die gueltige Fassung, HR hat beide.
            ->filter(fn (RecContract $c) => $c->superseded_by_contract_id === null)
            ->map(function (RecContract $c) use ($mehrere) {
                $firma = trim((string) $c->contractTemplate?->company);

                return [
                    'id'           => $c->id,
                    'display_name' => VertragLeser::anzeigename($c->contractTemplate?->code, $c->contractTemplate?->name)
                        . ($mehrere && $firma !== '' ? ' · ' . $firma : ''),
                    'status'       => $c->status,
                    'zeitraum'     => self::vertragsZeitraum($c),
                    'signed_at'    => $c->signed_at,
                    'completed_at' => $c->completed_at,
                    'sign_url'     => $c->status === 'sent'
                        ? route('recruiting.public.contract-signing', ['token' => $c->getOrCreatePublicFormLink()->token])
                        : null,
                    'pdf_url'      => $c->status === 'completed'
                        ? route('recruiting.public.contract-pdf-anstellung', ['token' => $c->getOrCreatePublicFormLink()->token])
                        : null,
                ];
            })
            ->values()
            ->all();

        if (!$employee->applicant) {
            return $contractRows;
        }

        return TrainingCertificatePortalRows::append(
            $contractRows,
            $this->zertifikatZeilen((int) $employee->applicant->id)
        );
    }

    /**
     * Kachel „Nächster Einsatz“: dieselben Einsaetze wie die Einsatz-Seite
     * (EmployeeAssignments::sichtbareEinsaetze), ueber die ganze Person —
     * und dieselbe Sperre: ist irgendein Datensatz der Gruppe gesperrt,
     * zeigt die Einsatz-Seite den Sperr-Bildschirm, also auch keine Kachel
     * (Review 29.10.). Fehler kosten nur die Kachel.
     */
    private function naechsterEinsatz(RecEmployee $employee): ?array
    {
        try {
            $ids = app(\Platform\Recruiting\Services\Zas\Dispo\DispoIdentityResolver::class)->groupFor((int) $employee->id);
            if (RecEmployee::query()->whereIn('id', $ids)->whereNotNull('portal_locked_at')->exists()) {
                return null;
            }

            return \Platform\Recruiting\Support\NaechsterEinsatz::aus(
                \Platform\Recruiting\Livewire\Public\EmployeeAssignments::sichtbareEinsaetze($ids, now()),
                now(),
            );
        } catch (\Throwable $e) {
            try {
                \Illuminate\Support\Facades\Log::warning('recruiting.portal.naechster_einsatz_fehlgeschlagen', ['employee_id' => $employee->id, 'exception' => $e]);
            } catch (\Throwable) {
                // ohne Log (Test-Container) bleibt nur die leere Kachel
            }

            return null;
        }
    }

    /**
     * Stempel-Kachel (Spec 2026-11-16 §3): Zeilen aus PortalStempeln, nur fuer
     * einen berechtigten Mitarbeiter. Wie die Einsatz-Kachel: ein Fehler kostet
     * nur diese Kachel.
     *
     * @return list<array<string,mixed>>
     */
    private function stempelZeilen(RecEmployee $employee): array
    {
        try {
            return app(\Platform\Recruiting\Services\Zeit\PortalStempeln::class)->zeilen($employee, now());
        } catch (\Throwable $e) {
            try {
                Log::warning('recruiting.portal.stempel_kachel_fehlgeschlagen', ['employee_id' => $employee->id, 'exception' => $e]);
            } catch (\Throwable) {
                // ohne Log (Test-Container) bleibt nur die leere Kachel
            }

            return [];
        }
    }

    /**
     * „Meine Zeiten“ (Spec 2026-11-16 §3): Liste aus PortalStempeln, nur fuer
     * einen berechtigten Mitarbeiter. Ein Fehler kostet nur diese Liste.
     *
     * @return list<array<string,mixed>>
     */
    private function meineZeiten(RecEmployee $employee): array
    {
        try {
            return app(\Platform\Recruiting\Services\Zeit\PortalStempeln::class)->meineZeiten($employee, now());
        } catch (\Throwable $e) {
            try {
                Log::warning('recruiting.portal.meine_zeiten_fehlgeschlagen', ['employee_id' => $employee->id, 'exception' => $e]);
            } catch (\Throwable) {
                // ohne Log (Test-Container) bleibt nur die leere Liste
            }

            return [];
        }
    }

    /**
     * „Kommen“ stempeln. Zeit ist IMMER die Serverzeit; die Einbuchung wird
     * im Dienst neu geladen und gegen die Identitaetsgruppe geprueft.
     * Ohne gueltige Sitzung (berechtigterMitarbeiter) passiert nichts.
     */
    public function stempelKommen(int $assignmentId): void
    {
        $this->stempelMeldung = null;
        $employee = $this->berechtigterMitarbeiter();
        if (!$employee) {
            return;
        }

        $this->stempelAusfuehren($employee, $assignmentId, true);
    }

    /** Vorschuss anfordern — die Anstellung muss zur Person der Sitzung gehören (prüft der Dienst). */
    public function vorschussAnfordern(int $anstellungId): void
    {
        $this->vorschussMeldung = null;
        $employee = $this->berechtigterMitarbeiter();
        if (!$employee) {
            return;
        }
        try {
            $this->vorschussMeldung = app(\Platform\Recruiting\Services\Vorschuss\VorschussPortal::class)
                ->anfordern($employee, $anstellungId, (string) ($this->vorschussEuro[$anstellungId] ?? ''), now(), $this->duzen);
            $this->vorschussEuro = [];
        } catch (\Throwable $e) {
            try {
                Log::warning('recruiting.portal.vorschuss_fehlgeschlagen', ['employee_id' => $employee->id, 'exception' => $e]);
            } catch (\Throwable) {
            }
            $this->vorschussMeldung = 'Das geht gerade nicht.';
        }
    }

    /** Stempeln eingeschaltet? Ein Fehler heißt „aus“ (wie ZeitSchalter selbst). */
    private static function stempelnAktiv(): bool
    {
        try {
            return app(\Platform\Recruiting\Services\Zeit\ZeitSchalter::class)->aktiv();
        } catch (\Throwable) {
            return false;
        }
    }

    /** @return list<array<string,mixed>>|null null = Vorschuss aus; ein Fehler kostet nur diesen Kasten */
    private function vorschuss(RecEmployee $employee): ?array
    {
        try {
            return app(\Platform\Recruiting\Services\Vorschuss\VorschussPortal::class)->uebersicht($employee, now(), $this->duzen);
        } catch (\Throwable $e) {
            try {
                Log::warning('recruiting.portal.vorschuss_anzeige_fehlgeschlagen', ['employee_id' => $employee->id, 'exception' => $e]);
            } catch (\Throwable) {
            }

            return null;
        }
    }

    /** „Gehen“ stempeln — gleiche Wache wie stempelKommen(). */
    public function stempelGehen(int $assignmentId): void
    {
        $this->stempelMeldung = null;
        $employee = $this->berechtigterMitarbeiter();
        if (!$employee) {
            return;
        }

        $this->stempelAusfuehren($employee, $assignmentId, false);
    }

    /**
     * Ende nachmelden (Markus 16.12.2026): Auschecken vergessen, das Zeitfenster ist zu. Gleiche Wache wie
     * stempelKommen(); ob es fuer diese Einbuchung geht und ob die Angabe plausibel ist, prueft der Dienst.
     * Die Zeit selbst bleibt offen, bis der Projektleiter freigibt.
     */
    public function stempelNachmelden(int $assignmentId, string $tag, string $uhrzeit): void
    {
        $this->stempelMeldung = null;
        $employee = $this->berechtigterMitarbeiter();
        if (!$employee) {
            return;
        }

        try {
            $status = app(\Platform\Recruiting\Services\Zeit\PortalStempeln::class)->nachmelden($employee, $assignmentId, $tag, $uhrzeit, now());
        } catch (\Throwable $e) {
            try {
                Log::warning('recruiting.portal.nachmelden_fehlgeschlagen', ['employee_id' => $employee->id, 'assignment_id' => $assignmentId, 'exception' => $e]);
            } catch (\Throwable) {
                // ohne Log (Test-Container) bleibt nur die Meldung
            }
            $status = 'fehler';
        }
        $this->stempelMeldung = \Platform\Recruiting\Services\Zeit\PortalStempeln::meldungNachmelden($status, $this->duzen);
        $this->dispatch('stempel-geaendert', meldung: $this->stempelMeldung, assignmentId: $assignmentId);
    }

    private function stempelAusfuehren(RecEmployee $employee, int $assignmentId, bool $kommen): void
    {
        try {
            $dienst = app(\Platform\Recruiting\Services\Zeit\PortalStempeln::class);
            $status = $kommen
                ? $dienst->kommen($employee, $assignmentId, now())
                : $dienst->gehen($employee, $assignmentId, now());
            $this->stempelMeldung = \Platform\Recruiting\Services\Zeit\PortalStempeln::meldung(
                $status,
                $status === 'zu_frueh' ? $dienst->fruehestes($employee, $assignmentId) : null,
                $this->duzen,
            );
        } catch (\Throwable $e) {
            try {
                Log::warning('recruiting.portal.stempeln_fehlgeschlagen', ['employee_id' => $employee->id, 'assignment_id' => $assignmentId, 'exception' => $e]);
            } catch (\Throwable) {
                // ohne Log (Test-Container) bleibt nur die Meldung
            }
            $this->stempelMeldung = 'Das geht gerade nicht.';
        }
        // Die Einsatz-Karte im Reiter „Einsätze“ ist eine eigene Komponente (EmployeeAssignments, eingebettet):
        // sie zeigt den Stempel-Stand und die Meldung zu genau diesem Einsatz (Sebastian 10.12.2026).
        $this->dispatch('stempel-geaendert', meldung: $this->stempelMeldung, assignmentId: $assignmentId);
    }

    /** Whitelist fuer `?tab=` — unbekannt oder kein String: Startseite. */
    public static function startReiter(mixed $roh): string
    {
        return is_string($roh) && in_array($roh, self::REITER, true) ? $roh : 'start';
    }

    /**
     * Karte „N neue Einsätze für dich“ (Spec 2026-11-13 §6.5): dieselbe
     * Zahl wie die Zeilen mit Zusage-Knopf im Bereich „Freie Einsätze“
     * (JobOffersLaden), ueber die ganze Person. Nebeninformation wie die
     * Einsatz-Kachel: ein Fehler kostet nur die Karte.
     */
    private function neueAngebote(RecEmployee $employee): int
    {
        try {
            $ids = app(\Platform\Recruiting\Services\Zas\Dispo\DispoIdentityResolver::class)->groupFor((int) $employee->id);

            return \Platform\Recruiting\Services\Zas\Dispo\Jobs\JobOffersLaden::anzahl($ids, (int) $employee->id);
        } catch (\Throwable $e) {
            try {
                \Illuminate\Support\Facades\Log::warning('recruiting.portal.neue_angebote_fehlgeschlagen', ['employee_id' => $employee->id, 'exception' => $e]);
            } catch (\Throwable) {
                // ohne Log (Test-Container) bleibt nur die fehlende Karte
            }

            return 0;
        }
    }

    /**
     * Zusage/Absage im eingebetteten Bereich „Freie Einsätze“: neu rendern,
     * damit die Karte auf der Startseite neu zaehlt. Bewusst ohne Inhalt —
     * ansichtsDaten() rechnet bei jedem Render ohnehin neu.
     */
    #[On('angebote-geaendert')]
    public function angeboteGeaendert(): void
    {
    }

    /**
     * Push einschalten (Spec Jobs anbieten 6.7, Markus 13.11.2026): das Abo
     * dieses Geraets speichern, danach die Probe-Benachrichtigung. Nur mit
     * gueltiger Sitzung — der Zustand allein reicht nicht. Die Eingabe kommt
     * vom Browser (PushSubscription.toJSON()): nur die drei Werte werden
     * uebernommen, PushAbos prueft Form, Laenge und Push-Dienst.
     *
     * true nur, wenn gespeichert — die Karte zeigt sonst „nicht geklappt“
     * statt „an“ (Review Task 8). Die Probe nur, wenn die Zeile neu ist oder
     * den Besitzer wechselt: wiederholtes Speichern desselben Geraets durch
     * dieselbe Person reiht keine weitere Sendung ein.
     */
    public function pushAboSpeichern(array $abo): bool
    {
        $employee = $this->berechtigterMitarbeiter();
        if ($employee === null) {
            return false;
        }
        $employeeId = (int) $employee->id;

        $schluessel = is_array($abo['keys'] ?? null) ? $abo['keys'] : [];
        $sauber = [
            'endpoint' => is_string($abo['endpoint'] ?? null) ? $abo['endpoint'] : null,
            'keys' => [
                'p256dh' => is_string($schluessel['p256dh'] ?? null) ? $schluessel['p256dh'] : null,
                'auth' => is_string($schluessel['auth'] ?? null) ? $schluessel['auth'] : null,
            ],
        ];
        $userAgent = app()->bound('request') ? request()->userAgent() : null;

        try {
            $bisher = $sauber['endpoint'] === null ? null
                : RecPushAbo::query()->where('endpoint_hash', RecPushAbo::hash($sauber['endpoint']))->value('rec_employee_id');

            if (!app(PushAbos::class)->speichern($employeeId, $sauber, $userAgent, $this->pushGruppe($employee))) {
                return false;
            }
            if ($bisher === null || (int) $bisher !== $employeeId) {
                app(PortalPush::class)->probe($employeeId);
            }

            return true;
        } catch (\Throwable $e) {
            try {
                Log::warning('recruiting.portal.push_abo_fehlgeschlagen', ['employee_id' => $employeeId, 'exception' => $e]);
            } catch (\Throwable) {
                // ohne Log (Test-Container) bleibt es beim fehlenden Abo
            }

            return false;
        }
    }

    /**
     * Ist dieses Geraet fuer DIESE Person angemeldet? Die Karte fragt beim
     * Laden nach, statt dem Browser zu glauben — das Abo kann erloschen,
     * nie gespeichert oder (geteiltes Geraet) einer anderen Person sein.
     * Gruppe vom Server, nie aus der Anfrage.
     */
    public function pushAboStatus(string $endpoint): bool
    {
        $employee = $this->berechtigterMitarbeiter();
        if ($employee === null || $endpoint === '' || strlen($endpoint) > PushAbos::MAX_ENDPOINT) {
            return false;
        }

        return RecPushAbo::query()
            ->where('endpoint_hash', RecPushAbo::hash($endpoint))
            ->whereIn('rec_employee_id', $this->pushGruppe($employee))
            ->exists();
    }

    /**
     * Push ausschalten: nur ein Abo der eigenen Identitaets-Gruppe. true =
     * Sitzung gueltig und erledigt; nur dann meldet der Browser sein Abo ab.
     */
    public function pushAboLoeschen(string $endpoint): bool
    {
        $employee = $this->berechtigterMitarbeiter();
        if ($employee === null || $endpoint === '' || strlen($endpoint) > PushAbos::MAX_ENDPOINT) {
            return false;
        }

        app(PushAbos::class)->loeschen((int) $employee->id, $this->pushGruppe($employee), $endpoint);

        return true;
    }

    /** @return list<int> die Identitaets-Gruppe des Sitzungs-Mitarbeiters, mindestens er selbst */
    private function pushGruppe(RecEmployee $employee): array
    {
        $gruppe = app(\Platform\Recruiting\Services\Zas\Dispo\DispoIdentityResolver::class)->groupFor((int) $employee->id);

        return array_values(array_unique(array_map('intval', array_merge([(int) $employee->id], $gruppe))));
    }

    /** Push-Teil der App-Karte nur mit Push-Dienst; ein Fehler kostet nur den Knopf. */
    private static function pushAktiv(): bool
    {
        try {
            return app(PortalPush::class)->aktiv();
        } catch (\Throwable) {
            return false;
        }
    }

    /** Oeffentlicher VAPID-Schluessel fuer den Browser — nur, wenn es den Push-Dienst gibt. */
    private static function vapidSchluessel(): string
    {
        try {
            return self::pushAktiv() ? (string) config('recruiting.push.vapid.public', '') : '';
        } catch (\Throwable) {
            return '';
        }
    }

    /**
     * „Schreib uns“: WhatsApp an die HR-Nummer = die Nummer des Kontos der
     * Themen-Auswahl (auto_pilot_wa_account_id). Nicht ein beliebiger Kanal
     * des Kontos (Review 29.10.). Wer zur Dispo will, waehlt dort
     * „Disposition“ und seine Filiale — keine zweite Nummernliste hier.
     * Zehn Minuten gemerkt: ansichtsDaten laeuft bei jeder Livewire-Anfrage.
     */
    private static function schreibUnsUrl(int $teamId): ?string
    {
        return self::gemerkt('recruiting.portal.schreib_uns.' . $teamId, static function () use ($teamId): ?string {
            $kontoId = (int) (\Platform\Recruiting\Models\RecApplicantSettings::query()->where('team_id', $teamId)->first()?->getSetting('auto_pilot_wa_account_id') ?: 0);
            if ($kontoId === 0 || !class_exists(\Platform\Integrations\Models\IntegrationsWhatsAppAccount::class)) {
                return null;
            }
            $konto = \Platform\Integrations\Models\IntegrationsWhatsAppAccount::find($kontoId);
            $e164 = $konto && $konto->active ? \Platform\Recruiting\Support\PhoneE164::normalize((string) $konto->phone_number) : null;
            $ziffern = $e164 !== null ? ltrim($e164, '+') : '';

            return $ziffern !== '' ? 'https://wa.me/' . $ziffern : null;
        });
    }

    /** Anleitung zur Abrechnung (Einstellung „Lohn — Anleitung“, z. B. das Agenda-Video). */
    private static function lohnAnleitungUrl(int $teamId): ?string
    {
        return self::gemerkt('recruiting.portal.lohn_anleitung.' . $teamId, static function () use ($teamId): ?string {
            $url = trim((string) (\Platform\Recruiting\Models\RecApplicantSettings::query()->where('team_id', $teamId)->first()?->getSetting('comms_topic_lohn_url') ?? ''));

            return $url !== '' ? $url : null;
        });
    }

    /** Karte „Jobangebote“ (18.12.2026): Adresse des bisherigen Portals aus den Dispo-Einstellungen, leer = keine Karte. */
    private static function jobangeboteUrl(int $teamId): ?string
    {
        return self::gemerkt('recruiting.portal.jobangebote.' . $teamId, static fn (): ?string => \Platform\Recruiting\Services\PortalJobangebote::ausEinstellung(
            \Platform\Recruiting\Models\RecApplicantSettings::query()->where('team_id', $teamId)->first()?->getSetting(\Platform\Recruiting\Services\PortalJobangebote::SETTING)
        ));
    }

    /** Cache fuer zehn Minuten; ohne Cache (Test-Container) oder bei Fehlern direkt, nie mit Ausnahme. */
    private static function gemerkt(string $schluessel, \Closure $wert): ?string
    {
        try {
            return \Illuminate\Support\Facades\Cache::remember($schluessel, 600, $wert);
        } catch (\Throwable) {
            try {
                return $wert();
            } catch (\Throwable) {
                return null;
            }
        }
    }

    /**
     * Die Zertifikat-Zeilen eines Bewerbers, in der Form der Vertragszeilen —
     * woertlich wie EmployeePortal::certificateRows() (718–730). KEIN Filter
     * auf `kind`: ein Bewerber darf Zertifikate mehrerer Schulungsarten
     * haben, und im Portal sollen alle liegen.
     *
     * @return list<array<string,mixed>>
     */
    private function zertifikatZeilen(int $applicantId): array
    {
        return RecTrainingCertificate::query()
            ->where('rec_applicant_id', $applicantId)
            ->orderBy('issued_at')
            ->get()
            ->map(fn (RecTrainingCertificate $cert) => TrainingCertificatePortalRows::row(
                $cert->id,
                $cert->issued_at,
                route(TrainingCertificateWaTemplate::ROUTE_NAME, ['uuid' => $cert->uuid]),
            ))
            ->all();
    }

    public function render()
    {
        return view('recruiting::livewire.public.portal-shell', $this->ansichtsDaten())
            ->layout('recruiting::layouts.portal', [
                'title' => 'Mein Portal · RheinGedeck',
                // Portal als App (Spec 6.6): Manifest je Token, Startadresse = diese Seite.
                'manifestUrl' => '/recruiting/portal-app/manifest/' . rawurlencode($this->token) . '.webmanifest',
            ]);
    }

    /**
     * ALLES, was die Ansicht braucht -- getrennt von render(), damit es ohne
     * Sichtfabrik pruefbar ist (Schlussfix F1, 26.09.2026). Vorher liess sich
     * der Offen-Zaehler nur an seinem Quelltext messen; dass der
     * Start-Bildschirm "Alles vollstaendig" sagte, waehrend eine
     * Pflichtangabe fehlte, konnte kein Test sehen.
     *
     * Bewusst protected: Livewire wuerde eine oeffentliche Methode als
     * $wire.call-Ziel anbieten. Die Tests greifen ueber ReflectionMethod zu,
     * wie bei profilDaten().
     *
     * @return array<string,mixed>
     */
    protected function ansichtsDaten(): array
    {
        $employee = $this->berechtigterMitarbeiter();

        $dokumente = $employee ? $this->dokumente($employee) : [];
        $mitarbeiterDokumente = $employee ? $this->mitarbeiterDokumente($employee) : [];
        $offeneDokumente = count(array_filter($mitarbeiterDokumente, static fn (array $d) => $d['offen']));
        // Infos (Spec 2026-10-16 §5.2): eigener Block oben im Reiter, neueste
        // zuerst (Reihenfolge von fuerMitarbeiter()); die Dokumentliste
        // darunter traegt sie nicht mehr. Infos sind nie offen (action none),
        // der Zaehler oben bleibt davon unberuehrt.
        $infos = array_values(array_filter($mitarbeiterDokumente, static fn (array $d) => $d['is_info']));
        $mitarbeiterDokumente = array_values(array_filter($mitarbeiterDokumente, static fn (array $d) => !$d['is_info']));
        $neueInfos = $employee ? $this->neueInfosAnzeigen($employee) : [];
        $offeneVertraege = $employee ? count(app(VertragLeser::class)->offenePunkte($employee)) : 0;

        $checklist = $employee ? app(ProofReader::class)->checklist($employee) : [];
        $offeneNachweise = array_values(array_filter($checklist, fn ($z) => $z['offen']));
        $offenAusNachweisen = count($offeneNachweise);

        // Die PFLICHTANGABEN sind wichtiger als jeder Nachweis -- solange
        // eine fehlt, gehoert sie ganz oben in den Start-Bereich, und sie
        // zaehlt im Gesamt-"offen" mit (Nav-Punkt, Reiter-Abzeichen).
        //
        // Schlussfix F1 (26.09.2026): hier stand bis hierher nur die
        // Arbeitgeber-Frage, und zwar als eigene Bedingung
        // ($employee->is_main_employer === null). Staatsangehoerigkeit und
        // Ersthelfer-Kopplung fehlten im Zaehler vollstaendig -- der
        // Start-Bildschirm konnte "Alles vollstaendig" sagen, waehrend der
        // Ring daneben eine Pflichtangabe anmahnte und der Waechter beim
        // Speichern der zugehoerigen Gruppe blockte. Jetzt kommen alle drei
        // aus derselben Quelle wie der Ring (PortalMandatory), und die
        // offenen Nachweisarten gehen mit, damit nichts doppelt zaehlt.
        $profil = $this->profilDaten($employee, array_column($offeneNachweise, 'code'));
        $aufgabenDekoriert = self::dekoriert($checklist);
        $pflichtAufgaben = self::pflichtAufgaben($profil['pflicht'], $this->duzen);

        return [
            'aufgaben'          => $aufgabenDekoriert,
            'dokumente'         => $dokumente,
            'offen'             => $offenAusNachweisen + count($pflichtAufgaben) + $offeneDokumente + $offeneVertraege,
            'pflichtAufgaben'   => $pflichtAufgaben,
            'anstellungen'      => $employee ? $this->anstellungen($employee) : collect(),
            // Startseite (29.10.2026): kurze Kacheln mit Sprung in den Bereich.
            'naechsterEinsatz'  => $employee !== null ? $this->naechsterEinsatz($employee) : null,
            // Stempel-Kachel (Spec 2026-11-16 §3): leer bei Schalter aus, Sperre oder ohne Fenster.
            'stempelZeilen'     => $employee !== null ? $this->stempelZeilen($employee) : [],
            // Meine Zeiten (Spec 2026-11-16 §3): leer bei Schalter aus, Sperre oder ohne Datensaetze.
            'meineZeiten'       => $employee !== null ? $this->meineZeiten($employee) : [],
            // Vorschuss (Markus/Clara 20.11.2026): null bei Schalter aus.
            'vorschuss'         => $employee !== null ? $this->vorschuss($employee) : null,
            // Kurze Tour (Sebastian 14.12.2026): Schritt „Ein- und Auschecken“ nur bei eingeschaltetem
            // Stempeln — gefragt wird nur, wer die Tour überhaupt hat (sonst keine Abfrage).
            'stempelnAktiv'     => $employee !== null && $this->tourFreigegeben && self::stempelnAktiv(),
            // Karte „N neue Einsätze“ (Spec 2026-11-13 §6.5); nur verified (berechtigterMitarbeiter).
            'neueAngebote'      => $employee !== null ? $this->neueAngebote($employee) : 0,
            // Karte „Portal als App“ (Spec 6.6/6.7): Push-Teil nur mit Push-Dienst, Schluessel nur dann.
            'pushAktiv'         => $employee !== null && self::pushAktiv(),
            'vapidPublic'       => $employee !== null ? self::vapidSchluessel() : '',
            'schreibUnsUrl'     => $employee !== null ? self::schreibUnsUrl((int) $employee->team_id) : null,
            'lohnAnleitungUrl'  => $employee !== null ? self::lohnAnleitungUrl((int) $employee->team_id) : null,
            'jobangeboteUrl'    => $employee !== null ? self::jobangeboteUrl((int) $employee->team_id) : null,
            'agendaZugang'      => $employee?->agenda_zugang === null ? null : (bool) $employee->agenda_zugang,
            'uploadLabel'       => $this->uploadCode !== null ? ProofTypes::label($this->uploadCode) : '',
            'uploadHinterlegt'  => $employee !== null && $this->uploadCode !== null ? $this->hinterlegt($employee, $this->uploadCode) : null,
            'uploadHatAblauf'   => $this->uploadCode !== null && ProofTypes::hasExpiry($this->uploadCode),
            // Zwei Altspalten = Vorder- und Rueckseite. Der Katalog ist die
            // einzige Stelle, die das weiss — keine zweite Liste hier.
            'uploadHatRueckseite' => $this->uploadCode !== null
                && count(ProofTypes::legacyFileColumns($this->uploadCode)) === 2,
            'uploadAccept'    => '.' . implode(',.', ProofUploadRules::MIME_TYPES),
            'profilGruppen'   => $profil['gruppen'],
            'profilStand'     => $profil['stand'],
            'lohnFehlt'       => $profil['lohnFehlt'],
            'pflicht'         => $profil['pflicht'],
            'profilFelder'    => $profil['felder'],
            'profilHinweis'   => $profil['hinweis'],
            'nurLesen'        => $profil['nurLesen'],
            'kacheln'         => $profil['kacheln'],
            // Nachweis-Kacheln IM offenen Gruppen-Blatt ('upload_if'), siehe profilDaten().
            'profilNachweise' => $profil['nachweise'],
            // Aufgabe 11: dieselbe Checkliste wie 'aufgaben' oben, aber MIT
            // dem naechsten Einsatz als Bezug (OffenePunkte, Aufgabe 8) --
            // eigener Schluessel, weil 'aufgaben' schon die flache,
            // dekorierte Nachweisliste belegt und beide Formen im Blade
            // nebeneinander gebraucht werden (Start-Kasten hier, Dokumente-
            // Reiter dort). KEINE neue oeffentliche Eigenschaft: die
            // geschlossene Welt des #[Locked]-Waechters und der Grundsatz,
            // dass ein Zustand mit Identitaetsbezug nicht in den
            // Livewire-Schnappschuss gehoert (Befund Aufgabe 9 des
            // Konto-Zweigs), verlangen den Weg ueber ansichtsDaten() statt
            // ueber eine weitere Eigenschaft.
            // Kundenentscheidung Markus 14.10.2026 (Folie 7): das Portal zeigt
            // den Einsatz-Bezug NICHT mehr an ("Noch zu erledigen" ohne Datum/
            // Veranstaltung). 'einsatz' bleibt trotzdem im Schluessel, weil
            // OffenePunkte::fuer() ihn fuer HR und den Einsatz-Trigger liefert;
            // das Blade liest ihn nur nicht mehr.
            'offenePunkte'    => $this->offenePunkteMitSaetzen($employee, $aufgabenDekoriert),
            'mitarbeiterDokumente' => $mitarbeiterDokumente,
            'dokumentBlatt'        => $employee ? $this->dokumentBlatt($employee) : null,
            'infos'                => $infos,
            'neueInfos'            => $neueInfos,
        ];
    }

    /**
     * Der Kasten "Neu fuer dich" (Spec 2026-10-16 §5.1): genau die Infos, die
     * beim Seitenaufbau in infoKastenIds aufgenommen wurden — durch den
     * Scope gefiltert, OHNE neuen Stempel. Gestempelt wird nur in
     * infoKastenAufnehmen() und infoAufklappen().
     *
     * @return list<array> Zeilen wie DokumentLeser::fuerMitarbeiter(), aelteste zuerst
     */
    private function neueInfosAnzeigen(RecEmployee $employee): array
    {
        if ($this->infoKastenZu || $this->infoKastenIds === []) {
            return [];
        }

        $leser = app(DokumentLeser::class);

        return $leser->infoZustellungen($employee, $this->infoKastenIds)
            ->map(fn ($z) => $leser->zeile($z))
            ->all();
    }

    /**
     * Seitenaufbau: die ungesehenen Infos dieses Moments kommen in den
     * Kasten, und das Anzeigen gilt als gesehen — Stempel ueber
     * DokumentUnterschrift::oeffnen() (Query Builder, idempotent). Der
     * Kasten zeigt sie trotzdem fuer die ganze Sitzung, bis "Schliessen".
     */
    private function infoKastenAufnehmen(RecEmployee $employee): void
    {
        $zustellungen = app(DokumentLeser::class)->kastenZustellungen($employee);
        $unterschrift = app(DokumentUnterschrift::class);
        foreach ($zustellungen as $z) {
            $unterschrift->oeffnen($z);
        }
        $this->infoKastenIds = $zustellungen->map(fn ($z) => (int) $z->id)->values()->all();
    }

    /** @return array{punkte:list<array>, einsatz:?array, gesperrt:bool} */
    private function offenePunkteMitSaetzen(?RecEmployee $employee, array $aufgabenDekoriert): array
    {
        if ($employee === null) {
            return ['punkte' => [], 'einsatz' => null, 'gesperrt' => false];
        }

        $offen = (new OffenePunkte())->fuer($employee);
        $offen['punkte'] = self::punkteMitSaetzen($offen['punkte'], $aufgabenDekoriert);

        return $offen;
    }

    /**
     * Alle Render-Daten des Profil-Bereichs auf einmal -- Gruppenzeilen mit
     * Zusammenfassung, Vollstaendigkeitsring, die Felder des GERADE offenen
     * Blatts, der Erklaertext dazu, die Nur-Lese-Felder und die
     * Nachweis-Kacheln. Ein Durchlauf durch editableFieldGroups(), damit
     * Task 7 (das Blade) nur noch anzeigt und keine eigene Zuordnung
     * aufmacht (§1.4 Punkt 2, sonst droht E7 wieder).
     *
     * @param list<string> $offeneNachweisCodes  Nachweisarten, die schon als
     *        offene Aufgabe gelistet sind -- damit eine Pflichtangabe, die an
     *        einem Nachweis haengt (Ersthelfer-Schein), nicht zweimal zaehlt.
     * @return array{gruppen:array, stand:array, felder:array, hinweis:?string, nurLesen:array, kacheln:array, nachweise:list<array{code:string, label:string, da:bool}>, pflicht:list<array{feld:string, gruppe:string, label:string}>}
     */
    private function profilDaten(?RecEmployee $employee, array $offeneNachweisCodes = []): array
    {
        if ($employee === null) {
            return [
                'gruppen'  => [],
                'stand'    => PortalCompleteness::stand([], []),
                'lohnFehlt' => [],
                'felder'   => [],
                'hinweis'  => null,
                'nurLesen' => [],
                'kacheln'  => [],
                'nachweise' => [],
                'pflicht'  => [],
            ];
        }

        $gruppen = $employee->editableFieldGroups();
        $datensatz = $this->datensatzWerte($employee, $gruppen);
        // Beim Rendern gibt es keinen "aktiven" Formularstand ausserhalb des
        // offenen Blatts -- Sichtbarkeit von Gruppen/Feldern misst sich also
        // am Datensatz, nicht an $profilWerte (die gehoeren nur zur offenen
        // Gruppe und wuerden fuer alle anderen Gruppen gar nicht passen).
        $sichtbar = PortalFieldAccess::sichtbareGruppen($gruppen, $datensatz, []);

        // Die offenen PFLICHTANGABEN -- dieselbe Quelle fuer Ring, Offen-
        // Zaehler, Start-Bildschirm und den roten Punkt an der Gruppenzeile
        // (Schlussfix F1). Gefragt werden die Waechter selbst, nicht eine
        // abgetippte Liste.
        $pflicht = PortalMandatory::offen($gruppen, $datensatz, $offeneNachweisCodes);

        $profilGruppen = [];
        foreach ($sichtbar as $name => $felder) {
            $anzeigewerte = [];
            $offenInGruppe = 0;
            // Auflage 3 (Fixrunde 3, Aufgabe 7, 26.09.2026): ob DIESE Gruppe
            // mindestens einen belegten Datei-Wert hat -- gebraucht, um die
            // Zeile geradezuziehen (siehe unten).
            $hatDateiWert = false;
            foreach ($felder as $schluessel => $meta) {
                // I1 (Fixrunde 1, Aufgabe 6): Datei-Felder laufen exklusiv
                // ueber die Kacheln (Vollstaendigkeits-Icons) -- sie stehen
                // auch nicht im Blatt (siehe unten). Eine rohe Datei-Id oder
                // ein per Lookup aufgeloester Dateiname waere in der
                // Gruppenzeile nur Rauschen und doppelt gemoppelt (Fund: die
                // Ausweis-Zeile lautete "01.01.2032 · 5002 · 5003 · 5004").
                // Der "offen"-Zaehler zaehlt ein fehlendes Datei-Feld
                // trotzdem mit -- ein fehlendes Selfie bleibt eine offene
                // Aufgabe, nur eine, die nicht in der Zeile auftaucht.
                if (($meta['type'] ?? 'text') !== 'file') {
                    $anzeigewerte[$schluessel] = $this->anzeigewert($employee, $schluessel, $meta);
                } elseif (($datensatz[$schluessel] ?? null) !== null) {
                    $hatDateiWert = true;
                }
                if (PortalFieldRelevance::istRelevant($meta, $datensatz) && !PortalFieldRelevance::leerErlaubt($meta)) {
                    $wert = $datensatz[$schluessel] ?? null;
                    if ($wert === null || $wert === '' || $wert === []) {
                        $offenInGruppe++;
                    }
                }
            }

            // Auflage 3 (Fixrunde 3, Aufgabe 7, 26.09.2026): eine Gruppe wie
            // "Ausweis" kann alle drei Fotos haben und trotzdem nur das
            // Gueltigkeitsdatum vermissen -- I1 nimmt Datei-Felder bewusst
            // aus der Zeile heraus, wodurch $anzeigewerte dann leer bleibt
            // und PortalGroupSummary::zeile() die Leer-Meldung sagt, obwohl
            // direkt darueber drei gruene Kacheln stehen. Der "offen"-
            // Zaehler zaehlt weiterhin exakt (I1), NUR die Wortwahl der
            // leeren Zeile wird hier korrigiert, wenn tatsaechlich ein
            // Datei-Wert da ist.
            //
            // Fixrunde 1 (Befund 2): istLeer() statt eines eigenen
            // Zeichenketten-Vergleichs gegen den Wortlaut -- sonst waere das
            // eine geratene Kopplung an PortalGroupSummary::zeile(), die
            // still auseinanderfaellt, sobald dort jemand den Satz aendert.
            $zeile = PortalGroupSummary::zeile($felder, $anzeigewerte);
            if (PortalGroupSummary::istLeer($zeile) && $hatDateiWert) {
                $zeile = 'Nachweise liegen vor';
            }

            // Schlussfix F1: der rote Punkt unterschied bislang NICHT
            // zwischen "blockiert das Speichern" und "folgenlos" -- eine
            // fehlende Staatsangehoerigkeit sah aus wie ein fehlender
            // Geburtsname. Er traegt jetzt dieselbe Farbsprache wie die
            // Aufgabenliste (dekoriert()): crit heisst "hier haengt ein
            // Waechter" -- gefragt wird derselbe Aufruf, der beim Speichern
            // dieser Gruppe blockt --, warn heisst "fehlt noch, ohne
            // Folge". Bewusst KEIN
            // zusaetzliches Zeichen und keine neue CSS-Klasse -- die drei
            // Punktfarben sind im Portal schon eingefuehrt und gelernt, und
            // ein Ausrufezeichen daneben waere eine zweite Sprache fuer
            // dieselbe Aussage.
            $pflichtInGruppe = PortalMandatory::blocktGruppe($gruppen[$name] ?? $felder, $datensatz);

            $profilGruppen[$name] = [
                'felder' => $felder,
                'zeile'  => $zeile,
                'offen'  => $offenInGruppe,
                'pflicht' => $pflichtInGruppe,
                'punkt'  => $pflichtInGruppe ? 'crit' : 'warn',
            ];
        }

        // R28: nur relevante Felder zaehlen -- sonst haengt jeder EU-Buerger
        // dauerhaft unter 100 %, weil die Non-EU-Gruppe (fuer ihn gar nicht
        // vorhanden) mitgezaehlt wuerde. sichtbareFelderFlach() liefert die
        // Non-EU-Gruppe fuer ihn ohnehin gar nicht erst mit.
        $flach = PortalFieldAccess::sichtbareFelderFlach($gruppen, $datensatz, []);
        $stand = PortalCompleteness::stand($flach, $datensatz);
        // Lohnrelevante Luecken (26.10.2026) — fuer den Start-Kasten; der
        // Ring ($stand) zaehlt weiter alles.
        $lohnFehlt = \Platform\Recruiting\Support\LohnrelevanteFelder::fehlend($flach, $datensatz);

        $profilFelder = [];
        $blattNachweise = [];
        $hinweis = null;
        if ($this->profilGruppe !== null && array_key_exists($this->profilGruppe, $sichtbar)) {
            $hinweis = PortalSectionHints::fuer($this->profilGruppe, $this->duzen);

            // C2 (Critical, Fixrunde 1 zu Aufgabe 6): NUR fuer die OFFENE
            // Gruppe zaehlt der FORMULARSTAND ($this->profilWerte), nicht
            // nur der Datensatz -- alle anderen Gruppen bleiben oben gegen
            // den Datensatz (siehe Kommentar dort, unveraendert). Ohne
            // diesen Rueckfall blieb ein visible_if-Feld wie other_employer
            // unsichtbar, waehrend der Mensch GERADE per Live-Auswahl
            // (is_main_employer hat 'live' => true) von "ja" auf "nein"
            // umstellt: der Formularwert ist schon '0', der Datensatz noch
            // true, also verschwand das Namensfeld nie -- "Nein" war damit
            // unerreichbar, obwohl gespeichert schon lange nicht mehr
            // blockiert (C1). Genau daran haengt die Korrektur zu
            // Steuerklasse VI.
            $offeneGruppeSichtbar = PortalFieldAccess::sichtbareGruppen(
                [$this->profilGruppe => $gruppen[$this->profilGruppe]],
                $datensatz,
                $this->profilWerte,
            )[$this->profilGruppe] ?? [];

            // Auflage 4 (Fixrunde 3, Aufgabe 7, 26.09.2026): dieselbe
            // Reichweite wie bei C2 oben, nur fuer die PFLICHT statt fuer
            // die SICHTBARKEIT. Ohne diesen Rueckfall sah other_employer
            // zwar sichtbar aus (C2), bekam aber nie den roten Rand: sein
            // required_if wurde noch gegen den ALTEN Datensatz (is_main_
            // employer=true) geprueft, waehrend der Mensch GERADE per
            // Live-Auswahl auf "nein" umstellt -- die Pflicht wurde erst
            // beim geblockten Speichern sichtbar, nie vorher. Datensatz
            // bleibt fuer alle ANDEREN Gruppen unangetastet (siehe C2).
            $datensatzOffeneGruppe = $datensatz;
            foreach ($gruppen[$this->profilGruppe] as $schluessel => $meta) {
                if (!array_key_exists($schluessel, $this->profilWerte)) {
                    continue;
                }
                $roh = $this->profilWerte[$schluessel];
                if (trim((string) $roh) === '') {
                    continue;   // leerer Formularwert ist keine Aussage (E16, wie istSichtbar)
                }
                $datensatzOffeneGruppe[$schluessel] = ($meta['type'] ?? 'text') === 'bool'
                    ? PortalBoolValue::parse($roh)
                    : $roh;
            }

            foreach ($offeneGruppeSichtbar as $schluessel => $meta) {
                if (($meta['type'] ?? 'text') === 'file') {
                    // Dateien laufen ueber das Nachweis-Blatt (R20/E8) --
                    // auch hier kein Eingabefeld. Hat das Datei-Feld aber ein
                    // 'upload_if' (Erstbescheinigung, Ersthelfer-Schein) und
                    // gilt es gerade im FORMULAR, steht die Nachweis-Kachel
                    // direkt im Blatt; ein Klick oeffnet dasselbe
                    // Nachweis-Blatt (oeffneUpload/speichereNachweis) wie die
                    // Kacheln im Profil. Ohne 'upload_if' keine Kachel: im
                    // Fenster Schul-/Imma stuenden sonst beide Arten fuer
                    // jeden. Doppelte Codes fasst dieselbe Regel wie unten
                    // zusammen ("da", sobald eine Altspalte belegt ist).
                    $bedingung = $meta['upload_if'] ?? null;
                    $code = ProofTypes::codeForLegacyColumn($schluessel);
                    if (is_array($bedingung) && $bedingung !== [] && $code !== null
                        && PortalFieldRelevance::istRelevant(['required_if' => $bedingung], $datensatzOffeneGruppe)
                    ) {
                        $da = ($datensatz[$schluessel] ?? null) !== null;
                        $blattNachweise[$code] = [
                            'code'  => $code,
                            'label' => ProofTypes::label($code),
                            'da'    => ($blattNachweise[$code]['da'] ?? false) || $da,
                        ];
                    }
                    continue;
                }
                // F4: die fuenf Ablaufdaten stehen im Blatt, aber NUR LESEND
                // -- sie gehoeren dem Nachweis (siehe PortalProfileWriter).
                // Sie bleiben sichtbar, weil das Datum an dieser Stelle die
                // Frage beantwortet, die der Mensch hier hat ("bis wann gilt
                // mein Ausweis?"); nur geaendert wird es ueber den Nachweis.
                $fest = ProofTypes::istAblaufSpalte($schluessel);
                // Steuerklasse 'P' (pauschal, 20.10.2026): nur anzeigen, keine
                // Auswahl -- der Schreibweg verwirft eine Aenderung ohnehin.
                $pauschal = $schluessel === 'tax_class'
                    && strtoupper(trim((string) $employee->tax_class)) === 'P';
                $fehlt = !$fest && !$pauschal
                    && !PortalFieldRelevance::leerErlaubt($meta)
                    && PortalFieldRelevance::istRelevant($meta, $datensatzOffeneGruppe)
                    && trim((string) ($this->profilWerte[$schluessel] ?? '')) === '';
                $profilFelder[$schluessel] = [
                    'type'      => $meta['type'] ?? 'text',
                    'label'     => $meta['label'] ?? $schluessel,
                    'lookup'    => $meta['lookup'] ?? null,
                    'options'   => $meta['options'] ?? null,
                    'maxlength' => $meta['maxlength'] ?? null,
                    'live'      => (bool) ($meta['live'] ?? false),
                    'fehlt'     => $fehlt,
                    'fest'      => $fest,
                    'pauschal'  => $pauschal,
                    // Nur bei 'fest' belegt: das Blatt zeigt den gespeicherten
                    // Stand als Text, es gibt kein Eingabefeld dafuer.
                    'wert'      => $fest ? $this->anzeigewert($employee, $schluessel, $meta) : '',
                ];
            }
        }

        // Kacheln: je Datei-Feld der sichtbaren Gruppen eine Nachweis-Kachel.
        // Doppelte Codes (Vorder-/Rueckseite derselben Art, z. B. Ausweis)
        // werden zusammengefasst -- "da" ist wahr, sobald mindestens eine der
        // Altspalten belegt ist. ProofTypes ist die einzige Zuordnungsstelle
        // (E7-Lehre), keine zweite Liste hier.
        $kachelnDa = [];
        $kachelnReihenfolge = [];
        foreach ($sichtbar as $felder) {
            foreach ($felder as $schluessel => $meta) {
                if (($meta['type'] ?? 'text') !== 'file') {
                    continue;
                }
                $code = ProofTypes::codeForLegacyColumn($schluessel);
                if ($code === null) {
                    continue;
                }
                if (!array_key_exists($code, $kachelnDa)) {
                    $kachelnReihenfolge[] = $code;
                    $kachelnDa[$code] = false;
                }
                if (($datensatz[$schluessel] ?? null) !== null) {
                    $kachelnDa[$code] = true;
                }
            }
        }
        $kacheln = array_map(
            static fn (string $code) => ['code' => $code, 'label' => ProofTypes::label($code), 'da' => $kachelnDa[$code]],
            $kachelnReihenfolge,
        );

        return [
            'gruppen'  => $profilGruppen,
            'stand'    => $stand,
            'lohnFehlt' => $lohnFehlt,
            'felder'   => $profilFelder,
            'hinweis'  => $hinweis,
            'nurLesen' => $employee->readOnlyDisplayFields(),
            'kacheln'  => $kacheln,
            'nachweise' => array_values($blattNachweise),
            'pflicht'  => $pflicht,
        ];
    }

    /**
     * Die GECASTETEN Attributwerte aller Felder aus $gruppen, gelesen mit
     * getAttribute() (nicht getAttributes()) -- der Unterschied ist
     * tragend: visible_if/required_if vergleichen strikt gegen
     * true/false/null, die Rohwerte aus der Datenbank waeren 1/0/null
     * (R27, R28).
     *
     * @param array<string, array<string, array<string,mixed>>> $gruppen
     * @return array<string,mixed>
     */
    private function datensatzWerte(RecEmployee $employee, array $gruppen): array
    {
        $werte = [];
        foreach ($gruppen as $felder) {
            foreach (array_keys($felder) as $schluessel) {
                $werte[$schluessel] = $this->personWert($employee, $schluessel);
            }
        }

        // Der aktuelle Nachweis der PERSON ist die Wahrheit (30.10.2026): ein
        // Vermerk aus der alten Akte hat keine Datei, und ein HR-Upload an der
        // Geschwister-Anstellung steht nicht in den Spalten dieser — ohne das
        // zeigen Ring, Kachel und Gruppe "fehlt", waehrend die Aufgabenliste
        // "liegt vor" sagt. Ablaufdaten kommen ebenso aus dem Nachweis.
        foreach (app(ProofReader::class)->current($employee) as $proof) {
            foreach (ProofTypes::legacyFileColumns($proof->proof_type_code) as $i => $spalte) {
                if (!array_key_exists($spalte, $werte) || $werte[$spalte] !== null) {
                    continue;
                }
                $datei = $i === 0 ? $proof->file_id : $proof->file_back_id;
                if ($datei !== null) {
                    $werte[$spalte] = (int) $datei;
                } elseif ($proof->uploaded_via === \Platform\Recruiting\Services\AltaktenNachweise::QUELLE) {
                    $werte[$spalte] = \Platform\Recruiting\Services\AltaktenNachweise::QUELLE;
                }
            }
            $ablauf = ProofTypes::legacyExpiryColumn($proof->proof_type_code);
            if ($ablauf !== null && $proof->valid_until !== null && array_key_exists($ablauf, $werte)) {
                $werte[$ablauf] = $proof->valid_until;
            }
        }

        return $werte;
    }

    /**
     * Aktive, nicht-Test-Schwestern derselben Person, juengste zuerst
     * (Spec 2026-10-22 §3). Je Request einmal geladen — privat, also kein
     * Livewire-Zustand.
     *
     * @var array<int, list<RecEmployee>>
     */
    private array $schwesternJeAkte = [];

    /** @return list<RecEmployee> */
    private function aktiveSchwestern(RecEmployee $employee): array
    {
        $id = (int) $employee->id;
        if (!array_key_exists($id, $this->schwesternJeAkte)) {
            $this->schwesternJeAkte[$id] = (new PersonSchwestern())->aktive($employee);
        }

        return $this->schwesternJeAkte[$id];
    }

    /**
     * Personenweiter Feldwert (Spec 2026-10-22 §3, PersonDatensatz) — eine
     * Stelle fuer alle Lesewege des Portals: Pflicht/Ring (datensatzWerte),
     * Vorbelegung des Blatts (formularwert), Gruppenzeile (anzeigewert).
     * Gespeichert wird weiter in die geoeffnete Akte (PortalProfileWriter):
     * so heilt sie sich beim ersten Speichern.
     */
    private function personWert(RecEmployee $employee, string $feld): mixed
    {
        $eigen = $employee->getAttribute($feld);
        if (!PersonDatensatz::istLeer($eigen) || !in_array($feld, \Platform\Recruiting\Support\PersonenFelder::SPIEGELN, true)) {
            return $eigen;
        }

        return PersonDatensatz::wert(
            $feld,
            $eigen,
            array_map(fn (RecEmployee $s) => $s->getAttribute($feld), $this->aktiveSchwestern($employee)),
        );
    }

    /**
     * Formularwert fuer ein einzelnes Feld beim Oeffnen eines Blatts --
     * woertlich wie EmployeePortal::loadFieldValues() (Zeilen 232-249):
     * Datum wird zu 'Y-m-d', bool zu '1'/'0', null zu ''.
     */
    private function formularwert(RecEmployee $employee, string $feld): string
    {
        $roh = $this->personWert($employee, $feld);
        if ($roh instanceof \DateTimeInterface) {
            $roh = $roh->format('Y-m-d');
        } elseif (is_bool($roh)) {
            $roh = $roh ? '1' : '0';
        }

        return $roh === null ? '' : (string) $roh;
    }

    /**
     * Anzeigewert fuer ein einzelnes Feld (Gruppenzeile, PortalGroupSummary)
     * -- woertlich wie EmployeePortal::formatDisplayValue() (Zeilen 547-559)
     * inklusive des default-Zweigs, in den inline_select faellt (§1.4
     * Punkt 1: Wert und Beschriftung sind dort derselbe String).
     *
     * OHNE 'file'-Zweig, ANDERS als EmployeePortal::formatDisplayValue()
     * (Entscheidung, Fixrunde 2 zu Aufgabe 6, 26.09.2026): der einzige
     * Aufrufer (profilDaten(), Gruppenzeile) ruft diese Methode seit I1 gar
     * nicht mehr fuer Datei-Felder auf -- sie laufen exklusiv ueber die
     * Kacheln (Vollstaendigkeits-Icons), eine zweite Erscheinung in der Zeile
     * waere Rauschen (die Kacheln zeigen ohnehin, ob eine Datei da ist) und
     * ein Dateiname-Lookup pro Render zusaetzliche Abfragen (allein
     * "Ausweis" drei Datei-Felder). Ein 'file'-Zweig ohne erreichbaren
     * Aufrufer waere Ballast mit einem Test, der nur sich selbst pinnt --
     * deshalb hier bewusst NICHT nachgebaut. Faellt ein Datei-Feld doch
     * durch, landet es im default-Zweig (rohe Id) -- das darf nicht
     * passieren, siehe der Ausschluss in profilDaten().
     */
    private function anzeigewert(RecEmployee $employee, string $feld, array $meta): string
    {
        $wert = $this->personWert($employee, $feld);
        if ($wert === null || $wert === '' || $wert === []) {
            return '';
        }

        $typ = $meta['type'] ?? 'text';

        return match ($typ) {
            'bool'   => $wert ? 'Ja' : 'Nein',
            'lookup' => $this->lookupOptionen($meta['lookup'] ?? '')[(string) $wert] ?? (string) $wert,
            'date'   => $this->anzeigedatum($wert),
            default  => (string) $wert,
        };
    }

    private function anzeigedatum($wert): string
    {
        try {
            if (is_object($wert) && method_exists($wert, 'format')) {
                return $wert->format('d.m.Y');
            }

            return \Carbon\Carbon::parse((string) $wert)->format('d.m.Y');
        } catch (\Throwable) {
            return (string) $wert;
        }
    }

    /**
     * Wer hier Daten sieht, muss sie bei JEDEM Durchgang noch sehen duerfen.
     *
     * mount() laeuft einmal, danach lebt die Seite oft Minuten oder Stunden
     * weiter. In dieser Zeit kann die Dispo sperren, HR den Mitarbeiter
     * stilllegen oder der Pilot zurueckgenommen werden. Ohne diese Pruefung
     * wirkt jede dieser Bremsen erst beim Neuladen.
     */
    private function berechtigterMitarbeiter(): ?RecEmployee
    {
        if ($this->state !== 'verified' || $this->employeeId === null) {
            return null;
        }

        $employee = RecEmployee::find($this->employeeId);

        if (!$employee || !$employee->is_active || $employee->portal_v2_since === null) {
            $this->state = 'weg';

            return null;
        }

        if ($employee->portal_locked_at !== null) {
            $this->state = 'gesperrt';

            return null;
        }

        // Spec HR-Bereich §9.6: ein zurueckgesetztes Konto beendet auch die
        // schon offene Seite — nicht erst beim Neuladen.
        if (!PortalAuth::sitzungGueltig((int) $employee->id)) {
            $this->state = 'unverified';
            $this->displayName = '';
            $this->initialen = '';
            // Offene Gruppe/Dokument tragen Daten in den Snapshot — mit weg.
            $this->profilGruppe = null;
            $this->profilWerte = [];
            $this->dokumentId = null;

            return null;
        }

        return $employee;
    }

    /**
     * Name und Initialen kommen erst NACH der Anmeldung in den Zustand.
     *
     * #[Locked] schuetzt gegen Schreiben, nicht gegen Mitschicken: alles, was
     * hier steht, faehrt im wire:snapshot jeder Antwort mit — also auch auf
     * der Anmeldeseite, die verspricht, dass niemand anders die Daten sieht.
     * Wer nur den weitergeleiteten Link hat, soll daraus nicht den Vornamen
     * lesen koennen.
     */
    private function identitaetLaden(RecEmployee $employee): void
    {
        // Spec 2026-10-16 §4: beim ersten Oeffnen Infos "an neue Mitarbeiter"
        // zustellen — hier, weil beide Wege (Token-Pruefung und Konto) hier
        // durchlaufen. Ein Fehler darf die Anmeldung nicht kosten. Die
        // Ausnahme geht als Kontext ins Log (Meldung + Stack), nie in die
        // Oberflaeche — PortalGleichstandTest Punkt 3.
        try {
            app(DokumentAutoZustellung::class)->fuerErstesOeffnen($employee);
        } catch (\Throwable $e) {
            Log::warning('recruiting.dokumente.auto_zustellung_fehlgeschlagen', ['employee_id' => (int) $employee->id, 'exception' => $e]);
        }

        // Erst NACH der Automatik: eine gerade zugestellte Willkommens-Info
        // gehoert schon in diesen Kasten. Auch hier gilt: kein Fehler kostet
        // die Anmeldung.
        try {
            $this->infoKastenAufnehmen($employee);
        } catch (\Throwable $e) {
            $this->infoKastenIds = [];
            Log::warning('recruiting.dokumente.info_kasten_fehlgeschlagen', ['employee_id' => (int) $employee->id, 'exception' => $e]);
        }

        $this->displayName = $this->vorname($employee);
        $this->initialen   = $this->initialen($employee);

        // Vor der Migration fehlen die Spalten: dann bleibt beides aus.
        // Schalter „Tour für alle“ (17.12.2026): dann braucht es keine Einzel-Freigabe, und „gesehen“
        // zählt über alle Anstellungen der Person. Jeder Fehler heisst: wie ohne Schalter.
        $tourAlle = false;
        $tourGesehen = $employee->getAttribute('portal_tour_gesehen_at') !== null;
        try {
            $tourAlle = app(\Platform\Recruiting\Services\PortalTour::class)->fuerAlle();
            if ($tourAlle && !$tourGesehen) {
                $tourGesehen = DB::table('rec_employees')->whereIn('id', $this->personenIds($employee))
                    ->whereNotNull('portal_tour_gesehen_at')->exists();
            }
        } catch (\Throwable) {
            $tourAlle = false;
        }
        $this->tourFreigegeben = $tourAlle || $employee->getAttribute('portal_tour_freigegeben_at') !== null;
        $this->tourAuto = $this->tourFreigegeben && !$tourGesehen;

        // Portal als App: jeder Fehler heisst „aus“ — nichts hier darf die Anmeldung kosten.
        try {
            $this->appPflicht = app(\Platform\Recruiting\Services\PortalAppStand::class)->fuer($this->personenIds($employee))['stand'];
        } catch (\Throwable) {
            $this->appPflicht = 'aus';
        }
    }

    /** @return list<int> alle Anstellungen derselben Person, die angemeldete zuerst */
    private function personenIds(RecEmployee $employee): array
    {
        try {
            $ids = app(PersonScopeResolver::class)->forEmployee($employee)['ids'];
        } catch (\Throwable) {
            $ids = [];
        }

        return array_values(array_unique(array_merge([(int) $employee->id], array_map('intval', $ids))));
    }

    /**
     * Die Seite meldet beim Laden, wie sie laeuft (Baustein D): gemerkt wird nur, was aus der App kommt.
     * Ohne Neuaufbau; ohne gueltige Sitzung zeigt die Seite sofort die Anmeldung (wie tourGesehen).
     */
    public function appStand(bool $alsApp, string $push = ''): void
    {
        $employee = $this->berechtigterMitarbeiter();
        if ($employee === null) {
            return;
        }
        $this->skipRender();
        try {
            app(\Platform\Recruiting\Services\PortalAppStand::class)
                ->appGemeldet((int) $employee->team_id, (int) $employee->id, $alsApp, mb_substr($push, 0, 12));
        } catch (\Throwable) {
            // der Stand ist Beiwerk
        }
    }

    /**
     * „Trotzdem weiter im Browser“ mit Grund (Baustein D). true = gespeichert. Durchgelassen wird die
     * Person fuer diesen Besuch in jedem Fall — niemand steht vor verschlossenem Portal.
     */
    public function appGehtNicht(string $grund, string $geraet = ''): bool
    {
        $employee = $this->berechtigterMitarbeiter();
        if ($employee === null) {
            return false;
        }
        $this->skipRender();
        try {
            return app(\Platform\Recruiting\Services\PortalAppStand::class)->weiterImBrowser(
                (int) $employee->team_id, (int) $employee->id, $this->personenIds($employee), mb_substr($grund, 0, 24), mb_substr($geraet, 0, 12),
            );
        } catch (\Throwable) {
            return false;
        }
    }

    /**
     * Die Tour wurde beendet oder übersprungen: sie startet danach nicht mehr
     * von selbst — für alle Anstellungen derselben Person, sonst käme sie über
     * den zweiten Link noch einmal. Ein Fehler hier darf nichts kaputtmachen.
     * Ohne Neuaufbau (skipRender) — ausser die Sitzung ist inzwischen
     * abgelaufen oder gesperrt: dann soll die Seite sofort Anmeldung bzw.
     * Sperre zeigen wie bei jeder anderen Aktion (Review 11.12.).
     */
    public function tourGesehen(): void
    {
        $employee = $this->berechtigterMitarbeiter();
        if ($employee === null || !$this->tourFreigegeben) {
            return;
        }

        $this->skipRender();
        $this->tourAuto = false;

        try {
            $ids = app(PersonScopeResolver::class)->forEmployee($employee)['ids'];
            $ids = array_values(array_unique(array_merge([(int) $employee->id], array_map('intval', $ids))));

            // Bei „Tour für alle“ gibt es keine Einzel-Freigabe, an der man es festmachen könnte.
            $alle = app(\Platform\Recruiting\Services\PortalTour::class)->fuerAlle();

            DB::table('rec_employees')
                ->whereIn('id', $ids)
                ->when(!$alle, fn ($q) => $q->whereNotNull('portal_tour_freigegeben_at'))
                ->whereNull('portal_tour_gesehen_at')
                ->update(['portal_tour_gesehen_at' => now()]);
        } catch (\Throwable $e) {
            Log::warning('recruiting.portal.tour_gesehen_fehlgeschlagen', ['employee_id' => (int) $employee->id, 'exception' => $e]);
        }
    }

    /**
     * Aus dem Status eine Farbe und einen Satz machen — hier und nicht in
     * Blade, damit die Ansicht nichts entscheidet und das Mapping pruefbar
     * bleibt. Rot heisst: er kann nicht arbeiten. Gelb: es laeuft auf etwas zu.
     *
     * @param  list<array{code:string, label:string, status:string, valid_until:?string, offen:bool}> $zeilen
     * @return list<array{code:string, label:string, punkt:string, text:string, offen:bool}>
     */
    public static function dekoriert(array $zeilen): array
    {
        return array_map(static function (array $z): array {
            $datum = $z['valid_until'] !== null
                ? \Carbon\Carbon::parse($z['valid_until'])->format('d.m.Y')
                : null;

            [$punkt, $text] = match ($z['status']) {
                ProofChecklist::ABGELAUFEN => ['crit', 'Abgelaufen am ' . $datum],
                ProofChecklist::FEHLT      => ['crit', ($z['ohne_datum'] ?? false) ? 'Gültig-bis-Datum fehlt – bitte neu hochladen' : 'Fehlt noch'],
                ProofChecklist::LAEUFT_AB  => ['warn', 'Läuft ab am ' . $datum],
                default                    => ['ok', $datum !== null ? 'Gültig bis ' . $datum : 'Liegt vor'],
            };

            return ['code' => $z['code'], 'label' => $z['label'], 'punkt' => $punkt, 'text' => $text, 'offen' => $z['offen']];
        }, $zeilen);
    }

    /**
     * Die offenen Punkte des Kastens (OffenePunkte::fuer(); seit Markus
     * 14.10.2026 "Noch zu erledigen", ohne Einsatz-Bezug) um Farbe
     * und Satz erweitern -- aus der dekorierten Nachweisliste, NICHT aus
     * einer zweiten Zuordnung: dekoriert() bleibt die einzige Stelle, die
     * Status in Farbe und Satz uebersetzt. Verbunden wird ueber den Code.
     *
     * Ein Punkt ohne Gegenstueck faellt nicht heraus (ein offener Nachweis
     * darf nie verschwinden); er bleibt anklickbar, nur ohne Satz.
     *
     * @param  list<array{code:string, label:string, status:string, ko:bool}> $punkte
     * @param  list<array{code:string, label:string, punkt:string, text:string, offen:bool}> $dekoriert
     * @return list<array{code:string, label:string, status:string, ko:bool, punkt:string, text:string}>
     */
    public static function punkteMitSaetzen(array $punkte, array $dekoriert): array
    {
        $nachCode = [];
        foreach ($dekoriert as $zeile) {
            $nachCode[$zeile['code']] = $zeile;
        }

        return array_map(static function (array $p) use ($nachCode): array {
            $deko = $nachCode[$p['code']] ?? null;

            return $p + [
                'punkt' => $deko['punkt'] ?? 'crit',
                'text'  => $deko['text'] ?? '',
            ];
        }, $punkte);
    }

    /**
     * Die Anstellungen DER PERSON, nicht nur die des Tokens — wer bei
     * RHEINGEDECK und MA arbeitet, soll beides sehen (Canvas 68).
     */
    private function anstellungen(RecEmployee $employee): Collection
    {
        $ids = app(PersonScopeResolver::class)->forEmployee($employee)['ids'];

        return RecEmployee::query()
            ->whereIn('id', $ids)
            ->where('is_active', true)
            ->orderBy('id')
            // portal_token/portal_v2_since: die Karte verlinkt die anderen
            // Anstellungen (Markus 12.10.2026, Hauptarbeitgeber je Anstellung).
            ->get(['id', 'personnel_number', 'company', 'employment_type', 'portal_token', 'portal_v2_since']);
    }

    private function vorname(RecEmployee $employee): string
    {
        return trim((string) ($employee->first_name ?? '')) ?: 'zusammen';
    }

    private function initialen(RecEmployee $employee): string
    {
        $teile = array_filter([$employee->first_name, $employee->last_name]);
        $kurz = implode('', array_map(fn ($t) => mb_strtoupper(mb_substr(trim((string) $t), 0, 1)), $teile));

        return $kurz !== '' ? $kurz : '·';
    }
}
