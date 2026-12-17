<?php

namespace Platform\Recruiting\Jobs;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;
use Platform\Recruiting\Models\RecEmployee;
use Platform\Recruiting\Models\RecPushAbo;
use Platform\Recruiting\Services\Push\PushTransport;
use Platform\Recruiting\Services\Zas\Dispo\DispoIdentityResolver;

/**
 * Push ans Mitarbeiter-Portal (Spec Jobs anbieten 6.7, Markus 13.11.2026).
 * Je Person alle Abos ihrer Identitaets-Gruppe (Ankerwechsel verliert kein Geraet).
 * Text ohne Kunde, Ort, Uhrzeit, Dokumenttitel oder Nachweisart — er steht auf dem Sperrbildschirm.
 * Wirft nie: ein Push-Fehler darf nichts anderes beruehren.
 */
class SendPortalPush implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public const ART_ANGEBOTE = 'angebote';
    public const ART_PROBE = 'probe';
    // Weitere Anlaesse (Sebastian 10.12.2026): ZUSAETZLICH zur WhatsApp, nie statt ihr — ausgeloest genau dort,
    // wo die WhatsApp erfolgreich rausging (PortalPushHinweis). Texte allgemein, ohne Einzelheiten.
    public const ART_EINSATZ = 'einsatz';
    public const ART_EINSATZ_INFO = 'einsatz_info';
    public const ART_DOKUMENT = 'dokument';
    public const ART_INFO = 'info';
    public const ART_VORSCHUSS_FREIGEGEBEN = 'vorschuss_freigegeben';
    public const ART_VORSCHUSS_UEBERWIESEN = 'vorschuss_ueberwiesen';
    public const ART_VORSCHUSS_ABGELEHNT = 'vorschuss_abgelehnt';
    public const ART_VERTRAG = 'vertrag';
    public const ART_NACHWEIS = 'nachweis';
    public const ART_AUFGABEN = 'aufgaben';
    // Erinnerung ans Auschecken (Markus 16.12.2026: „Keine WhatsApp kostet unser Geld“ — nur als Benachrichtigung).
    public const ART_NOCH_EINGECHECKT = 'noch_eingecheckt';
    public const ART_AUSCHECK_FRIST = 'auscheck_frist';

    /** Arten, die PortalPush::hinweis() annimmt. */
    public const HINWEIS_ARTEN = [
        self::ART_EINSATZ, self::ART_EINSATZ_INFO, self::ART_DOKUMENT, self::ART_INFO, self::ART_VERTRAG,
        self::ART_VORSCHUSS_FREIGEGEBEN, self::ART_VORSCHUSS_UEBERWIESEN, self::ART_VORSCHUSS_ABGELEHNT, self::ART_NACHWEIS, self::ART_AUFGABEN,
        self::ART_NOCH_EINGECHECKT, self::ART_AUSCHECK_FRIST,
    ];

    private const TEXTE = [
        self::ART_ANGEBOTE => ['title' => 'Neue Einsätze für dich', 'body' => 'Schau ins Portal und sag zu.'],
        self::ART_PROBE => ['title' => 'Benachrichtigungen sind eingeschaltet', 'body' => 'So melden wir uns, wenn es etwas Neues für dich gibt.'],
        self::ART_EINSATZ => ['title' => 'Dein Einsatz wartet auf dich', 'body' => 'Bitte schau ins Portal und bestätige ihn.'],
        self::ART_EINSATZ_INFO => ['title' => 'Neue Infos zu deinem Einsatz', 'body' => 'Schau ins Portal.'],
        self::ART_DOKUMENT => ['title' => 'Neues Dokument für dich', 'body' => 'Es liegt im Portal für dich bereit.'],
        self::ART_INFO => ['title' => 'Neue Info für dich', 'body' => 'Schau ins Portal.'],
        // Vorschuss (Sebastian 10.12.2026): die Phase steht im Titel, NIE ein Betrag.
        self::ART_VORSCHUSS_FREIGEGEBEN => ['title' => 'Dein Vorschuss wurde freigegeben', 'body' => 'Er wird jetzt überwiesen. Mehr im Portal.'],
        // Bewusst NICHT „wurde überwiesen“ (Sebastian 10.12.2026): gemeldet wird beim Herunterladen der Datei —
        // das Geld ist dann noch nicht bei der Bank, und eine verworfene Datei meldet mit der naechsten noch einmal.
        self::ART_VORSCHUSS_UEBERWIESEN => ['title' => 'Dein Vorschuss ist unterwegs', 'body' => 'Die Überweisung ist in Arbeit.'],
        self::ART_VORSCHUSS_ABGELEHNT => ['title' => 'Dein Vorschuss wurde abgelehnt', 'body' => 'Mehr im Portal.'],
        self::ART_VERTRAG => ['title' => 'Ein Dokument wartet auf deine Unterschrift', 'body' => 'Du findest es im Portal.'],
        self::ART_NACHWEIS => ['title' => 'Bitte aktualisiere deine Unterlagen', 'body' => 'Im Portal ist etwas für dich offen.'],
        self::ART_AUFGABEN => ['title' => 'Im Portal ist etwas für dich offen', 'body' => 'Bitte schau kurz rein.'],
        // Ohne Uhrzeit und ohne Veranstaltung: steht auf dem Sperrbildschirm.
        self::ART_NOCH_EINGECHECKT => ['title' => 'Du bist noch eingecheckt', 'body' => 'Bitte check im Portal aus, wenn du fertig bist.'],
        self::ART_AUSCHECK_FRIST => ['title' => 'Du bist noch eingecheckt', 'body' => 'Auschecken geht nur noch kurze Zeit.'],
    ];

    /** Reiter, in dem der Tipp auf die Benachrichtigung landet (PortalShell::REITER); sonst „Einsätze“. */
    private const REITER = [
        self::ART_DOKUMENT => 'docs',
        self::ART_INFO => 'docs',
        self::ART_VORSCHUSS_FREIGEGEBEN => 'start',
        self::ART_VORSCHUSS_UEBERWIESEN => 'start',
        self::ART_VORSCHUSS_ABGELEHNT => 'start',
        self::ART_VERTRAG => 'docs',
        self::ART_NACHWEIS => 'docs',
        self::ART_AUFGABEN => 'start',
        self::ART_NOCH_EINGECHECKT => 'start',
        self::ART_AUSCHECK_FRIST => 'start',
    ];

    public int $tries = 1;
    public int $timeout = 600;

    /** @param list<int> $employeeIds */
    public function __construct(
        public readonly array $employeeIds,
        public readonly string $art,
    ) {
    }

    public function handle(PushTransport $transport, DispoIdentityResolver $identitaet): void
    {
        try {
            $this->senden($transport, $identitaet);
        } catch (\Throwable $e) {
            self::log('warning', 'recruiting.portal_push.abgebrochen', ['art' => $this->art, 'fehler' => $e->getMessage()]);
        }
    }

    private function senden(PushTransport $transport, DispoIdentityResolver $identitaet): void
    {
        $text = self::TEXTE[$this->art] ?? null;
        $ids = array_values(array_unique(array_map('intval', $this->employeeIds)));
        if ($text === null || $ids === []) {
            return;
        }

        $personen = [];
        foreach ($identitaet->groupsFor($ids) as $gruppe) {
            array_push($personen, ...$gruppe);
        }
        $abos = RecPushAbo::query()->whereIn('rec_employee_id', array_values(array_unique($personen)))->orderBy('id')->get();
        if ($abos->isEmpty()) {
            return;
        }
        // Link auf den Datensatz, an dem das Abo haengt — dessen Portal hat das Geraet eingeschaltet.
        // Ist DIESER Datensatz deaktiviert oder sein Portal gesperrt, geht an sein Geraet nichts (Review 10.12.):
        // der Tipp fuehrte nur auf den Sperrbildschirm.
        $tokens = RecEmployee::query()
            ->whereIn('id', $abos->pluck('rec_employee_id')->unique()->all())
            ->where('is_active', true)
            ->whereNull('portal_locked_at')
            ->pluck('portal_token', 'id');

        $zaehler = ['ok' => 0, 'erloschen' => 0, 'fehler' => 0];
        foreach ($abos as $abo) {
            $token = (string) ($tokens[$abo->rec_employee_id] ?? '');
            if ($token === '') {
                continue;
            }
            $payload = $text + ['url' => '/recruiting/mitarbeiter/neu/' . rawurlencode($token) . '?tab=' . (self::REITER[$this->art] ?? 'jobs')];

            try {
                $ergebnis = $transport->senden($abo, $payload);
            } catch (\Throwable $e) {
                $ergebnis = 'fehler';
            }

            try {
                if ($ergebnis === 'ok') {
                    $abo->forceFill(['last_ok_at' => now()])->save();
                } elseif ($ergebnis === 'erloschen') {
                    $abo->delete();
                }
            } catch (\Throwable) {
                // DB-Schluckauf bei einem Abo darf die uebrigen nicht aufhalten.
            }
            $zaehler[$ergebnis] = ($zaehler[$ergebnis] ?? 0) + 1;
        }

        self::log('info', 'recruiting.portal_push.gesendet', ['art' => $this->art, 'personen' => count($ids)] + $zaehler);
    }

    /** Ohne Log-Bindung (handgebauter Container im Test) still. */
    private static function log(string $stufe, string $nachricht, array $kontext): void
    {
        try {
            Log::{$stufe}($nachricht, $kontext);
        } catch (\Throwable) {
        }
    }
}
