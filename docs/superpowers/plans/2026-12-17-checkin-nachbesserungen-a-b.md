# Check-in-Nachbesserungen, Teil 1 (Bausteine A + B) Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Mitarbeiter werden per Benachrichtigung ans Auschecken erinnert (A) und können nach Ablauf des 4-Stunden-Fensters ihr Ende nachmelden, das der Projektleiter im HCM freigibt; je Filiale geht einmal am Tag eine Sammel-E-Mail (B).

**Architecture:** Der Zeit-Kern (`src/Zeit/*`) bleibt unverändert bis auf zwei Merk-Spalten am Zeit-Eintrag. Alles Neue liegt als eigene Klassen in `src/Services/Zeit/` nach dem Vorbild `DispoUeberhang` (eigener Schalter, eigene Tabelle, eigene Verlaufszeile, „jeder Fehler heißt aus“). Eine nachgemeldete Zeit ist ein Vorschlag neben dem Zeit-Eintrag; `gehen_at` setzt erst die Übernahme über `Stempeluhr::korrigieren`.

**Tech Stack:** PHP 8, Laravel (Modul `platform-recruiting`), Livewire 3, Alpine, PHPUnit über `/Users/shaustein/Documents/dev/platforms/meingedeck/vendor/bin/phpunit -c phpunit.xml` (aus dem Worktree).

**Spec:** `docs/superpowers/specs/2026-12-16-checkin-nachbesserungen-design.md` (Abschnitte 1–6, 9–11). Bausteine C und D bekommen eigene Pläne.

## Global Constraints

- Nur Dateien im Recruiting-Modul. Kein Edit in Core/CRM/HCM/Integrations.
- Nichts in diesem Plan darf eine WhatsApp auslösen.
- Schalter in den Team-Einstellungen, Vorgabe AUS: `zeit_auscheck_erinnerung`, `zeit_nachmelden`. Beide wirken nur zusätzlich zum Schalter der Zeiterfassung (`ZeitSchalter::aktiv()`). Jede neue Einstellung in `ApplicantSettingsModal::save()` mit absichern (das Modal schreibt das ganze Settings-JSON zurück) — Muster: wie `zeit_ueberhang_aktiv` behandelt wird, per `git grep zeit_ueberhang_aktiv` finden und daneben eintragen.
- Migrationen mit `hasTable`/`hasColumn`-Schutz; Code, der neue Spalten/Tabellen liest, verhält sich ohne sie wie „aus“ (Vorbild `DispoUeberhang::tabelleDa()`).
- Die Zeiten-Datei an ZAS (`ZasZeitenExport`) und die Vorschuss-Rechnung werden nicht angefasst.
- Push-Texte duzen, ohne Uhrzeit, Veranstaltung oder Betrag.
- Vor Änderungen an `src/Zeit/*` `tests/Unit/ZeitKernArchitekturTest.php` und `tests/Unit/ZeitVerdrahtungTest.php` lesen; ihre Regeln gelten.
- Neue Migrationen in die Liste von `tests/Integration/ZeitTestCase::setUpBeforeClass` eintragen.
- Commit-Nachrichten deutsch im Stil des Repos (`feat(recruiting): …`), Trailer `Co-Authored-By: Claude Fable 5.2 <noreply@anthropic.com>`. Kein Push, kein Merge.
- Nie `git stash` ohne Tag. Mutationsprobe erst nach Commit, zurück mit `git checkout -- <datei>`.

## Review Focus

1. Schicht über Mitternacht (18:00–02:00): Erinnerung und Fenster rechnen mit dem Ende am Folgetag, Nachmeldung „01:30“ am Folgetag ist gültig. → Test in Task 2 und Task 4.
2. Schicht wurde nach dem Einchecken in ZAS verschoben: Erinnerung richtet sich nach der aktuellen Einbuchung, nicht nach `soll_bis_at`. → Test in Task 3.
3. Mitarbeiter meldet nach, der Projektleiter hat inzwischen selbst ein Gehen eingetragen: Nachmeldung wird abgewiesen bzw. ersetzt, keine zweite Zeit. → Tests in Task 5 und Task 7.
4. Zwei Anstellungen derselben Person (RG + MA) an einer Einbuchung („Schwester“-Stempel): Nachmelden trifft den vorhandenen Stempel. → Test in Task 5.
5. Filiale ohne E-Mail-Adresse oder Versandfehler: Nachmeldungen gelten nicht als gemeldet und kommen beim nächsten Lauf wieder. → Test in Task 8.

---

### Task 1: Push-Anlässe „noch eingecheckt“

**Files:**
- Modify: `src/Jobs/SendPortalPush.php` (Konstanten, `HINWEIS_ARTEN`, `TEXTE`, `REITER`)
- Test: `tests/Integration/PortalPushTest.php` (bestehende Datei, Stil übernehmen)

**Interfaces:**
- Produces: `SendPortalPush::ART_NOCH_EINGECHECKT = 'noch_eingecheckt'`, `SendPortalPush::ART_AUSCHECK_FRIST = 'auscheck_frist'`, beide in `HINWEIS_ARTEN`.

- [ ] **Step 1: Test schreiben** — `test_auscheck_erinnerungen_haben_text_ohne_einzelheiten`: für beide Arten Titel `'Du bist noch eingecheckt'`; Body `'Bitte check im Portal aus, wenn du fertig bist.'` bzw. `'Auschecken geht nur noch kurze Zeit.'`; Reiter = der Start-Reiter (derselbe Wert, den `ART_EINSATZ` nutzt); beide Arten in `HINWEIS_ARTEN`. Zugriff auf die Texte so, wie die bestehenden Tests der Datei es tun.
- [ ] **Step 2:** Test laufen lassen, FAIL (Konstante fehlt).
- [ ] **Step 3:** Konstanten und Einträge ergänzen.
- [ ] **Step 4:** `phpunit --filter PortalPush` PASS.
- [ ] **Step 5:** Commit.

### Task 2: Reine Entscheidung, welche Erinnerung fällig ist

**Files:**
- Create: `src/Services/Zeit/AuscheckErinnerungRegel.php`
- Test: `tests/Unit/AuscheckErinnerungRegelTest.php`

**Interfaces:**
- Produces: `AuscheckErinnerungRegel::faellig(?CarbonImmutable $sollBis, ?CarbonImmutable $spaetestes, bool $erinnert1, bool $erinnert2, CarbonImmutable $jetzt): ?int` — `1`, `2` oder `null`. Konstanten `NACH_ENDE_MINUTEN = 30`, `VOR_SCHLUSS_MINUTEN = 60`.

Regel: `null`, wenn `$sollBis` oder `$spaetestes` null oder `$jetzt > $spaetestes`. Stufe 2, wenn `!$erinnert2` und `$jetzt >= $spaetestes − 60 min`. Sonst Stufe 1, wenn `!$erinnert1 && !$erinnert2` und `$jetzt >= $sollBis + 30 min`. Sonst `null`. (Stufe 2 schließt Stufe 1 ein: wer erst spät erfasst wird, bekommt nur die zweite.)

- [ ] **Step 1: Tests** (Ende 22:00, Fensterschluss 02:00 Folgetag):
  - 22:29 → null; 22:30 → 1; 22:30 mit `erinnert1` → null
  - 00:59 mit `erinnert1` → null; 01:00 mit `erinnert1` → 2; 01:00 ohne beide → 2
  - 01:30 mit `erinnert2` → null; 02:01 → null
  - `sollBis` null → null
  - Schicht 18:00–02:00 (Ende am Folgetag 02:00, Schluss 06:00): 02:30 → 1, 05:00 → 2
- [ ] **Step 2:** FAIL. **Step 3:** implementieren. **Step 4:** PASS. **Step 5:** Commit.

### Task 3: Lauf, Kommando, Schalter, Scheduler

**Files:**
- Create: `database/migrations/2026_12_17_000001_add_erinnert_to_rec_zeit_eintraege.php` (`erinnert_1_at`, `erinnert_2_at`, nullable timestamps)
- Create: `src/Services/Zeit/AuscheckErinnerung.php`
- Create: `src/Console/Commands/AuscheckErinnerungSenden.php` (`recruiting:auscheck-erinnerung`)
- Modify: `src/RecruitingServiceProvider.php` (Kommando registrieren; `Schedule::command('recruiting:auscheck-erinnerung')->everyTenMinutes()->timezone('Europe/Berlin')->withoutOverlapping(10)->runInBackground()`)
- Modify: Einstellungs-UI und `ApplicantSettingsModal` für `zeit_auscheck_erinnerung` (neben `zeit_ueberhang_aktiv`, Beschriftung „Ans Auschecken erinnern (Benachrichtigung)“)
- Modify: `tests/Integration/ZeitTestCase.php` (Migration in die Liste)
- Test: `tests/Integration/AuscheckErinnerungTest.php`

**Interfaces:**
- Consumes: Task 1 Konstanten, Task 2 `faellig()`, `DispoZeitBezug::fuer()` / `::ausEintrag()`, `ZeitRegeln::spaetestesStempeln()`, `PortalPushHinweis::fuer(int $employeeId, string $art)`.
- Produces: `AuscheckErinnerung::SETTING_AKTIV = 'zeit_auscheck_erinnerung'`; `aktiv(): bool`; `lauf(\DateTimeInterface $jetzt): array{stufe1:int, stufe2:int}`.

`lauf()`: Zeit-Einträge mit `kommen_at`, ohne `gehen_at`, ohne `gesperrt_at`, `bezug_typ = DispoZeitBezug::BEZUG_TYP`, `tag` in den letzten 3 Tagen. Je Eintrag: Einbuchung laden; gehört sie noch derselben Person → `DispoZeitBezug::fuer()` (aktuelle Schicht), sonst `ausEintrag()`. Überspringen bei `event->zeit_nur_teamleiter` oder gesperrtem Portal der Person (`portal_locked_at`). Stufe über Task 2. Erst den Zeitstempel per bedingtem `UPDATE … WHERE erinnert_N_at IS NULL` setzen, nur bei 1 betroffener Zeile senden. `PortalPushHinweis::fuer` in try/catch; Fehler loggt, Stempel bleibt.

- [ ] **Step 1: Tests** (Push über die vorhandene Attrappe aus `PortalPushTest`/`KeinPush` zählen):
  - `test_erste_erinnerung_30_minuten_nach_ende_genau_einmal` (zwei Läufe → ein Push `noch_eingecheckt`, `erinnert_1_at` gesetzt)
  - `test_zweite_erinnerung_eine_stunde_vor_fensterschluss` (Art `auscheck_frist`)
  - `test_keine_erinnerung_wenn_ausgecheckt_oder_gesperrt`
  - `test_keine_erinnerung_bei_zeit_nur_teamleiter`
  - `test_keine_erinnerung_bei_schalter_aus` (eigener Schalter aus; Zeit-Schalter aus)
  - `test_verschobene_schicht_zaehlt_nach_aktueller_einbuchung` (Eintrag mit `soll_bis_at` 22:00, Einbuchung jetzt bis 23:00, Lauf um 22:45 → nichts; 23:30 → Stufe 1)
  - `test_ohne_spalten_laeuft_der_lauf_leer` (Spalten droppen bzw. `aktiv()` false, kein Fehler)
- [ ] **Step 2:** FAIL. **Step 3:** Migration, Dienst, Kommando (Ausgabe „Stufe 1: n, Stufe 2: m“), Scheduler, Schalter. **Step 4:** Datei PASS, dazu `--filter 'Zeit|Settings'` PASS. **Step 5:** Commit.

### Task 4: Nachmeldung — Tabelle, Modell, reine Prüfung

**Files:**
- Create: `database/migrations/2026_12_17_000002_create_rec_zeit_nachmeldungen_table.php`
- Create: `src/Models/RecZeitNachmeldung.php`
- Create: `src/Services/Zeit/NachmeldungRegel.php`
- Modify: `tests/Integration/ZeitTestCase.php`
- Test: `tests/Unit/NachmeldungRegelTest.php`

**Interfaces:**
- Tabelle: `id`, `team_id`, `zeit_eintrag_id` (unique), `rec_dispo_assignment_id`, `rec_dispo_event_id` (nullable), `rec_employee_id`, `gemeldet_gehen_at` (datetime), `gemeldet_at`, `entscheidung` (nullable string), `entschieden_at` (nullable), `entschieden_von` (nullable string 255), `gemeldet_tagesmeldung_at` (nullable), `erneut_gemeldet_at` (nullable), timestamps. Index `team_id, entscheidung`.
- `RecZeitNachmeldung::UEBERNOMMEN = 'uebernommen'`, `::ERSETZT = 'ersetzt'`, `offen(): bool`.
- `NachmeldungRegel::MAX_STUNDEN = 16`; `NachmeldungRegel::fehler(CarbonImmutable $kommen, CarbonImmutable $gemeldet, CarbonImmutable $jetzt): ?string` → `null` | `'vor_kommen'` | `'zukunft'` | `'zu_lang'`.
- `NachmeldungRegel::ausEingabe(string $tag, string $uhrzeit): ?CarbonImmutable` — `Y-m-d` + `H:i` in Europe/Berlin, in die PHP-Standardzone umgerechnet; alles andere `null`.

- [ ] **Step 1: Tests:** gleich dem Kommen → `vor_kommen`; eine Minute danach → null; `jetzt + 1 min` → `zukunft`; Kommen + 16 h → null; + 16 h 1 min → `zu_lang`; Kommen 18:00, gemeldet 01:30 Folgetag → null. `ausEingabe('2026-12-15','23:15')` ergibt 23:15 Berliner Zeit; `('15.12.2026','23:15')`, `('2026-12-15','25:00')`, `('','')` → null.
- [ ] **Step 2:** FAIL. **Step 3:** implementieren. **Step 4:** PASS. **Step 5:** Commit.

### Task 5: Nachmelden aus dem Portal (Dienst)

**Files:**
- Create: `src/Services/Zeit/ZeitNachmelden.php`
- Modify: `src/Services/Zeit/PortalStempeln.php` (`zeile()` und `kandidaten()`: zwei neue Schlüssel; neue Methode `nachmelden`)
- Test: `tests/Integration/ZeitNachmeldenTest.php`

**Interfaces:**
- Consumes: Task 4.
- Produces:
  - `ZeitNachmelden::SETTING_AKTIV = 'zeit_nachmelden'`, `FELD = 'nachmeldung'`, `ART = 'nachmeldung'`, `GRUND_UEBERNOMMEN = 'vom Mitarbeiter nachgemeldet'`.
  - `aktiv(): bool` (Zeit-Schalter, eigener Schalter, Tabelle da; jeder Fehler = false).
  - `melden(ZeitEintrag $e, RecDispoAssignment $a, ZeitAkteur $akteur, CarbonImmutable $gemeldet, CarbonImmutable $jetzt): string` → `ok | aus | schon_ausgecheckt | gesperrt | vor_kommen | zukunft | zu_lang`. Legt an oder ersetzt die offene Nachmeldung (`updateOrCreate` auf `zeit_eintrag_id`, setzt `entscheidung`/`gemeldet_tagesmeldung_at`/`erneut_gemeldet_at` zurück) und schreibt eine `ZeitVerlauf`-Zeile (Feld/Art oben, `neu` = Zeit als `d.m.Y H:i`, Akteur = Mitarbeiter).
  - `offeneFuer(int $zeitEintragId): ?RecZeitNachmeldung`.
  - `PortalStempeln::nachmelden(RecEmployee $angemeldet, int $assignmentId, string $tag, string $uhrzeit, \DateTimeInterface $jetzt): string` → zusätzlich `nicht_erlaubt | ungueltig`.
  - Zeilen-Schlüssel: `'kann_nachmelden' => bool`, `'nachgemeldet' => ?string` (Uhrzeit `H:i` der offenen Nachmeldung, Ortszeit).

`kann_nachmelden` = `aktiv()` && `fenster_vorbei` && nicht `nur_teamleiter` && die Einbuchung existiert und gehört der Person des Eintrags (Weg 1, oder Weg 2 mit `$a !== null && rec_employee_id === person_id`; der Schwester-Fall aus Weg 1 zählt als zugehörig). `PortalStempeln::nachmelden` prüft das serverseitig neu über `kandidaten()` und ruft dann `melden()`.

- [ ] **Step 1: Tests:**
  - `test_vor_fensterschluss_kein_nachmelden` (`kann_nachmelden` false, `nachmelden()` → `nicht_erlaubt`)
  - `test_nach_fensterschluss_meldet_und_zeit_bleibt_offen` (`ok`; `gehen_at` null; Zeile `nachgemeldet` = '23:15'; Verlaufszeile mit Art `nachmeldung`)
  - `test_zweite_meldung_ersetzt_die_erste` (eine Zeile in der Tabelle, neue Zeit)
  - `test_grenzen_werden_abgewiesen` (`vor_kommen`, `zukunft`, `zu_lang`, `ungueltig` bei kaputter Eingabe)
  - `test_erledigt_bleibt_verweigert` (`DispoZeiten::erledigt` → `nicht_ausgecheckt`)
  - `test_schon_ausgecheckt_wird_abgewiesen` (Projektleiter hat Gehen gesetzt → `nicht_erlaubt`/`schon_ausgecheckt`, keine Zeile)
  - `test_schwester_anstellung_trifft_vorhandenen_stempel`
  - `test_verwaiste_einbuchung_kein_nachmelden` (Einbuchung gelöscht bzw. andere Person → `kann_nachmelden` false)
  - `test_schalter_aus_alles_wie_bisher` (Zeile identisch zu heute bis auf die zwei neuen Schlüssel mit false/null)
  - `test_zeit_nur_teamleiter_kein_nachmelden`
- [ ] **Step 2:** FAIL. **Step 3:** implementieren. **Step 4:** Datei PASS; `--filter 'PortalStempeln|PortalShellStempeln|EinsatzKarteStempel'` PASS (Bestand unverändert). **Step 5:** Commit.

### Task 6: Portal-Oberfläche

**Files:**
- Modify: `src/Livewire/Public/PortalShell.php` (neue Aktion neben `stempelGehen`)
- Modify: `resources/views/livewire/public/_einsatz-stempel.blade.php`
- Modify: `resources/views/livewire/public/_stempel-kachel.blade.php`
- Test: `tests/Integration/PortalShellStempelnTest.php`, `tests/Integration/EinsatzKarteStempelRenderTest.php` (bestehende Dateien erweitern)

**Interfaces:**
- Consumes: Task 5 `PortalStempeln::nachmelden`, Zeilen-Schlüssel.
- Produces: `PortalShell::stempelNachmelden(int $assignmentId, string $tag, string $uhrzeit): void` — gleiche Sitzungs-/Sperr-Prüfungen wie `stempelGehen` (über denselben Weg `stempelAusfuehren` bzw. dessen Prüfteil), Meldung über denselben Meldungs-Mechanismus.

Anzeige bei `kann_nachmelden`, statt des Satzes „Zeitfenster vorbei …“ (der bleibt, wenn `kann_nachmelden` false):
- ohne Nachmeldung: „Auschecken geht hier nicht mehr.“ / „Wann hast du aufgehört?“ (Sie: „Wann haben Sie aufgehört?“), Felder `type="date"` (Vorgabe: Tag des Schichtendes) und `type="time"`, Knopf „Ende melden“, darunter „Deine Angabe prüft die Projektleitung, bevor die Zeit zählt.“ Knopf mit derselben 4-Sekunden-Selbstsperre wie die anderen Stempel-Knöpfe; Aufruf `$parent.stempelNachmelden(id, tag, zeit)` bzw. in der Kachel direkt.
- mit Nachmeldung: „Ende gemeldet: 23:15 – wird geprüft.“ und ein Textlink „Ändern“, der die Felder wieder zeigt.
- Meldungstexte: `ok` → „Danke, dein Ende ist gemeldet.“; `vor_kommen` → „Das Ende muss nach dem Einchecken liegen.“; `zukunft` → „Das Ende darf nicht in der Zukunft liegen.“; `zu_lang` → „Das ist zu lange nach dem Einchecken – bitte melde dich bei der Disposition.“; sonst → „Das hat nicht geklappt – bitte melde dich bei der Disposition.“

- [ ] **Step 1: Tests:** Render-Test: Zeile mit `kann_nachmelden` zeigt „Wann hast du aufgehört?“ und nicht „Zeitfenster vorbei“; mit `nachgemeldet` zeigt „Ende gemeldet: 23:15“; Zeile ohne `kann_nachmelden` aber `fenster_vorbei` zeigt weiter „Zeitfenster vorbei“. Shell-Test: `stempelNachmelden` ohne gültige Sitzung ändert nichts; mit Sitzung legt die Nachmeldung an.
- [ ] **Step 2:** FAIL. **Step 3:** implementieren; Blade mit dem Werkzeug aus Memory `reference_blade_check_tool` prüfen (nicht `php -l`). **Step 4:** PASS. **Step 5:** Commit.

### Task 7: Freigabe durch den Projektleiter

**Files:**
- Modify: `src/Services/Zeit/ZeitNachmelden.php`
- Modify: `src/Services/Zeit/DispoZeiten.php` (`fenster()`: Schlüssel `'nachmeldung'`; `korrigieren()` und `jetztGehen()`: nach `ok` offene Nachmeldung ersetzen)
- Modify: `src/Livewire/Dispo/Events/Show.php` (Aktion, Daten für Spalte und Kopfzeile)
- Modify: Veranstaltungs-View(s) der Stempel-Spalte und des Zeit-Fensters (dieselben Dateien, die „über Bedarf“ und den Überhang-Kasten enthalten — per `git grep -l "über Bedarf" resources/views` finden)
- Test: `tests/Integration/ZeitNachmeldenFreigabeTest.php`, bestehende `DispoZeitFensterTest`

**Interfaces:**
- Consumes: Task 5.
- Produces:
  - `ZeitNachmelden::fenster(RecDispoAssignment $a): ?array{gemeldet:string, gehen:string}` (`gemeldet` = „16.12. 09:40“, `gehen` = „15.12.2026 23:15“; null ohne offene Nachmeldung oder bei aus).
  - `ZeitNachmelden::uebernehmen(RecDispoAssignment $a, ZeitAkteur $akteur): string` → Ergebnis von `DispoZeiten::korrigieren($a, $akteur, ['gehen_at' => $gemeldet], GRUND_UEBERNOMMEN)` bzw. `keine | aus`; bei `ok` Nachmeldung `uebernommen` mit `entschieden_at`/`entschieden_von`.
  - `ZeitNachmelden::ersetzen(RecDispoAssignment $a, ZeitAkteur $akteur): void` — offene Nachmeldung → `ersetzt`; wirft nie.
  - `ZeitNachmelden::fuerEvent(int $eventId): array<int,string>` (Einbuchungs-ID → Uhrzeit `H:i` der offenen Nachmeldung).
  - `Show::nachmeldungUebernehmen(): void` für das offene Zeit-Fenster (gleiche Rechte-/Eventzugang-Prüfung wie die Überhang-Entscheidung in derselben Klasse).

Anzeige: Spalte „Stempel“ Hinweis „Ende gemeldet 23:15“ in der Machart des „über Bedarf“-Hinweises, Klick öffnet das Zeit-Fenster. Über der Tabelle, solange `fuerEvent` nicht leer: „N nachgemeldete Zeiten warten auf Freigabe – die Veranstaltung ist noch nicht abgeschlossen.“ (Einzahl: „1 nachgemeldete Zeit wartet …“). Im Zeit-Fenster Kasten: Titel „Ende vom Mitarbeiter nachgemeldet“, Zeile „Gemeldet am {gemeldet}: aufgehört um {Uhrzeit} Uhr.“, Knopf „So übernehmen“, Zeile „Oder oben selbst „Gehen“ eintragen und speichern.“

- [ ] **Step 1: Tests:**
  - `test_uebernehmen_setzt_gehen_gerundet_mit_grund_und_verlauf` (`gehen_at` = gerundete gemeldete Zeit; Verlauf Art Korrektur, Grund `vom Mitarbeiter nachgemeldet`; Nachmeldung `uebernommen`, `entschieden_von` = Akteurname)
  - `test_handeingabe_ersetzt_offene_nachmeldung` (`DispoZeiten::korrigieren` mit anderem Gehen → Nachmeldung `ersetzt`, `fenster()['nachmeldung']` null)
  - `test_jetzt_gehen_ersetzt_offene_nachmeldung`
  - `test_uebernehmen_bei_gesperrter_zeit_aendert_nichts` (`gesperrt`, Nachmeldung bleibt offen)
  - `test_nach_uebernahme_laesst_sich_erledigen` (`erledigt` → `ok`, sofern kein Überhang offen)
  - `test_vor_freigabe_keine_zas_zeile_und_kein_vorschuss_anteil` (Export-/Vorschuss-Abfrage wie in den bestehenden Tests dieser Bereiche aufrufen: Eintrag fehlt)
  - `test_fuer_event_liefert_nur_offene`
  - `test_schalter_aus_fenster_ohne_nachmeldung`
- [ ] **Step 2:** FAIL. **Step 3:** implementieren. **Step 4:** Datei PASS; `--filter 'DispoZeit|DispoUeberhang'` PASS. **Step 5:** Commit.

### Task 8: Sammelmeldung je Filiale

**Files:**
- Create: `database/migrations/2026_12_17_000003_add_zeit_meldung_email_to_rec_dispo_filiale_settings.php`
- Modify: `src/Models/RecDispoFilialeSettings.php` (fillable)
- Modify: `src/Livewire/Dispo/Settings.php` + zugehörige View (Feld „E-Mail für Zeit-Meldungen“ je Filiale, neben dem Diensthandy; Validierung `nullable|email|max:190`; Laden/Speichern wie `duty_phone`)
- Create: `src/Services/Zeit/NachmeldungSammelmeldung.php`
- Create: `src/Console/Commands/ZeitNachmeldungenMelden.php` (`recruiting:zeit-nachmeldungen-melden`)
- Modify: `src/RecruitingServiceProvider.php` (`->dailyAt('08:00')->timezone('Europe/Berlin')->withoutOverlapping(30)->runInBackground()`)
- Test: `tests/Integration/NachmeldungSammelmeldungTest.php`, `tests/Unit/NachmeldungSammelmeldungTextTest.php`

**Interfaces:**
- Consumes: Task 4 Modell, `SicherheitsMail::senden(int $teamId, array $an, string $betreff, string $text, string $tag): int`.
- Produces:
  - `NachmeldungSammelmeldung::ERNEUT_NACH_TAGEN = 3`.
  - `NachmeldungSammelmeldung::text(array $neu, array $nochOffen): array{betreff:string, text:string}` — Einträge `list<array{projekt:string, name:string, datum:string, anzahl:int, url:string}>`. Betreff „{n} nachgemeldete Zeiten warten auf Freigabe“ (n = Summe beider Listen; Einzahl „1 nachgemeldete Zeit wartet auf Freigabe“). Text: Anrede „Hallo,“, je Veranstaltung eine Zeile „{projekt} {name}, {datum}: {anzahl} – {url}“, Abschnitt „Noch offen:“ nur wenn nicht leer, Schluss „Die Veranstaltung lässt sich erst abschließen, wenn diese Zeiten freigegeben sind.“ Keine Mitarbeiternamen.
  - `NachmeldungSammelmeldung::lauf(int $teamId, \DateTimeInterface $jetzt): array<int,int>` (Filial-Nr → gemeldete Anzahl).

`lauf()`: offene Nachmeldungen des Teams mit Veranstaltung; nach `event->filial_nr` gruppieren. „Neu“ = `gemeldet_tagesmeldung_at` null. „Noch offen“ = `gemeldet_tagesmeldung_at` älter als 3 Tage und `erneut_gemeldet_at` null. Filiale ohne Adresse oder ohne beides: überspringen. Stempel (`gemeldet_tagesmeldung_at` bzw. `erneut_gemeldet_at`) erst setzen, wenn `senden()` > 0 zurückgibt. URL = Route der Veranstaltungsseite (dieselbe, die die Anleitung `seiten: [recruiting.dispo.events.show]` nennt). Team aus `ZeitSchalter::teamId()`; `ZeitNachmelden::aktiv()` false → nichts tun.

- [ ] **Step 1: Tests:**
  - Unit: Betreff Einzahl/Mehrzahl; Text enthält Projektnummer und URL, keinen Mitarbeiternamen; „Noch offen:“ fehlt bei leerer Liste.
  - `test_buendelt_je_filiale_und_meldet_jede_nachmeldung_einmal` (zwei Filialen, zweiter Lauf am selben Tag sendet nichts)
  - `test_filiale_ohne_adresse_bleibt_ungemeldet` (Stempel null)
  - `test_versandfehler_laesst_stempel_leer` (Mail-Attrappe gibt 0 zurück)
  - `test_nach_drei_tagen_einmal_erneut` (Tag 4: unter „Noch offen“, `erneut_gemeldet_at` gesetzt; Tag 8: nichts)
  - `test_entschiedene_werden_nicht_gemeldet`
  - Settings: Adresse speichern/leer speichern/ungültig abgewiesen (im Stil der bestehenden Settings-Tests; gibt es keinen passenden, als Integrationstest gegen `RecDispoFilialeSettings`).
- [ ] **Step 2:** FAIL. **Step 3:** implementieren. **Step 4:** PASS. **Step 5:** Commit.

### Task 9: Anleitung, Schalter-Beschriftung, Gesamtprüfung

**Files:**
- Modify: `docs/anleitungen/dispo-zeiten-pruefen.md` (neue Folie nach „Eine Zeit nachtragen oder ändern“)
- Modify: Einstellungs-UI für `zeit_nachmelden` (Beschriftung „Ende nachmelden nach dem Zeitfenster“, Hilfetext „Der Mitarbeiter meldet sein Ende, die Projektleitung gibt es frei.“) samt `ApplicantSettingsModal`-Absicherung, falls nicht schon in Task 5 geschehen

- [ ] **Step 1:** Folie `## Nachgemeldet | Wenn ein Mitarbeiter sein Ende nachmeldet` mit Schritten: woran man es erkennt (Hinweis „Ende gemeldet“ in der Spalte Stempel, Zeile über der Tabelle), Zeit-Fenster öffnen, „So übernehmen“ oder selbst eintragen, danach „Erledigt“; Merksatz „Eine nachgemeldete Zeit zählt erst nach der Freigabe.“; Bild als `<!-- shot: manuell -->`-Platzhalter. Kopf-Feld `stand` auf 17.12.2026.
- [ ] **Step 2:** `phpunit --filter Anleitung` PASS.
- [ ] **Step 3:** Ganze Suite: `phpunit -c phpunit.xml > <scratch>/suite.txt 2>&1; echo "exit $?"; tail -3 <scratch>/suite.txt` — Exit 0, keine Failures/Errors.
- [ ] **Step 4:** Commit.

---

## Nach dem Plan (nicht Teil der Tasks)

- Mutationsproben nach dem letzten Commit: (a) `kann_nachmelden` ohne Fenster-Prüfung, (b) `uebernehmen` ohne `korrigieren`, (c) Erinnerungs-Stempel nicht setzen, (d) Sammelmeldung stempelt trotz Versandfehler, (e) `ersetzen` entfernt. Jede muss mindestens einen Test rot machen.
- Prüf-Agent ohne MCP-Zugriff über den ganzen Branch, Funde selbst nachprüfen.
- Merge, Push, Bump nur nach ausdrücklicher Freigabe von Sebastian. Deploy: migrate, `queue:restart`, `view:clear`; Schalter bleiben aus, bis Sebastian sie einschaltet.
