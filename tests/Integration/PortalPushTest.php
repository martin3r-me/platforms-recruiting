<?php

namespace Platform\Recruiting\Tests\Integration;

use Illuminate\Config\Repository as ConfigRepository;
use Illuminate\Container\Container;
use Illuminate\Database\Capsule\Manager as Capsule;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Events\Dispatcher;
use Illuminate\Support\Facades\Facade;
use PHPUnit\Framework\TestCase;
use Platform\Crm\Models\CrmContactLink;
use Platform\Recruiting\Jobs\SendPortalPush;
use Platform\Recruiting\Models\RecEmployee;
use Platform\Recruiting\Models\RecPushAbo;
use Platform\Recruiting\Services\Push\PortalPushHinweis;
use Platform\Recruiting\Services\Push\PortalPush;
use Platform\Recruiting\Services\Push\PushAbos;
use Platform\Recruiting\Services\Push\PushTransport;
use Platform\Recruiting\Services\Push\WebPortalPush;
use Platform\Recruiting\Services\Zas\Dispo\DispoIdentityResolver;

/**
 * Push im Server (Spec Jobs anbieten 6.7, Markus 13.11.2026): Abos speichern,
 * Job sendet ueber eine Transport-Attrappe — die echte Bibliothek ist im
 * Test-vendor nicht vorhanden und wird hier nie geladen.
 */
class PortalPushTest extends TestCase
{
    private const TEAM = 601;

    public static function setUpBeforeClass(): void
    {
        $container = Container::getInstance();
        $capsule = new Capsule();
        $capsule->addConnection(['driver' => 'sqlite', 'database' => ':memory:']);
        $capsule->setEventDispatcher(new Dispatcher($container));
        $capsule->setAsGlobal();
        $capsule->bootEloquent();
        Model::unguard();
        Model::clearBootedModels();
        $container->instance('db', $capsule->getDatabaseManager());
        $container->instance('db.schema', $capsule->getConnection()->getSchemaBuilder());
        Facade::setFacadeApplication($container);
        self::config([]);
        self::runMigrations();
    }

    public static function tearDownAfterClass(): void
    {
        Container::getInstance()->forgetInstance('config');
        Facade::clearResolvedInstances();
    }

    protected function setUp(): void
    {
        foreach (['rec_push_abos', 'rec_employees', 'crm_contact_links'] as $t) {
            Capsule::table($t)->delete();
        }
        self::config([]);
    }

    private static function config(array $vapid): void
    {
        Container::getInstance()->instance('config', new ConfigRepository([
            'recruiting' => ['zas' => ['inbound_team_id' => self::TEAM], 'push' => ['vapid' => $vapid]],
        ]));
    }

    private function employee(string $pnr): int
    {
        return (int) RecEmployee::create([
            'team_id' => self::TEAM, 'first_name' => 'Anna', 'last_name' => 'Muster', 'personnel_number' => $pnr,
            'phone' => '+49 172 1', 'portal_token' => 'tok-' . $pnr, 'is_active' => true,
        ])->id;
    }

    private function link(int $employeeId, int $contactId): void
    {
        Capsule::table('crm_contact_links')->insert([
            'uuid' => 'lnk-' . $employeeId . '-' . $contactId, 'contact_id' => $contactId, 'team_id' => self::TEAM,
            'created_by_user_id' => 1, 'linkable_id' => $employeeId, 'linkable_type' => (new RecEmployee())->getMorphClass(),
            'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    private function abo(int $employeeId, string $geraet): RecPushAbo
    {
        $endpoint = 'https://push.example.org/' . $geraet;

        return RecPushAbo::create(['rec_employee_id' => $employeeId, 'endpoint' => $endpoint, 'endpoint_hash' => RecPushAbo::hash($endpoint),
            'p256dh' => 'BPkey-' . $geraet, 'auth' => 'auth-' . $geraet]);
    }

    /** Transport-Attrappe: Antwort je Endpunkt, merkt sich jede Sendung, wirft auf Wunsch. */
    private function transport(string $antwort = 'ok', bool $wirft = false): PushTransport
    {
        return new class($antwort, $wirft) implements PushTransport {
            /** @var list<array{endpoint:string, payload:array}> */
            public array $sendungen = [];

            public function __construct(private string $antwort, private bool $wirft)
            {
            }

            public function senden(RecPushAbo $abo, array $payload): string
            {
                $this->sendungen[] = ['endpoint' => $abo->endpoint, 'payload' => $payload];
                if ($this->wirft) {
                    throw new \RuntimeException('Push-Dienst weg');
                }

                return $this->antwort;
            }
        };
    }

    private function laufen(SendPortalPush $job, PushTransport $transport): void
    {
        $job->handle($transport, new DispoIdentityResolver());
    }

    public function test_person_mit_zwei_abos_bekommt_zwei_sendungen_und_last_ok_at(): void
    {
        $anna = $this->employee('RG1');
        $this->abo($anna, 'handy');
        $this->abo($anna, 'tablet');
        $t = $this->transport('ok');

        $this->laufen(new SendPortalPush([$anna], 'angebote'), $t);

        $this->assertCount(2, $t->sendungen);
        $this->assertSame(2, RecPushAbo::query()->whereNotNull('last_ok_at')->count());
    }

    public function test_payload_text_exakt_und_ohne_einsatzdetails(): void
    {
        $anna = $this->employee('RG2');
        $this->abo($anna, 'handy');
        $t = $this->transport('ok');

        $this->laufen(new SendPortalPush([$anna], 'angebote'), $t);

        $this->assertSame([
            'title' => 'Neue Einsätze für dich',
            'body' => 'Schau ins Portal und sag zu.',
            'url' => '/recruiting/mitarbeiter/neu/tok-RG2?tab=jobs',
        ], $t->sendungen[0]['payload']);
    }

    public function test_probe_text_exakt(): void
    {
        $anna = $this->employee('RG3');
        $this->abo($anna, 'handy');
        $t = $this->transport('ok');

        $this->laufen(new SendPortalPush([$anna], 'probe'), $t);

        $this->assertSame([
            'title' => 'Benachrichtigungen sind eingeschaltet',
            'body' => 'So melden wir uns, wenn es etwas Neues für dich gibt.',
            'url' => '/recruiting/mitarbeiter/neu/tok-RG3?tab=jobs',
        ], $t->sendungen[0]['payload']);
    }

    public function test_erloschen_loescht_abo(): void
    {
        $anna = $this->employee('RG4');
        $this->abo($anna, 'handy');

        $this->laufen(new SendPortalPush([$anna], 'angebote'), $this->transport('erloschen'));

        $this->assertSame(0, RecPushAbo::query()->count());
    }

    public function test_fehler_laesst_abo_stehen_und_wirft_nicht(): void
    {
        $anna = $this->employee('RG5');
        $this->abo($anna, 'handy');

        $this->laufen(new SendPortalPush([$anna], 'angebote'), $this->transport('fehler'));

        $abo = RecPushAbo::query()->sole();
        $this->assertNull($abo->last_ok_at);
    }

    public function test_werfende_attrappe_beendet_job_ohne_ausnahme_und_versucht_alle(): void
    {
        $anna = $this->employee('RG6');
        $this->abo($anna, 'handy');
        $this->abo($anna, 'tablet');
        $t = $this->transport('ok', true);

        $this->laufen(new SendPortalPush([$anna], 'angebote'), $t);

        $this->assertCount(2, $t->sendungen);
        $this->assertSame(2, RecPushAbo::query()->count());
    }

    public function test_abo_am_alt_datensatz_derselben_gruppe_wird_erreicht_mit_dessen_token(): void
    {
        $rg = $this->employee('RG7');
        $ma = $this->employee('MA7');
        $this->link($rg, 900);
        $this->link($ma, 900);
        $this->abo($rg, 'altes-handy');
        $t = $this->transport('ok');

        $this->laufen(new SendPortalPush([$ma], 'angebote'), $t);

        $this->assertCount(1, $t->sendungen);
        $this->assertSame('/recruiting/mitarbeiter/neu/tok-RG7?tab=jobs', $t->sendungen[0]['payload']['url']);
    }

    public function test_doppelte_person_in_der_liste_sendet_je_abo_einmal(): void
    {
        $rg = $this->employee('RG8');
        $ma = $this->employee('MA8');
        $this->link($rg, 901);
        $this->link($ma, 901);
        $this->abo($rg, 'handy');
        $t = $this->transport('ok');

        $this->laufen(new SendPortalPush([$rg, $ma], 'angebote'), $t);

        $this->assertCount(1, $t->sendungen);
    }

    public function test_fremde_person_bekommt_nichts(): void
    {
        $anna = $this->employee('RG9');
        $ben = $this->employee('RG10');
        $this->abo($ben, 'handy');
        $t = $this->transport('ok');

        $this->laufen(new SendPortalPush([$anna], 'angebote'), $t);

        $this->assertSame([], $t->sendungen);
    }

    public function test_speichern_gleicher_endpunkt_zwei_personen_eine_zeile_zweite_person(): void
    {
        $anna = $this->employee('RG11');
        $ben = $this->employee('RG12');
        $abo = ['endpoint' => 'https://fcm.googleapis.com/fcm/send/abc', 'keys' => ['p256dh' => 'BPkey', 'auth' => 'authkey']];

        $this->assertTrue((new PushAbos())->speichern($anna, $abo, 'Firefox'));
        $this->assertTrue((new PushAbos())->speichern($ben, $abo, 'Safari'));

        $zeile = RecPushAbo::query()->sole();
        $this->assertSame($ben, $zeile->rec_employee_id);
        $this->assertSame(RecPushAbo::hash($abo['endpoint']), $zeile->endpoint_hash);
        $this->assertSame('Safari', $zeile->user_agent);
    }

    /** Gesamtpruefung Minor 4: hoechstens 10 Abos je Person (Identitaets-Gruppe); Wiederholung zaehlt nicht. */
    public function test_speichern_hoechstens_zehn_abos_je_gruppe(): void
    {
        $anna = $this->employee('RG40');
        $annaAlt = $this->employee('RG41');
        $ben = $this->employee('RG42');
        $abos = new PushAbos();
        $keys = ['p256dh' => 'BPkey', 'auth' => 'authkey'];
        $ep = fn (string $g) => ['endpoint' => 'https://fcm.googleapis.com/fcm/send/' . $g, 'keys' => $keys];

        for ($i = 1; $i <= 6; $i++) {
            $this->assertTrue($abos->speichern($anna, $ep('a' . $i), null, [$anna, $annaAlt]));
        }
        for ($i = 1; $i <= 4; $i++) {
            $this->assertTrue($abos->speichern($annaAlt, $ep('alt' . $i), null, [$anna, $annaAlt]), 'Alt-Datensatz zaehlt zur Gruppe');
        }

        $this->assertFalse($abos->speichern($anna, $ep('elftes'), null, [$anna, $annaAlt]), 'elftes neues Abo abgelehnt');
        $this->assertTrue($abos->speichern($anna, $ep('a3'), 'neu', [$anna, $annaAlt]), 'vorhandenen Endpunkt erneut speichern zaehlt nicht');
        $this->assertTrue($abos->speichern($anna, $ep('alt2'), null, [$anna, $annaAlt]), 'Abo innerhalb der Gruppe umhaengen zaehlt nicht');
        $this->assertSame(10, RecPushAbo::query()->count());

        $this->assertTrue($abos->speichern($ben, $ep('ben1'), null, [$ben]), 'andere Person hat eigene Grenze');
        $this->assertTrue($abos->speichern($ben, $ep('a1'), null, [$ben]), 'Besitzerwechsel eines Geraets zu einer Person unter der Grenze geht');
    }

    public function test_speichern_lehnt_http_und_kaputte_abos_ab(): void
    {
        $anna = $this->employee('RG13');
        $abos = new PushAbos();
        $keys = ['p256dh' => 'BPkey', 'auth' => 'authkey'];

        $this->assertFalse($abos->speichern($anna, ['endpoint' => 'http://push.example.org/x', 'keys' => $keys], null));
        $this->assertFalse($abos->speichern($anna, ['endpoint' => 'https://push.example.org/' . str_repeat('x', 2100), 'keys' => $keys], null));
        $this->assertFalse($abos->speichern($anna, ['endpoint' => 'https://push.example.org/x', 'keys' => ['p256dh' => '', 'auth' => 'a']], null));
        $this->assertFalse($abos->speichern($anna, ['endpoint' => 'https://push.example.org/x', 'keys' => ['p256dh' => str_repeat('a', 300), 'auth' => 'a']], null));
        $this->assertFalse($abos->speichern($anna, ['endpoint' => 'https://push.example.org/x'], null));
        $this->assertSame(0, RecPushAbo::query()->count());
    }

    public function test_loeschen_nur_in_der_eigenen_gruppe(): void
    {
        $anna = $this->employee('RG14');
        $ben = $this->employee('RG15');
        $fremd = $this->abo($ben, 'bens-handy');
        $eigen = $this->abo($anna, 'annas-handy');
        $abos = new PushAbos();

        $abos->loeschen($anna, [$anna], $fremd->endpoint);
        $this->assertSame(2, RecPushAbo::query()->count(), 'Fremdes Abo bleibt.');

        $abos->loeschen($anna, [$anna], $eigen->endpoint);
        $this->assertSame([$fremd->id], RecPushAbo::query()->pluck('id')->map(fn ($v) => (int) $v)->all());
    }

    /** WebPortalPush mit Einreih-Naht: merkt sich Jobs statt sie abzuschicken; Bibliothek wahlweise „da“. */
    private function portalPush(bool $bibliothek): WebPortalPush
    {
        return new class($bibliothek) extends WebPortalPush {
            /** @var list<SendPortalPush> */
            public array $eingereiht = [];

            public function __construct(private bool $bibliothek)
            {
            }

            protected function bibliothekVorhanden(): bool
            {
                return $this->bibliothek;
            }

            protected function einreihen(SendPortalPush $job): void
            {
                $this->eingereiht[] = $job;
            }
        };
    }

    public function test_aktiv_false_ohne_schluessel_und_dann_kein_einreihen(): void
    {
        $push = $this->portalPush(true);

        $this->assertFalse($push->aktiv());
        $push->neueAngebote([1, 2]);
        $push->probe(1);

        $this->assertSame([], $push->eingereiht);
    }

    public function test_aktiv_false_ohne_bibliothek_auch_mit_schluesseln(): void
    {
        self::config(['public' => 'pub', 'private' => 'priv', 'subject' => 'mailto:hr@example.org']);

        $this->assertFalse($this->portalPush(false)->aktiv());
        // Die echte Klasse folgt dem, was installiert ist — seit dem Bump vom
        // 13.11.2026 liegt die Bibliothek im Test-vendor, der Test darf nicht
        // davon abhaengen, ob sie da ist.
        $this->assertSame(class_exists(\Minishlink\WebPush\WebPush::class), (new WebPortalPush())->aktiv());
    }

    public function test_aktiv_reiht_angebote_und_probe_ein_leere_liste_nicht(): void
    {
        self::config(['public' => 'pub', 'private' => 'priv', 'subject' => 'mailto:hr@example.org']);
        $push = $this->portalPush(true);

        $this->assertTrue($push->aktiv());
        $push->neueAngebote([]);
        $push->neueAngebote([5, 6]);
        $push->probe(7);

        $this->assertCount(2, $push->eingereiht);
        $this->assertSame([5, 6], $push->eingereiht[0]->employeeIds);
        $this->assertSame('angebote', $push->eingereiht[0]->art);
        $this->assertSame([7], $push->eingereiht[1]->employeeIds);
        $this->assertSame('probe', $push->eingereiht[1]->art);
    }

    private static function runMigrations(): void
    {
        $own = dirname(__DIR__, 2);
        $crm = self::packageRootOf(CrmContactLink::class);
        $files = [
            [$own, 'database/migrations/2026_05_20_000001_create_rec_employees_table.php'],
            [$own, 'database/migrations/2026_10_21_000001_add_is_test_to_rec_employees.php'],
            [$own, 'database/migrations/2026_05_22_000001_add_personnel_number_to_rec_employees.php'],
            [$own, 'database/migrations/2026_08_24_000004_add_portal_lock_to_rec_employees.php'],
            [$own, 'database/migrations/2026_11_13_000002_create_rec_push_abos_table.php'],
            [$crm, 'database/migrations/2024_01_01_000020_create_crm_contact_links_table.php'],
        ];
        foreach ($files as [$root, $relative]) {
            $path = $root . '/' . $relative;
            if (!file_exists($path)) {
                throw new \RuntimeException("Migration fehlt: {$path}");
            }
            (require $path)->up();
        }
    }

    private static function packageRootOf(string $class): string
    {
        $dir = dirname((string) (new \ReflectionClass($class))->getFileName());
        while ($dir !== '/' && !file_exists($dir . '/composer.json')) {
            $dir = dirname($dir);
        }

        return $dir;
    }

    /**
     * Weitere Anlaesse (Sebastian 10.12.2026). Texte wörtlich: sie stehen auf dem Sperrbildschirm und nennen
     * weder Kunde, Ort, Uhrzeit noch Dokumenttitel oder Nachweisart. Der Tipp landet im passenden Reiter.
     */
    public function test_hinweis_arten_text_und_reiter_exakt(): void
    {
        $anna = $this->employee('RG40');
        $this->abo($anna, 'handy');
        $erwartet = [
            'einsatz' => ['Dein Einsatz wartet auf dich', 'Bitte schau ins Portal und bestätige ihn.', 'jobs'],
            'einsatz_info' => ['Neue Infos zu deinem Einsatz', 'Schau ins Portal.', 'jobs'],
            'dokument' => ['Neues Dokument für dich', 'Es liegt im Portal für dich bereit.', 'docs'],
            'info' => ['Neue Info für dich', 'Schau ins Portal.', 'docs'],
            'vertrag' => ['Ein Dokument wartet auf deine Unterschrift', 'Du findest es im Portal.', 'docs'],
            // Vorschuss (Sebastian 10.12.2026): die Phase im Titel, nie ein Betrag; der Tipp landet auf der Startseite.
            'vorschuss_freigegeben' => ['Dein Vorschuss wurde freigegeben', 'Er wird jetzt überwiesen. Mehr im Portal.', 'start'],
            'vorschuss_ueberwiesen' => ['Dein Vorschuss ist unterwegs', 'Die Überweisung ist in Arbeit.', 'start'],
            'vorschuss_abgelehnt' => ['Dein Vorschuss wurde abgelehnt', 'Mehr im Portal.', 'start'],
            'nachweis' => ['Bitte aktualisiere deine Unterlagen', 'Im Portal ist etwas für dich offen.', 'docs'],
            'aufgaben' => ['Im Portal ist etwas für dich offen', 'Bitte schau kurz rein.', 'start'],
            // Erinnerung ans Auschecken (Markus 16.12.2026: nur Benachrichtigung, keine WhatsApp): ohne Uhrzeit, ohne Veranstaltung.
            'noch_eingecheckt' => ['Du bist noch eingecheckt', 'Bitte check im Portal aus, wenn du fertig bist.', 'start'],
            'auscheck_frist' => ['Du bist noch eingecheckt', 'Auschecken geht nur noch kurze Zeit.', 'start'],
        ];
        $this->assertSame(array_keys($erwartet), SendPortalPush::HINWEIS_ARTEN);

        foreach ($erwartet as $art => [$titel, $text, $reiter]) {
            $t = $this->transport('ok');
            $this->laufen(new SendPortalPush([$anna], $art), $t);
            $this->assertSame([[
                'title' => $titel, 'body' => $text, 'url' => '/recruiting/mitarbeiter/neu/tok-RG40?tab=' . $reiter,
            ]], array_column($t->sendungen, 'payload'), $art);
            $this->assertContains($reiter, \Platform\Recruiting\Livewire\Public\PortalShell::REITER);
        }
    }

    public function test_gesperrtes_oder_deaktiviertes_portal_bekommt_nichts(): void
    {
        $gesperrt = $this->employee('RG42');
        $inaktiv = $this->employee('RG43');
        $ok = $this->employee('RG44');
        foreach ([$gesperrt, $inaktiv, $ok] as $id) {
            $this->abo($id, 'handy-' . $id);
        }
        Capsule::table('rec_employees')->where('id', $gesperrt)->update(['portal_locked_at' => '2026-12-01 10:00:00']);
        Capsule::table('rec_employees')->where('id', $inaktiv)->update(['is_active' => false]);
        $t = $this->transport('ok');

        $this->laufen(new SendPortalPush([$gesperrt, $inaktiv, $ok], 'dokument'), $t);

        $this->assertSame(['/recruiting/mitarbeiter/neu/tok-RG44?tab=docs'], array_map(fn ($s) => $s['payload']['url'], $t->sendungen));
    }

    public function test_unbekannte_art_sendet_nichts(): void
    {
        $anna = $this->employee('RG41');
        $this->abo($anna, 'handy');
        $t = $this->transport('ok');

        $this->laufen(new SendPortalPush([$anna], 'gibt-es-nicht'), $t);

        $this->assertSame([], $t->sendungen);
    }

    public function test_hinweis_reiht_nur_bekannte_arten_ein_und_nur_wenn_aktiv(): void
    {
        $aus = $this->portalPush(true);
        $aus->hinweis([5], 'dokument');
        $this->assertSame([], $aus->eingereiht, 'ohne Schlüssel: nichts');

        self::config(['public' => 'pub', 'private' => 'priv', 'subject' => 'mailto:hr@example.org']);
        $push = $this->portalPush(true);
        $push->hinweis([], 'dokument');
        $push->hinweis([0, -3], 'dokument');
        $push->hinweis([5], 'gibt-es-nicht');
        $push->hinweis([5], 'probe');
        $push->hinweis([5], 'angebote');
        $this->assertSame([], $push->eingereiht);

        $push->hinweis([5, 5, 6], 'dokument');
        $this->assertCount(1, $push->eingereiht);
        $this->assertSame([5, 6], $push->eingereiht[0]->employeeIds);
        $this->assertSame('dokument', $push->eingereiht[0]->art);
    }

    private function hinweisAttrappe(bool $wirft = false): PortalPush
    {
        return new class($wirft) implements PortalPush {
            /** @var list<array{0: list<int>, 1: string}> */
            public array $hinweise = [];

            public function __construct(private bool $wirft)
            {
            }

            public function aktiv(): bool
            {
                return true;
            }

            public function neueAngebote(array $employeeIds): void
            {
            }

            public function hinweis(array $employeeIds, string $art): void
            {
                $this->hinweise[] = [$employeeIds, $art];
                if ($this->wirft) {
                    throw new \RuntimeException('Push-Dienst weg');
                }
            }

            public function probe(int $employeeId): void
            {
            }
        };
    }

    public function test_helfer_ruft_den_gebundenen_dienst_und_wirft_nie(): void
    {
        $c = Container::getInstance();
        try {
            // Ohne Bindung (handgebauter Container): still nichts.
            unset($c[PortalPush::class]);
            PortalPushHinweis::fuer(7, 'dokument');

            $push = $this->hinweisAttrappe();
            $c->instance(PortalPush::class, $push);
            PortalPushHinweis::fuer(7, 'dokument');
            PortalPushHinweis::fuer(0, 'dokument');
            PortalPushHinweis::fuerViele([], 'dokument');
            PortalPushHinweis::fuerViele([3, 3, 0, 4], 'info');
            $this->assertSame([[[7], 'dokument'], [[3, 4], 'info']], $push->hinweise, 'viele Empfänger: EIN Auftrag');

            // Die WhatsApp ist an der Aufrufstelle schon raus — ein Fehler hier darf den Versand nicht kippen.
            $kaputt = $this->hinweisAttrappe(true);
            $c->instance(PortalPush::class, $kaputt);
            PortalPushHinweis::fuer(8, 'einsatz');
            $this->assertCount(1, $kaputt->hinweise);
        } finally {
            $c->forgetInstance(PortalPush::class);
            unset($c[PortalPush::class]);
        }
    }

    /**
     * Jeder Sender ruft die Benachrichtigung genau einmal, mit seiner Art, und erst NACH dem Blick auf den
     * Meta-Status (eine abgelehnte WhatsApp löst keine Benachrichtigung aus).
     */
    public function test_sender_rufen_die_benachrichtigung_nach_erfolgreichem_versand(): void
    {
        $root = dirname(__DIR__, 2) . '/src/Services/';
        $ruf = '\\Platform\\Recruiting\\Services\\Push\\PortalPushHinweis::fuer(';
        foreach ([
            'Zas/Dispo/DispoConfirmationSender.php' => ["(int) \$recipient['employee_id'], \\Platform\\Recruiting\\Jobs\\SendPortalPush::ART_EINSATZ)", "=== 'failed'"],
            'Zas/Dispo/DispoInfoSender.php' => ["(int) \$recipient['employee_id'], \\Platform\\Recruiting\\Jobs\\SendPortalPush::ART_EINSATZ_INFO)", "=== 'failed'"],
            'Comms/DokumentHinweisSender.php' => ['(int) $employee->id, $pushArt)', "=== 'failed'"],
            'ProofReminderSender.php' => ['(int) $ma->id, \\Platform\\Recruiting\\Jobs\\SendPortalPush::ART_NACHWEIS)', "=== 'failed'"],
            'Comms/AufgabenSender.php' => ['(int) $employee->id, \\Platform\\Recruiting\\Jobs\\SendPortalPush::ART_AUFGABEN)', "=== 'failed'"],
        ] as $datei => [$argumente, $statusBlick]) {
            $q = (string) file_get_contents($root . $datei);
            $this->assertSame(1, substr_count($q, $ruf), $datei);
            $pos = strpos($q, $ruf . $argumente);
            $this->assertNotFalse($pos, $datei . ': Art/Empfänger');
            $status = strrpos(substr($q, 0, $pos), $statusBlick);
            $this->assertNotFalse($status, $datei . ': der Status-Blick steht vor der Benachrichtigung');
        }
        $dok = new \ReflectionMethod(\Platform\Recruiting\Services\Comms\DokumentHinweisSender::class, 'pushArt');
        $this->assertSame('dokument', $dok->invoke(new \Platform\Recruiting\Services\Comms\DokumentHinweisSender()));
        // Der IBAN-Hinweis erbt den Versandweg, ist aber kein Dokument: keine Benachrichtigung.
        $iban = new \ReflectionMethod(\Platform\Recruiting\Services\Vorschuss\IbanHinweisSender::class, 'pushArt');
        $this->assertNull($iban->invoke(new \Platform\Recruiting\Services\Vorschuss\IbanHinweisSender()));
        // Jede Unterklasse des Dokument-Hinweises muss ihre Art selbst festlegen (sonst erbt sie still „Dokument“).
        foreach (glob(dirname(__DIR__, 2) . '/src/Services/{,*/,*/*/}*.php', GLOB_BRACE) as $datei) {
            $q = (string) file_get_contents($datei);
            if (str_contains($q, 'extends DokumentHinweisSender')) {
                $this->assertStringContainsString('function pushArt(): ?string', $q, basename($datei));
            }
        }
        // Eine Info meldet sich auch MIT WhatsApp als „Neue Info“ — der DokumentService setzt die Art vor dem Senden.
        $infoSender = new \Platform\Recruiting\Services\Comms\DokumentHinweisSender();
        $infoSender->pushArtDokument = \Platform\Recruiting\Services\DokumentService::pushArtFuer('info');
        $this->assertSame('info', $dok->invoke($infoSender));
        $this->assertSame('dokument', \Platform\Recruiting\Services\DokumentService::pushArtFuer('instruction'));
        // Vertrag und Bankverbindung lassen sich davon NICHT umbiegen.
        $ibanSender = new \Platform\Recruiting\Services\Vorschuss\IbanHinweisSender();
        $ibanSender->pushArtDokument = 'info';
        $this->assertNull($iban->invoke($ibanSender));

        // Weitere Anlässe (Sebastian 10.12.2026), an der Quelle festgehalten:
        $src = dirname(__DIR__, 2) . '/src/';
        // Erinnerungsstufen der Dispo-Bestätigung: nur wenn die WhatsApp NICHT fehlschlug.
        $esk = (string) file_get_contents($src . 'Console/Commands/DispoEscalateCommand.php');
        $this->assertSame(1, substr_count($esk, $ruf));
        $this->assertMatchesRegularExpression('/=== \'failed\'\) \{\s+\$emit\(\'warn\', "Reminder Stufe[^\n]+\n\s+\} else \{\s+\/\/[^\n]+\n\s+' . preg_quote($ruf . '(int) $a->rec_employee_id, \\Platform\\Recruiting\\Jobs\\SendPortalPush::ART_EINSATZ);', '/') . '/', $esk);
        // Vertrag neu ausstellen: nur wenn der neue Vertrag unterschrieben werden kann.
        $akte = (string) file_get_contents($src . 'Livewire/Employees/Show.php');
        $this->assertSame(1, substr_count($akte, $ruf));
        $this->assertMatchesRegularExpression('/if \(\(string\) \$new->status === \'sent\'\) \{\s+' . preg_quote($ruf . '(int) $emp->id, \\Platform\\Recruiting\\Jobs\\SendPortalPush::ART_VERTRAG);', '/') . '/', $akte);

        $vertrag = new \ReflectionMethod(\Platform\Recruiting\Services\Comms\VertragHinweisSender::class, 'pushArt');
        $this->assertSame('vertrag', $vertrag->invoke(new \Platform\Recruiting\Services\Comms\VertragHinweisSender()));
    }
}
