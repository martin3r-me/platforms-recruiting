# Check-in-Nachbesserungen nach dem ersten Pilot-Test

Stand: 16.12.2026. Auftraggeber: Markus Ammerer (Rheingedeck), abgestimmt mit Sebastian.
Quelle: Mailwechsel „Check-in-Test gestern (RG20660): Verbesserungsvorschläge“ vom 16.12.2026
(vier Runden) und das WhatsApp-Feedback der zwei Testerinnen.

## 1. Anlass und Absicht

Am 15.12.2026 lief der erste echte Check-in im neuen Portal (RG20660). Ergebnis:

- Eine Mitarbeiterin hat eingecheckt, das Auschecken abends vergessen und konnte es am nächsten
  Morgen nicht mehr nachholen: selbst auschecken geht nur bis 4 Stunden nach dem geplanten
  Schichtende (`RheingedeckZeitRegeln::spaetestesStempeln`). Das Portal zeigt dann nur
  „Zeitfenster vorbei – bitte melde dich bei der Disposition.“ Sie ist ins alte Portal ausgewichen.
- Eine Mitarbeiterin hat das neue Portal gar nicht benutzt: seit sieben Wochen registriert,
  nie angemeldet, „Ich hatte keinen Link dafür“.

Markus' Leitlinien aus den Mails, wörtlich:

- „Keine WhatsApp kostet unser Geld“ — nichts in diesem Paket darf eine kostenpflichtige
  WhatsApp auslösen.
- „ich will nur nicht Babysitter spielen für die Mitarbeiter“ — nichts in diesem Paket darf
  verlangen, dass ein Projektleiter oder HR einzelne Mitarbeiter von Hand bearbeitet, außer der
  Freigabe einer nachgemeldeten Zeit.
- Meldungen an den Projektleiter: „müssen wir irgendwie bündeln“.

Ziel: Vergessenes Auschecken passiert seltener, und wenn es passiert, endet es nicht in einer
Sackgasse. Mitarbeiter finden den Weg ins neue Portal, ohne dass jemand ihnen hinterherläuft.

## 2. Umfang

Vier Bausteine, in dieser Reihenfolge zu bauen. Jeder ist für sich auslieferbar.

| # | Baustein | Freigabe Markus |
|---|----------|-----------------|
| A | Erinnerung ans Auschecken (Benachrichtigung) | „Passt, danke.“ |
| B | Ende nachmelden nach dem Zeitfenster, Freigabe durch den Projektleiter, Sammelmeldung | „Das ist gut“, Freigabe „durch den Projektleiter … im HCM“, „Meldung an den PL“, „bündeln“ |
| C | Punkt „Link zum Portal“ in der WhatsApp-Auswahl „Worum geht's?“ | „gute Ansatz, probieren wir aus“ |
| D | Portal als App: Pflicht am Handy mit Ausweg „Geht bei mir nicht“ | „OK, werden wir merken ob sie genervt sind“ |

### Nicht im Umfang

- Jobangebote zum Selbst-Eintragen im neuen Portal (Sebastian: im neuen Jahr).
- Altes Portal einschränken oder dort einen Link setzen (hängt an Olaf/ZAS, eigenes Thema).
- Wegbeschreibungen/Infos/Schulungen als Menü („Das ist unser to do“ — Rheingedeck).
- Verlängern des 4-Stunden-Fensters. Ein Tipp auf „Auschecken“ am nächsten Morgen trüge
  sonst die Uhrzeit von dann ein.
- WhatsApp-Erinnerungen jeder Art.

### Was auf keinen Fall passieren darf

- Eine nachgemeldete Zeit zählt für Lohn, Vorschuss oder ZAS, bevor ein Projektleiter sie
  freigegeben hat.
- Ein Mitarbeiter steht vor einem Einsatz vor verschlossenem Portal.
- Der Projektleiter bekommt je Vorfall eine einzelne Nachricht.
- Benachrichtigungstexte nennen Einzelheiten (Uhrzeit, Veranstaltung, Beträge) — sie stehen
  auf dem Sperrbildschirm.

## 3. Rahmenbedingungen

- Nur das Recruiting-Modul. Die Zeiterfassung liegt vollständig dort
  (`src/Zeit/*`, `src/Services/Zeit/*`).
- Alles Verhaltensändernde hinter Schaltern in den Einstellungen, Vorgabe AUS.
  Neue geschützte Einstellungen müssen in `ApplicantSettingsModal::save()` mit abgesichert
  werden (das Modal schreibt das ganze Settings-JSON zurück).
- Jede Änderung an einer Zeit steht im Verlauf (`ZeitVerlauf`) mit Akteur und Grund.
- Die Zeiten-Datei an ZAS ändert ihr Format nicht.
- Texte im Portal in du/Sie wie die jeweilige Seite; Push-Texte duzen immer.
- Tests nach Modul-Konvention: reine Logik als Unit-Test, Datenbank-Verhalten als
  Integrationstest (`tests/Integration/ZeitTestCase`).

## 4. Erwogene Wege

### WhatsApp-Auswahl (Baustein C)

1. Portal-Link direkt in den Fragetext, drei Knöpfe bleiben. Verworfen (Sebastian 16.12.):
   der Link steht ungefragt da, „nicht so klar für den Mitarbeiter“.
2. **Gewählt:** vierter Punkt „Link zum Portal“. WhatsApp erlaubt höchstens drei
   Antwort-Knöpfe, ab vier Punkten wird die Auswahl eine Liste (so macht es der Code bei den
   Filialen schon).
3. Den Link unter „HR allgemein“ hängen. Verworfen: versteckt, HR-Chat würde geöffnet.

### Ausweg „Geht bei mir nicht“ (Baustein D)

1. Knopf lässt einfach durch. Verworfen: die Pflicht wäre keine.
2. Aussperren, bis HR freischaltet. Verworfen: Mitarbeiter stünde vor dem Einsatz vor
   verschlossener Tür, jeder Fall wäre Handarbeit.
3. **Gewählt:** Grund wählen, passende Hilfe sehen, dann Zugang für diesen einen Besuch;
   nach dem dritten Mal lässt das Portal die Person von selbst in Ruhe. Keine Handarbeit.

### Nachgemeldete Zeit (Baustein B)

1. Fenster verlängern. Verworfen (siehe „Nicht im Umfang“).
2. Nachmeldung trägt die Zeit sofort ein, Projektleiter kann korrigieren. Verworfen: zählte
   ungeprüft.
3. **Gewählt:** Nachmeldung ist ein eigener Vorschlag neben der Zeit. Die Zeit bleibt ohne
   „Gehen“, bis der Projektleiter übernimmt oder selbst einträgt.

## 5. Baustein A — Erinnerung ans Auschecken

**Was der Mitarbeiter erlebt:** Ist er nach Schichtende noch eingecheckt, bekommt er eine
Benachrichtigung. Titel „Du bist noch eingecheckt“, Text „Bitte check im Portal aus, wenn du
fertig bist.“ Ein Tipp öffnet das Portal auf der Startseite (Stempel-Kachel).

**Wann:** zweimal je offener Zeit.
- Erste: ab 30 Minuten nach dem geplanten Schichtende.
- Zweite: ab 60 Minuten vor Ablauf des Auscheck-Fensters (also 3 Stunden nach Schichtende),
  Titel „Du bist noch eingecheckt“, Text „Auschecken geht nur noch kurze Zeit.“

**Wie:**
- Neue Push-Art in `SendPortalPush` (Text, Reiter), Versand über `PortalPushHinweis::fuer`.
- Neues Kommando `recruiting:auscheck-erinnerung`, alle 10 Minuten im Scheduler
  (`withoutOverlapping`). Es sucht Zeit-Einträge mit Kommen, ohne Gehen, nicht gesperrt,
  Bezug Dispo-Einbuchung. Das Schichtende kommt aus der aktuellen Einbuchung
  (`DispoZeitBezug::fuer`), nicht aus dem gespeicherten `soll_bis_at` — das wird nur beim
  Schreiben aufgefrischt (`Stempeluhr`), eine verschobene Schicht stünde sonst falsch.
  Gibt es die Einbuchung nicht mehr, gilt der gespeicherte Wert.
- Damit keine Erinnerung doppelt geht: zwei Zeitstempel am Zeit-Eintrag
  (`erinnert_1_at`, `erinnert_2_at`, neue nullable Spalten, Migration mit
  `hasColumn`-Schutz). Gesetzt wird vor dem Versand; ein gescheiterter Versand wird nicht
  wiederholt.
- Keine Erinnerung, wenn: Zeit-Schalter aus, Veranstaltung mit „Zeiten erfasst nur der
  Teamleiter“ (`zeit_nur_teamleiter`), Portal der Person gesperrt, kein `soll_bis_at`.
- Schalter `zeit_auscheck_erinnerung` (Vorgabe AUS).
- Wer keine Benachrichtigungen erlaubt hat, bekommt nichts. Das ist gewollt (keine WhatsApp).

## 6. Baustein B — Ende nachmelden

### 6.1 Im Portal

Heute zeigt `_einsatz-stempel` und die Stempel-Kachel bei `fenster_vorbei` nur den Satz
„Zeitfenster vorbei – bitte melde dich bei der Disposition.“ Neu steht dort:

```
Eingecheckt um 16:00
Auschecken geht hier nicht mehr.
Wann hast du aufgehört?

  [ 15.12.2026 ]  [ 23:15 ]      [ Ende melden ]

Deine Angabe prüft die Projektleitung, bevor die Zeit zählt.
```

Nach dem Melden:

```
Eingecheckt um 16:00
Ende gemeldet: 23:15 – wird geprüft.
```

Regeln für die Angabe (serverseitig, nie aus dem Browser übernommen):
- nach dem Kommen und nicht in der Zukunft,
- höchstens 16 Stunden nach dem Kommen,
- gespeichert wird die Angabe wie eingegeben (Minute genau); gerundet wird erst beim
  Übernehmen durch die normale Zeit-Logik.
- Je Zeit-Eintrag eine offene Nachmeldung; eine zweite Angabe ersetzt die erste, solange
  nicht entschieden ist.
- Nachmelden geht, solange der offene Stempel im Portal sichtbar ist (heute 7 Tage,
  `PortalStempeln::OFFEN_SICHTBAR_TAGE`) und nicht bei `zeit_nur_teamleiter`.
- Nachmelden geht nur, wenn die Einbuchung noch besteht und noch derselben Person gehört
  (im Code: Weg 1, oder Weg 2 mit passender Einbuchung). Das Portal zeigt offene Stempel auch
  dann, wenn die Einbuchung gelöscht oder umgehängt ist (`PortalStempeln` Weg 2); der
  Projektleiter sieht solche Stempel auf der Veranstaltungsseite nicht und könnte nichts
  freigeben. Dort bleibt der bisherige Satz „bitte melde dich bei der Disposition“.

### 6.2 Datenhaltung

Neue Tabelle `rec_zeit_nachmeldungen` nach dem Vorbild `rec_zeit_ueberhaenge`:
`team_id`, `zeit_eintrag_id` (eindeutig), `rec_dispo_assignment_id`, `rec_dispo_event_id`,
`rec_employee_id`, `gemeldet_gehen_at`, `gemeldet_at`, `entscheidung`
(null = offen, `uebernommen`, `ersetzt`), `entschieden_at`, `entschieden_von` (Name),
`gemeldet_tagesmeldung_at` und `erneut_gemeldet_at` (für die Sammelmeldung und ihre eine
Wiederholung). Modell `RecZeitNachmeldung`.

Der Zeit-Eintrag selbst bleibt unverändert ohne `gehen_at`. Damit gilt ohne weiteren Code:
- „Erledigt“ verweigert (`nicht_ausgecheckt`), Sammel-Erledigt überspringt die Zeile,
- keine Stunden für den Vorschuss, keine Zeile in der Zeiten-Datei an ZAS.

Im Verlauf des Zeit-Eintrags steht die Nachmeldung als eigene Zeile
(Akteur = Mitarbeiter, „Ende nachgemeldet: 23:15“).

### 6.3 Beim Projektleiter (Veranstaltungsseite)

- Spalte „Stempel“: zusätzlicher Hinweis „Ende gemeldet 23:15“ (gleiche Machart wie
  „über Bedarf“), anklickbar wie der Überhang-Hinweis.
- Kopf der Zeiten-Tabelle: Hinweiszeile, solange offene Nachmeldungen da sind:
  „2 nachgemeldete Zeiten warten auf Freigabe – die Veranstaltung ist noch nicht abgeschlossen.“
- Fenster „Zeit“: Kasten in der Machart des Überhang-Kastens:

```
Ende vom Mitarbeiter nachgemeldet
Gemeldet am 16.12. um 09:40: aufgehört um 23:15 Uhr.

[ So übernehmen ]
Oder oben selbst „Gehen“ eintragen und speichern.
```

- „So übernehmen“ ruft `Stempeluhr::korrigieren` mit dem gemeldeten Gehen und dem festen
  Grund „vom Mitarbeiter nachgemeldet“; Nachmeldung wird `uebernommen`.
- Trägt der Projektleiter selbst ein Gehen ein (Handeingabe oder „Jetzt gehen“), wird eine
  offene Nachmeldung `ersetzt`.
- Rechte wie die übrige Zeit-Bearbeitung auf der Seite; kein neues Recht.
- Danach läuft alles wie bisher (Überhang-Prüfung, „Erledigt“).

### 6.4 Sammelmeldung

- Neues Feld je Filiale in den Dispo-Einstellungen: „E-Mail für Zeit-Meldungen“
  (`rec_dispo_filiale_settings.zeit_meldung_email`, nullable, validiert als E-Mail).
  Bisher gibt es je Filiale nur das Diensthandy.
- Neues Kommando `recruiting:zeit-nachmeldungen-melden`, werktags und am Wochenende täglich
  08:00 (Europe/Berlin). Je Filiale mit Adresse eine E-Mail, wenn offene Nachmeldungen da
  sind, die noch nicht gemeldet wurden:
  Betreff „3 nachgemeldete Zeiten warten auf Freigabe“, im Text je Veranstaltung eine Zeile
  mit Projektnummer, Name, Datum, Anzahl und Link zur Veranstaltungsseite. Keine Namen von
  Mitarbeitern in der Mail.
- Jede Nachmeldung wird einmal gemeldet (`gemeldet_tagesmeldung_at`). Bleibt sie länger als
  3 Tage offen, taucht sie in der nächsten Sammelmeldung noch einmal unter „Noch offen“ auf,
  danach nicht mehr.
- Filiale ohne Adresse: keine Mail, der Hinweis an der Veranstaltung bleibt der einzige Weg.
- Schalter `zeit_nachmelden` (Vorgabe AUS) schaltet 6.1 bis 6.4 zusammen.

## 7. Baustein C — „Link zum Portal“ in der WhatsApp-Auswahl

- Die Auswahl bekommt einen vierten Eintrag `topic_portal`, Titel „Link zum Portal“
  (Grenze `MAX_LIST` = 24 Zeichen). Mit vier Einträgen sendet die Auswahl als Liste; der
  Sender kann Listen bereits (Filial-Auswahl ab vier).
- Der vierte Punkt erscheint nur, wenn der Schalter `comms_topic_portal_link` an ist
  (Vorgabe AUS) UND der Empfänger im neuen Portal ist (`LohnLuecken::portalUrl()` liefert
  einen Link, also `portal_v2_since` gesetzt und Token vorhanden). Für alle anderen — und bei
  Schalter AUS — bleibt die Auswahl exakt wie heute mit drei Knöpfen. Grund: für nicht
  umgestellte Mitarbeiter antwortet das neue Portal mit 404 (`PortalShell`), es gibt keinen
  Link, den man ihnen geben könnte. Die Einträge sind damit je Empfänger verschieden;
  `ThemenTexte::knoepfe()` bleibt für die drei, der vierte kommt beim Bauen der Auswahl dazu.
- `ThemenKlickHandler`: `topic_portal` sendet eine Nachricht mit Link-Knopf „Zum Portal“
  (wie `sendeHinweis` mit URL — kein reiner Text, der zählte als menschliche HR-Antwort),
  Text: „Hier ist dein Zugang zum Mitarbeiter-Portal. Tipp: Leg es dir auf den
  Startbildschirm, dann hast du es immer zur Hand.“ Der Link ist der Token-Link; er führt
  zur Anmeldung bzw. Token-Prüfung des neuen Portals.
- Was mit dem Chat passiert: siehe 7.1.
- `topic_portal` wird wie die anderen `topic_*`-Klicks vom QuickReplyStamper ausgenommen.
- „andere Themen“ (zweite Nachricht im Lohn-Zweig) bleibt bei zwei Knöpfen ohne Portal-Punkt.

### 7.1 Der Chat nach „Link zum Portal“

Die Auswahl wird immer von einer getippten Nachricht ausgelöst. Tippt jemand „Link zum
Portal“, obwohl er vorher etwas anderes geschrieben hat, darf das nicht still verloren gehen.

Entschieden (Sebastian 17.12.2026): **eine** Nachricht, keine Rückfrage. Der Text mit dem
Link-Knopf endet mit „Brauchst du noch etwas anderes? Dann schreib uns einfach.“ Der Chat
bleibt für HR geschlossen (Stempel `portal_link`, Thema `portal`, kein Chip). Verworfen:
die zweite Nachricht „Geht es um etwas anderes?“ mit Knöpfen und eine Frage „Wurde dein
Anliegen geklärt?“ — fast immer überflüssig, eine Antwort darauf wäre wieder ein Eingang.

Entscheidungen des Bauers dazu:
- Wer nach dem Link schreibt, bekommt die Auswahl sofort wieder, auch innerhalb der
  Ruhezeit — außer HR hat seit der Frage selbst geantwortet, und nur bei eingeschaltetem
  Schalter. Grund: wer doch ein Anliegen hat, wird so zu Dispo oder HR geleitet. (Die neue
  Nachricht selbst steht dabei wie jede andere ungelesen bei HR, bis er gewählt hat.)
- Erledigt wird der Chat nur, wenn außer der auslösenden Nachricht nichts Getipptes offen
  ist (Prüf-Lauf 17.12.): keine ältere unbeantwortete Frage, nichts zwischen Frage und Klick.
  Sonst kommt nur der Link.
- Nur eine frische Frage (noch kein Thema gewählt) gilt durch den Link als erledigt. Hat der
  Mitarbeiter schon Disposition, Lohn oder HR gewählt, kommt nur der Link; Chat, Parken und
  Thema bleiben unverändert.
- Bei RG + MA zählt der Zugang der umgestellten aktiven Schwester (`PortalZugang`, Schnitt
  wie `PilotKreis`).
- Kosten: keine, die Antwort geht innerhalb des Gesprächs, das der Mitarbeiter begonnen hat.

## 8. Baustein D — Portal als App am Handy

### 8.1 Ablauf

Nach der Anmeldung, nur auf Handy und Tablet (Berührungsgerät), nur wenn das Portal nicht
schon als App läuft und die Person nicht befreit ist, liegt über dem Portal eine Seite:

```
Leg dir das Portal als App aufs Handy

So geht es auf deinem iPhone:
 1. Tippe unten auf das Teilen-Symbol
 2. Wähle „Zum Home-Bildschirm“
 3. Öffne das Portal ab jetzt über das neue Symbol

[ Geht bei mir nicht ]
```

Auf Android mit Chrome steht statt der Schritte der Knopf „Jetzt als App ablegen“
(vorhandene Nachfrage `rgInstallNachfrage`). Die Geräte-Erkennung ist die der App-Karte.

Läuft das Portal als App und sind Benachrichtigungen möglich, aber weder erlaubt noch
abgelehnt, liegt stattdessen die zweite Seite darüber:

```
Benachrichtigungen einschalten
Wir sagen dir Bescheid, wenn es neue Einsätze gibt oder du noch eingecheckt bist.

[ Einschalten ]        Später
```

„Später“ lässt für diesen Besuch durch. Hat die Person abgelehnt, kommt die Seite nicht mehr
(das Handy fragt kein zweites Mal); in der Übersicht zählt sie als „abgelehnt“.

### 8.2 „Geht bei mir nicht“

Tipp öffnet die Auswahl des Grundes:
- „Ich finde das Symbol oder den Menüpunkt nicht“
- „Bei mir gibt es den Menüpunkt nicht“
- „Ich habe kein eigenes Handy dafür“
- „Etwas anderes“

Zum gewählten Grund erscheint die passende Hilfe (für die ersten beiden: die Schritte mit
Bild für das erkannte Gerät, Hinweis „im Browser Safari bzw. Chrome öffnen“). Darunter:
„Trotzdem weiter im Browser“. Das lässt für diesen einen Besuch durch (bis die Seite neu
geladen oder neu angemeldet wird) und wird gespeichert.

Selbst-Befreiung, ohne dass jemand eingreift:
- Nach dem dritten „Trotzdem weiter“ einer Person kommt die Pflicht-Seite bei ihr nicht mehr.
- Grund „Ich habe kein eigenes Handy dafür“ befreit sofort.
- Kein Berührungsgerät (Rechner): die Seite kommt gar nicht.
- Eine sichere Erkennung „dieses Handy kann es nicht“ gibt es nicht: die vorhandene
  Erkennung behandelt jedes Berührungsgerät als möglichen Weg (Firefox, Samsung-Browser,
  Chrome auf dem iPhone bekommen den Menü-Tipp). Diese Fälle laufen deshalb über den Knopf
  und sind nach dem dritten Mal befreit. In einem In-App-Browser (Instagram, Facebook u. ä.)
  steht zusätzlich: „Öffne das Portal in Safari bzw. Chrome.“

### 8.2a Wer die App schon hat und einen Link im Browser öffnet

Jeder WhatsApp-Link (auch der aus Baustein C) öffnet das Portal im Browser, nicht in der
abgelegten App; der Browser kann dann nicht erkennen, dass es die App gibt. Ohne Vorkehrung
bekäme jeder mit App die Pflicht-Seite bei jedem Link.

Deshalb merkt sich der Server je Person, dass das Portal JEMALS als App gemeldet wurde
(`portal_app_seit`, einmal gesetzt, nie zurückgenommen). Ist das gesetzt, kommt die
Installations-Seite im Browser nicht mehr; stattdessen steht oben ein schmaler Hinweis
„Du hast das Portal als App – öffne es am besten dort.“ Die Benachrichtigungs-Seite (8.1)
kommt nur, wenn das Portal gerade als App läuft.

### 8.3 Datenhaltung und Übersicht

- Tabelle `rec_portal_app_meldungen`: `team_id`, `rec_person_id`, `rec_employee_id`
  (die angemeldete Anstellung, nur zur Anzeige), `grund`, `geraet`
  (iphone/android/sonstiges), `created_at`. Befreit = drei Zeilen der Person oder eine mit
  Grund „kein Handy“; berechnet aus den Meldungen, keine eigene Befreiungs-Tabelle
  (eine reine Klasse entscheidet, getestet).
- Der Server weiß nicht, ob das Portal als App läuft. Der Browser meldet es beim Laden über
  eine Livewire-Aktion (`appStand(alsApp, push)`). Der Server merkt sich je Person
  (`rec_person_id`, nicht je Anstellung): `portal_app_seit` (erstes Mal als App, bleibt),
  `portal_app_zuletzt_at` (letztes Mal als App) und `portal_push_stand`
  (an/abgelehnt/offen, zuletzt aus der App gemeldet). Besuche im Browser ändern diese Werte
  nicht. Die Seite bekommt `portal_app_seit` und „befreit“ vom Server und entscheidet damit
  im Browser, ob sie die Pflicht zeigt (reine Klasse/Funktion mit den Eingängen:
  Berührungsgerät, läuft als App, je als App gemeldet, befreit, Schalter). Sie ist damit
  umgehbar, das ist bekannt und für den Zweck in Ordnung.
- Übersicht im HCM: eigene Seite unter Hilfe/Einstellungen (nicht im HR-Schreibtisch,
  Sebastian: darf Clara nicht stören), nur lesend: je Grund die Anzahl, darunter die Liste
  mit Name, Grund, Gerät, Datum, Stand „befreit“ ja/nein, und die Zahlen „als App“,
  „Benachrichtigungen an“, „abgelehnt“. Keine Aktionen, nichts abzuarbeiten.
- Schalter `portal_app_pflicht` (Vorgabe AUS). Er geht erst an, wenn Ablage und
  Benachrichtigung auf einem echten iPhone und einem echten Android-Handy durchgespielt sind.
- Die freiwillige App-Karte auf der Startseite bleibt bei Schalter AUS unverändert; bei
  Schalter AN zeigt sie nur noch den Benachrichtigungs-Teil für alle, die „Später“ gewählt
  haben.

### 8.4 So gebaut (17.12.2026) — Abweichungen und Entscheidungen des Bauers

- Datenhaltung je ANSTELLUNG statt Spalten an der Person: `rec_portal_app_stand`
  (`rec_employee_id` eindeutig, `app_seit`, `app_zuletzt_at`, `push_stand`) und
  `rec_portal_app_meldungen` (`rec_employee_id`, `grund`, `geraet`). Gelesen wird über alle
  Anstellungen der Person (`PersonScopeResolver`, wie bei der Tour) — so geht es auch für
  Anstellungen ohne `rec_person_id`.
- Server-Stand `aus | pflicht | hinweis | frei` (`PortalAppRegel::stand`), gesperrte
  Eigenschaft `PortalShell::$appPflicht`. Der Browser ergänzt „Berührungsgerät“ und „läuft
  als App“.
- Der Melder („läuft als App“) steht am Ende der App-Karte und ist damit immer im angemeldeten Portal, auch bei Schalter aus:
  eine kleine Anfrage je App-Start, dafür kennt die Übersicht die Zahlen vor dem Einschalten.
- Doppel-Tipp: zwei Meldungen einer Person innerhalb von 60 Sekunden zählen einmal.
- Übersicht und Schalter stehen in den Einstellungen im Reiter „Mitarbeiter“ unter der
  Zeiterfassung (kein eigener Menüpunkt); schalten darf nur der Freigeber.
- Hilfe ohne Bilder, nur Schritte in Worten (Bildschirmfotos brauchen echte Geräte).
- „Einschalten“ auf der Benachrichtigungs-Seite löst den vorhandenen Weg der App-Karte aus
  (Ereignis `rg-push-einschalten`); „Später“ gilt bis zum nächsten Laden.

- Prüf-Lauf 17.12.2026 (kein kritischer Fund), danach geändert:
  - Am Einsatztag (es gibt eine Stempel-Zeile) kommt die Pflicht-Seite nicht — einchecken geht vor.
  - Wer die App-Karte früher weggeklickt hat, bekommt bei Pflicht trotzdem den Ablage-Knopf.
  - „Benachrichtigungen an“ wird nur mit gespeichertem Abo gemeldet; Ausschalten meldet;
    scheitert das Einschalten, bleibt die Seite stehen und sagt es.
  - Flex nur über Klassen (x-show nimmt das eigene `display` weg).
  - Doppel-Tipp gilt nur für denselben Grund.
- Liegen gelassen (klein): Tour kann unter der Pflicht-Seite starten; Hinweis-Streifen lässt
  sich während der Tour nicht wegklicken; Übersicht zählt über `person_key` gepaarte
  Anstellungen ohne `rec_person_id` doppelt; iPad liest „iPhone“/„Handy“.

## 9. Protokoll

- Zeit: Nachmeldung, Übernahme und Ersetzen stehen im Zeit-Verlauf.
- Erinnerungen: Zeitstempel am Zeit-Eintrag, Versand im Log wie die übrigen Push-Anlässe.
- Sammelmeldung: Log-Zeile je Filiale mit Anzahl, ohne Namen.
- WhatsApp-Punkt: Klick und Versand im Log wie die anderen Themen-Klicks.
- App-Pflicht: jede Meldung ist eine Zeile in `rec_portal_app_meldungen`.

## 10. Tests (was mindestens belegt sein muss)

- A: Erinnerung genau einmal je Stufe; nicht vor 30 Minuten; nicht bei gesperrter Zeit,
  ausgecheckter Zeit, `zeit_nur_teamleiter`, Schalter aus; zweite Stufe erst 60 Minuten vor
  Fensterschluss.
- B: Nachmelden nur nach Fensterschluss; Grenzen der Angabe; Zeit-Eintrag bleibt ohne Gehen;
  „Erledigt“ bleibt verweigert; Übernehmen setzt Gehen über die Stempeluhr mit Grund und
  Verlauf; Handeingabe ersetzt; kein Vorschuss-Anteil und keine ZAS-Zeile vor der Freigabe;
  Sammelmeldung bündelt je Filiale, meldet jede Nachmeldung einmal, ohne Adresse keine Mail.
- C: Schalter aus = drei Knöpfe wie heute (Bestandstests bleiben grün); an = Liste mit vier
  Punkten; Klick sendet den Zugang und lässt den Chat geschlossen.
- D: reine Klasse für „Pflicht ja/nein“ und „befreit ja/nein“ mit allen Fällen;
  Speicherung der Meldung; Übersicht zeigt Zahlen.
- Sichttest der Portal-Seiten über das vorhandene Vorschau-Werkzeug, soweit möglich.

## 11. Entscheidungen des Bauers (von Markus/Sebastian nicht ausdrücklich bestätigt)

- Erinnerung zweimal (30 Minuten nach Ende, 60 Minuten vor Fensterschluss).
- Höchstgrenze der Nachmeldung 16 Stunden nach dem Kommen.
- Sammelmeldung per E-Mail um 08:00, auch am Wochenende, Wiederholung einmal nach 3 Tagen.
- Selbst-Befreiung nach dem dritten Mal, sofort bei „kein eigenes Handy“.
- Benachrichtigungs-Seite mit „Später“ statt harter Pflicht.
- Übersicht nur lesend.
- Nach dem Gegenlesen (16.12.): wer das Portal je als App gemeldet hat, bekommt die
  Pflicht-Seite im Browser nicht mehr; keine automatische Erkennung „Handy kann es nicht“;
  „Link zum Portal“ nur für Mitarbeiter im neuen Portal und als Link-Knopf; Nachmelden nur
  bei bestehender Einbuchung derselben Person; Erinnerung rechnet mit der aktuellen Schicht.

## 12. Offene Punkte außerhalb dieses Pakets

- Die Zeit der Mitarbeiterin vom 15.12. steht bei uns offen, sie hat im alten Portal
  ausgecheckt. Ob ZAS eine zweite Meldung derselben Schicht verträgt, ist ungeklärt.
- Test auf echten Handys (Ablage, Benachrichtigung) steht aus.
