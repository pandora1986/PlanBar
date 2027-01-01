# PlanBar – Aufbau und Entwicklung

Diese Seite beschreibt, wie PlanBar intern funktioniert und warum einzelne Stellen so gebaut sind. Einrichtung, Betrieb und Konfiguration stehen in der [README](../README.md), das Konzept der Online-Zahlung in [konzept-eventbuchung-stripe-sevdesk.md](konzept-eventbuchung-stripe-sevdesk.md).

Im Code stehen keine erklärenden Kommentare. Was dort nicht aus Namen und Aufbau hervorgeht, steht hier. Bezeichner im Code sind englisch, Oberfläche, Mails und Doku deutsch.

## Verzeichnisse und Einstiegspunkte

```
config.php            Zugangsdaten und Einstellungen der Installation (nicht im Repo)
src/                  Code, wird von allen Einstiegspunkten über src/bootstrap.php geladen
var/                  Laufzeitdaten: planbar.sqlite, error.log, images/, mails/ (Testmodus), worker.lock
public/ bzw. html/    Webroot
```

Der Aufbau ist lokal, auf Webhosting, im Docker-Image und auf Staging gleich. `src/`, `var/` und `config.php` liegen außerhalb des Webroots. Landet `var/` doch einmal im Webroot, legt `Db` dort eine `.htaccess` mit `Require all denied` an.

| Einstieg | Aufgabe |
|---|---|
| `public/index.php` | Öffentliche Buchungsseite `/<slug>` (Terminaktionen), bindet für Veranstaltungen `src/event_page.php` ein; Übersicht aller Aktionen, `.ics`-Download |
| `public/storno.php` | Absage über den Link aus der Bestätigungsmail (`?t=<token>`) |
| `public/image.php` | Bilder der Veranstaltungen aus `var/images/` (`?n=<name>`) |
| `public/api/events.php` | Öffentliche JSON-Liste der Veranstaltungen |
| `public/api/stripe-webhook.php` | Webhook von Stripe |
| `public/planer/` | Terminplaner der Mitarbeiter (Aktionen, Veranstaltungen über `src/planner_event.php`, Buchungen, Gästeliste, CSV, Profil) |
| `public/admin/` | Nutzerverwaltung (Mitarbeiter, Vorlagen, Einstellungen, Mail-Protokoll, Zahlung über `src/admin_payments.php`) |
| `bin/worker.php` | Hintergrundlauf der Online-Zahlung (jede Minute) |
| `bin/backup.php` | Konsistente Kopie der SQLite-Datenbank im laufenden Betrieb (`php bin/backup.php <ziel>`, Exit 2 = noch keine Datenbank) |
| `bin/admin-hash.php` | Passwort-Hash für den Admin-Zugang (fragt das Passwort ab) |
| `bin/demo.php`, `bin/demo-event.php` | Beispiel-Aktion `demo` und Beispiel-Veranstaltungen `demo-veranstaltung` (kostenfrei) und `demo-seminar` (25 €) für Staging und Tests |

### Öffentliche Adressen bleiben deutsch

Einige Teile der Adressen sind deutsch und bleiben es, obwohl der Code sonst englisch ist. Sie stehen in Lesezeichen, in verschickten Mails, in Nextcloud „Externe Seiten“ und auf fremden Webseiten:

- Pfade `/planer/` und `/storno.php`
- Parameter `?a=<slug>` (Buchungsseite, Ziel der Rewrite-Regel `/<slug>`) und `?t=<token>` (Absage)
- Sprungmarke `#anmeldung` auf Veranstaltungsseiten

## Datenmodell

SQLite-Datei `var/planbar.sqlite` (bis PlanBar 1: `termine.sqlite`, wird beim ersten Start umbenannt). Wichtige Tabellen:

| Tabelle | Inhalt |
|---|---|
| `users` | Mitarbeiter: Anmeldename = E-Mail-Adresse (klein geschrieben), Passwort-Hash, CalDAV-Zugang (Passwort verschlüsselt), Kalender-Adressen |
| `event_types` | Aktionen. `kind = 'appointment'` (Terminaktion mit Zeitfenstern) oder `'event'` (Veranstaltung) |
| `time_windows` | Zeitfenster einer Terminaktion: Datum von/bis, Uhrzeit von/bis, Wochentage als Ziffern `1`–`7` |
| `fields` | Frei definierbare Felder einer Aktion, sortiert über `sort_order` |
| `events` | Zusatzdaten einer Veranstaltung (Termin, Ort, Kontingent, Preis, Texte, Bild) |
| `bookings` | Buchungen bzw. Anmeldungen. `persons` ≥ 1 bei Veranstaltungen |
| `payments` | Zahlung einer Anmeldung (1:1 zur Buchung) mit Rechnungs- und Gutschriftsstand |
| `templates` | Design-Vorlagen, Werte als JSON in `data` |
| `settings` | Einstellungen der Nutzerverwaltung |
| `throttle` | Drosselung von Anmeldeversuchen und Buchungen |
| `stripe_events`, `sevdesk_contacts` | Verarbeitete Webhook-Ereignisse, angelegte sevDesk-Kontakte |

Status einer Buchung: `confirmed`, `cancelled`, mit Online-Zahlung zusätzlich `pending_payment` (Plätze reserviert) und `expired` (nicht bezahlt). Kalenderstatus: `ok`, `off`, `removed`, `error: …`, `remove_error: …`.

### Migrationen

`Db::pdo()` hebt die Datenbank beim ersten Zugriff auf die aktuelle Version (`PRAGMA user_version`). Eine neue Datenbank entsteht in der Fassung von Version 5 und durchläuft dann die späteren Schritte.

| Version | Inhalt |
|---|---|
| 1–4 | Altes deutsches Schema aus PlanBar 1. Version 4: Anmeldename = E-Mail-Adresse; Konten ohne E-Mail oder mit bereits vergebener Adresse behalten ihren Benutzernamen, bis die Verwaltung eine Adresse einträgt |
| 5 | Deutsches Schema → englisches Schema: Tabellen, Spalten und Indizes umbenannt, gespeicherte Werte übersetzt (Status, Feldtypen, Einstellungen, Vorlagen-JSON) |
| 6 | Veranstaltungen (`event_types.kind`, Tabelle `events`, `bookings.persons`) |
| 7 | Online-Zahlung (`payments`, `stripe_events`, `sevdesk_contacts`) |
| 8 | Kalender im Profil (siehe *Kalender*) |
| 9 | Eigenes CSS gespeicherter Vorlagen auf die englischen Klassen und Variablen übersetzt (`Db::renameLegacyCss`) |

Nach einem Deploy starten Web-Container und Worker gleichzeitig und greifen beide sofort auf die Datenbank zu. Migrationen, die nicht von selbst wiederholbar sind (`ALTER TABLE … ADD COLUMN`), laufen deshalb in `BEGIN IMMEDIATE` und prüfen die Version darin noch einmal. So stellt nur einer um.

`PDO::inTransaction()` erkennt in PHP 8.3 eine mit `exec('BEGIN IMMEDIATE')` gestartete Transaktion nicht. `Booking::book` und `Event::register` merken sich deshalb selbst, ob sie die Transaktion begonnen haben.

## Buchung einer Terminaktion

Ablauf: [Fragen] → Termin → Ihre Daten → Prüfen → Bestätigung. Der Schritt „Fragen“ erscheint nur, wenn es Felder „Vor der Terminauswahl“ gibt.

- **Zustand in versteckten Feldern.** Jeder Schritt gibt die Eingaben der anderen Schritte als versteckte Felder weiter (`Fields::hidden`). Es braucht keine Cookies, deshalb funktioniert die Buchung auch eingebettet in fremde Seiten.
- **Prüfung beim Weitergehen.** Alle Schritte vor dem Ziel müssen gültig sein, sonst landet man im ersten ungültigen.
- **Enter-Taste.** Der erste Absendeknopf im Formular ist ein unsichtbarer „Weiter“-Knopf (`.default-btn`). Sonst löste Enter den ersten sichtbaren Knopf aus, etwa „Zurück“ oder einen Kalendertag.
- **Spam-Falle.** Ein für Menschen unsichtbares Feld (`.hp`) muss leer bleiben.
- **Terminauswahl.** `slot_picker_html` zeigt einen Monatskalender mit den freien Tagen und daneben die Uhrzeiten des gewählten Tags. Ohne JavaScript schicken Tag- und Monatsknöpfe das Formular ab (Felder `day` und `month`), mit `assets/booking.js` wird ohne Neuladen umgeschaltet. Beim Monatswechsel bleibt der Fokus auf dem gleichen Pfeil, auf schmalen Bildschirmen rollt die Seite zu den Uhrzeiten unter dem Kalender. Ein Klick auf eine Uhrzeit sendet `slot`.
- **Buchen.** `Booking::book` prüft die Verfügbarkeit unter Datenbanksperre erneut, damit zwei gleichzeitige Buchungen nicht denselben Termin bekommen.

### Freie Termine

`Slots::calculate` erzeugt aus den Zeitfenstern die möglichen Startzeiten und streicht einige davon. Termindauer, Taktung und Puffer sind in Minuten angegeben, der Mindestvorlauf in Stunden. Gestrichen werden:

- Zeiten vor dem Mindestvorlauf,
- Zeiten, die mit Puffer einen belegten Zeitraum berühren (ein Termin, der direkt an einen belegten grenzt, bleibt frei),
- Termine, deren Plätze durch Buchungen ausgeschöpft sind.

Belegte Zeiträume kommen aus:

1. den Kalendern der Aktion (siehe *Kalender*). Bei mehreren Plätzen je Termin zählen nur die eigenen Buchungen in der Datenbank, die eigenen Kalendereinträge der Aktion blockieren dann nicht,
2. Buchungen in anderen Aktionen derselben Person (abschaltbar mit `block_other_event_types`),
3. veröffentlichten Veranstaltungen derselben Person, auch ohne Anmeldungen.

Ist ein Kalender nicht erreichbar, bietet die Seite keine Termine an (lieber keine als doppelt vergebene).

### Absagefrist

`cancel_hours` gibt die Stunden vor Beginn an, `-1` = keine Online-Absage. `Booking::CANCEL_DAY_BEFORE` (`-2`) erlaubt die Absage bis zum Ende des Vortags, also bis 23:59 Uhr Ortszeit, auch am Tag einer Zeitumstellung.

## Kalender (CalDAV)

Jeder Mitarbeiter trägt im Profil seinen Zielkalender und weitere Kalender ein, die nur belegte Zeiten liefern. Eine Terminaktion wählt über `event_types.calendar_mode`:

- `profile`: Kalender aus dem Profil des Mitarbeiters, dem die Aktion gehört (Standard),
- `none`: kein Kalender,
- `own`: eigener Kalender nur für diese Aktion (`event_types.calendar_url`, `conflict_urls`).

Verbunden wird immer mit dem CalDAV-Zugang des Mitarbeiters, dem die Aktion gehört, ersatzweise mit dem zentralen Zugang aus der Konfiguration. Das Passwort (bei Nextcloud ein App-Passwort) liegt mit AES-256-GCM verschlüsselt in `users.caldav_password`. Der Schlüssel ist `secret_key`; ändert er sich, sind alle gespeicherten Passwörter unbrauchbar.

- **Abfrage.** `REPORT` mit `expand`: Serientermine löst der Server auf. Transparente und abgesagte Einträge blockieren nicht.
- **Eintrag.** Ein gebuchter Termin wird mit `PUT` und `If-None-Match: *` in den Zielkalender geschrieben. Die UID beginnt mit `pb-<Aktions-ID>-`, Einträge aus PlanBar 1 mit `tb-`. So erkennt PlanBar eigene Einträge.
- **Absage.** `bookings.calendar_url` merkt sich, in welchen Kalender ein Termin eingetragen wurde. Die Absage entfernt ihn dort, auch wenn im Profil inzwischen ein anderer Kalender steht oder die Aktion den Besitzer gewechselt hat. Buchungen von vor Version 8 haben keinen gemerkten Kalender, dort gilt der aktuelle.
- **Umstellung auf Version 8.** Je Mitarbeiter wird der Kalender seiner zuletzt angelegten aktiven Aktion das Profil. Aktionen mit genau diesem Kalender nutzen danach das Profil, abweichende behalten ihn als eigenen, Aktionen ohne Kalender bleiben ohne. Sonst kämen Termine plötzlich in einen Kalender.

Veranstaltungen fragen keine Kalender ab und schreiben keine.

## Veranstaltungen

Eine Veranstaltung ist eine Aktion mit `kind = 'event'`: fester Termin, Platzkontingent, Inhalte (Bild, Ablauf, Referenten, Ort, Preis). Ablauf der öffentlichen Seite: Infos und Anmeldeformular → Prüfen → Bestätigung, Zustand ebenfalls in versteckten Feldern.

- **Belegte Plätze** = Personen aller Anmeldungen mit Status `confirmed` oder `pending_payment` (`Event::SEAT_STATUSES`). `Event::register` prüft Frist und freie Plätze unter Datenbanksperre.
- **Absage der Veranstaltung** storniert alle Anmeldungen mit Mail, beendet laufende Zahlungen und erstattet bezahlte.
- **Ablauf und Referenten** werden zeilenweise eingegeben: `19:00 Begrüßung` bzw. `Name | Rolle`. Zeilen ohne Uhrzeit sind erlaubt.
- **Preise** werden als Cent gespeichert. Eingaben wie `25`, `24,50` oder `1.234,50 €` werden gelesen, `1.234` gilt als Tausenderpunkt.
- **Bilder** liegen in `var/images/` und werden über `image.php` ausgeliefert. Gültig sind nur Namen, die `Event::saveImage` vergeben hat. Beim Duplizieren wird das Bild kopiert, damit das Löschen der einen Veranstaltung das Bild der anderen nicht entfernt. Die Höchstgröße entspricht `upload_max_filesize` in `deploy/php.ini`.
- **Öffentliche Liste** `api/events.php`: veröffentlichte und abgesagte Veranstaltungen, die noch nicht vorbei sind, ohne personenbezogene Daten. Bei inkompatiblen Änderungen `Event::API_VERSION` erhöhen.
- **Gästeliste**: eigene, druckfertige Seite (A4 hoch) mit bestätigten Anmeldungen nach Name und einer Spalte zum Abhaken. „Drucken / als PDF speichern“ nutzt den Druckdialog des Browsers, eine PDF-Bibliothek braucht es nicht.

## Online-Zahlung und Rechnung

Zusatzmodul für Veranstaltungen mit Preis. Es ist aktiv, sobald ein Stripe-Schlüssel hinterlegt ist. Dann geht die Anmeldung zu jeder Veranstaltung mit Preis nur noch mit Zahlung.

### Ablauf

1. Anmeldung → Buchung `pending_payment` (Plätze reserviert) und Zahlung `open` → Weiterleitung zur Checkout-Seite von Stripe.
2. Bestätigt wird über drei Wege, die sich gegenseitig absichern: Webhook, Rückkehrseite (fragt die Sitzung selbst bei Stripe nach) und Abgleich im Worker. Danach: Buchung `confirmed`, Zahlung `paid`, Bestätigungsmails.
3. Auftrag Rechnung in sevDesk: Kontakt anlegen, Entwurf, per Mail versenden, als bezahlt buchen.
4. Absage mit Erstattung → Zahlung `refunded` → Auftrag Gutschrift: Rechnung stornieren (sevDesk legt die Gutschrift an), versenden, Rückzahlung buchen.

Einzelheiten:

- **Zahlseite im ganzen Fenster.** Mit Zahlung wird das Anmeldeformular mit `target="_top"` abgeschickt. Die Zahlseite von Stripe lässt sich nicht in einem eingebetteten Rahmen öffnen.
- **CSP.** `form-action` gilt auch für die Weiterleitung nach dem Absenden. Öffentliche Seiten erlauben deshalb `https://checkout.stripe.com`.
- **Gültigkeit einer Sitzung** 30 Minuten (Minimum bei Stripe). Danach wird die Reservierung freigegeben.
- **Abbruch auf der Zahlseite** beendet die Sitzung bei Stripe und gibt den Platz frei, außer Stripe meldet sie schon als bezahlt.
- **Zahlarten mit späterer Bestätigung** (z. B. Lastschrift): Der Platz bleibt reserviert, bis Stripe Erfolg oder Fehlschlag meldet.
- **Bezahlt nach Freigabe** (z. B. in einem zweiten Tab): Ist noch Platz, wird bestätigt. Sonst wird automatisch erstattet.
- **Reservierung ohne Stripe-Sitzung** (Fehler beim Anlegen): Der Worker gibt sie nach Ablauf frei.
- **Erstattung im Stripe-Dashboard** (`charge.refunded`) wird übernommen wie eine Erstattung aus PlanBar.
- **Nach der Antwort arbeiten.** `after_response()` schickt die Antwort an Browser bzw. Stripe zuerst und legt danach Rechnung oder Gutschrift an, damit niemand wartet. In der Kommandozeile (Tests, Worker) läuft der Auftrag sofort.

### Webhook

`POST /api/stripe-webhook.php`, Ereignisse: `checkout.session.completed`, `checkout.session.expired`, `checkout.session.async_payment_succeeded`, `checkout.session.async_payment_failed`, `charge.refunded`.

- Signatur: HMAC-SHA256 über `<t>.<Body>` mit dem `whsec_`-Geheimnis, höchstens 300 Sekunden alt.
- Jedes Ereignis wird einmal verarbeitet (`stripe_events`). Schlägt die Verarbeitung fehl, wird der Eintrag gelöscht und mit HTTP 500 geantwortet. Stripe wiederholt dann das Ereignis.
- Antworten: 405 ohne POST, 503 ohne hinterlegtes Geheimnis, 400 bei ungültiger Signatur.

### Aufträge und Worker

Die Schritte einer Zahlung (`invoice_step`, `credit_step`) arbeitet `Payments::runJob` ab. Mehrfache Aufrufe sind unschädlich: Ein Aufruf beansprucht die Zahlung über `job_next` für 5 Minuten, parallele Aufrufe (Webhook, Rückkehrseite, Worker) überspringen sie. Nach einem Fehler wird mit wachsendem Abstand wiederholt, höchstens 8-mal. Nach dem 3. und 8. Fehlschlag bekommt der Mitarbeiter eine Mail. Im Terminplaner stößt „Rechnung erneut versuchen“ den Auftrag sofort an. Wurde ein Kontakt in sevDesk gelöscht, legt der nächste Versuch ihn neu an.

`bin/worker.php` gleicht offene Zahlungen mit Stripe ab und arbeitet anstehende Aufträge ab. Ein `flock` auf `var/worker.lock` verhindert parallele Läufe. Im Docker-Betrieb läuft er als eigener Dienst jede Minute, auf Webhosting als Cronjob:

```
* * * * * php /pfad/bin/worker.php >> /pfad/var/worker.log 2>&1
```

Ohne aktive Online-Zahlung tut er nichts. `-v` gibt die Zähler aus, wenn etwas zu tun war.

### Stripe

`src/Stripe.php` spricht die API ohne SDK an: formularkodierte Anfragen, feste API-Version (`Stripe-Version`), damit eine Umstellung im Dashboard das Verhalten nicht ändert. Idempotency-Key je Sitzung. Die Zahlarten kommen aus dem Stripe-Dashboard, es gibt keine feste Liste im Code. Der Verbindungstest beim Speichern ist `GET /checkout/sessions?limit=1`, das darf auch ein eingeschränkter Schlüssel mit dem Recht „Checkout Sessions“ (`GET /balance` bräuchte zusätzlich „Balance“).

### sevDesk

`src/Sevdesk.php` erlaubt nur die Aufrufe in `Sevdesk::ALLOWED`. Erprobt am echten Konto; die Ergebnisse stehen im Konzept. Verhalten der API, auf das der Code Rücksicht nimmt:

- **Rechnungsanschrift.** Die Adresskategorie wird je Konto über ihren Namen nachgeschlagen, die IDs unterscheiden sich zwischen Konten. Eine Postanschrift wird nur für Deutschland angelegt.
- **Leistungsdatum** = Rechnungsdatum, der Veranstaltungstag steht im Positionstext. Ein Leistungsdatum nach dem Rechnungsdatum lehnt sevDesk ab. Preise brutto (`showNet = 0`).
- **Fußtext.** Zeilenumbrüche als `<br>`, sonst fallen sie im PDF weg.
- **Nummer.** Die Rechnungsnummer vergibt sevDesk erst beim Versand (`sendViaEmail`).
- **Buchen.** Zahlungen ohne Banktransaktion lassen sich nur auf Offline- bzw. Verrechnungskonten buchen. Die Auswahl in der Nutzerverwaltung zeigt deshalb nur diese.
- **Gutschrift.** Storno einer bezahlten Rechnung legt eine Gutschrift als Entwurf an. Die Rückzahlung wird mit **negativem** Betrag gebucht, ein positiver Betrag erzeugt einen zweiten Zahlungseingang.
- **Antworten** enthalten in Texten teils rohe Steuerzeichen. Gelesen wird deshalb mit `JSON_INVALID_UTF8_IGNORE` nach einer Bereinigung.

### Simulation

Mit der API-Adresse `simulation` antwortet eine Nachbildung von sevDesk (Tests, Staging). Sie speichert ihren Zustand in `var/sevdesk-simulation.json` und verschickt die Rechnungsmail über den normalen Mailer. Im Stripe-Testmodus werden Rechnungen immer simuliert, damit Testzahlungen keine echten Rechnungen in der Buchhaltung erzeugen.

### Schlüssel

Stripe-Schlüssel, Webhook-Geheimnis und sevDesk-Token werden in der Nutzerverwaltung eingegeben. Sie werden mit `secret_key` verschlüsselt in `settings` gespeichert und nie wieder angezeigt, nur Art und die letzten vier Zeichen. Ist ein Wert in der Server-Konfiguration gesetzt (`payments.*` in `config.php` bzw. `PB_STRIPE_SECRET_KEY` usw.), hat er Vorrang und das Feld ist gesperrt.

## Felder

Typen (`Fields::TYPES`): Textzeile, mehrzeiliger Text, E-Mail-Adresse, Telefonnummer, Zahl, Datum, Auswahlliste, Optionen (eine wählbar), Mehrfachauswahl, Bestätigung (Häkchen), nur Hinweistext. Name und E-Mail sind feste Felder und keine Einträge in `fields`.

Im Terminplaner werden die Feldkarten per Ziehen sortiert (`assets/admin.js`):

- Pointer-Events statt HTML5-Drag-and-drop, damit es auch auf Tablet und Handy geht. Am Fensterrand rollt die Seite mit. Mit der Tastatur: Anfasser fokussieren, Pfeiltasten verschieben.
- Nach jeder Verschiebung werden die versteckten Positionsfelder 10, 20, 30 … neu nummeriert, gespeichert wird mit „Speichern“.
- Ohne JavaScript bleibt ein Zahlenfeld „Reihenfolge“ in einem `<noscript>`. Versteckte Position und Zahlenfeld haben denselben Namen, das Zahlenfeld kommt zuletzt und gilt.
- Die Ersatzkarte für neue Felder ohne JavaScript steht selbst in einem `<noscript>`. Sie bekommt das Zahlenfeld deshalb direkt (`field_card(..., inNoscript: true)`): Ein verschachteltes `<noscript>` würde das äußere mit JavaScript zu früh beenden.
- Jede Feldkarte trägt die Klasse `field-<typ>` (z. B. `field-text`). Andere Klassen dürfen nicht so heißen.

## Mails

`Mailer` kommt ohne Abhängigkeiten aus:

- `mail.test_mode = true`: Die Mail wird nur als `.eml` unter `var/mails/` abgelegt (Staging, Tests), höchstens 200 Stück. Die Nutzerverwaltung zeigt sie im Mail-Protokoll.
- `smtp_host` gesetzt: Versand per SMTP (STARTTLS oder SSL, AUTH LOGIN).
- sonst PHP `mail()` (Webhosting). Im Docker-Image gibt es kein `mail()`.

Bestätigungs- und Absagemails an Kunden haben eine `.ics`-Datei ohne interne Angaben. Die Benachrichtigung ohne `.ics` geht immer an den Mitarbeiter, dem die Aktion gehört, dazu an die Adressen aus dem Feld „Benachrichtigung“, jede Adresse einmal.

## Design-Vorlagen

Der Administrator legt Vorlagen an (Farben, Schrift, Kopfbereich, Logo, eigenes CSS), Mitarbeiter wählen je Aktion eine. Ohne Vorlage gelten die globalen Einstellungen. Zwei Beispielvorlagen werden bei der Einrichtung einmal angelegt, solange es keine Vorlage gibt.

`Templates::css` erzeugt daraus einen `<style>`-Block: CSS-Variablen, Schriften (variable Schriftdateien, eine Datei für alle Stärken), Eckenrundung, Kopfbalken über die volle Fensterbreite, obwohl der Kopf im schmalen Rahmen sitzt. Eigenes CSS kommt zuletzt und darf den `<style>`-Block nicht verlassen.

Für eigenes CSS nutzbare Namen der öffentlichen Seiten:

| Variablen | Klassen |
|---|---|
| `--accent`, `--accent2`, `--text`, `--heading`, `--bg`, `--surface`, `--line`, `--muted`, `--radius`, `--radius-small`, `--header-bg`, `--header-text` | `.wrap` (Rahmen), `.header` mit `.logo`/`.company`, `.card`, `.footer`, `.steps`, `.btn` (`.primary`, `.small`), `.field`, `.choice-option`, `.calendar`, `.day-btn`, `.slot`, `.alert`, `.summary`; am `<body>` `.template` und `.template-<id>` |

Vor Version 9 hießen Klassen und Variablen deutsch (z. B. `.karte`, `.knopf`, `--akzent`). Gespeichertes CSS übersetzt die Umstellung automatisch.

## Sicherheit

- **Einbetten (CSP `frame-ancestors`).** Öffentliche Seiten dürfen überall eingebettet werden (Webseite des Kunden, Nextcloud „Externe Seiten“). Terminplaner und Nutzerverwaltung nur unter den Adressen aus der Einstellung „Einbetten erlaubt für“ und `embed_allowed`. Erlaubt sind dort nur Herkünfte `https://host[:port]` (auch `http`, auch `*.example.de`). Ein Pfad wie `/apps/external/1` wird abgeschnitten, alles andere verworfen, damit nichts Fremdes in den Header gerät.
- **Sitzung im iframe.** In „Externe Seiten“ läuft der Terminplaner im Rahmen einer anderen Domain. Bei HTTPS hat das Sitzungscookie deshalb `SameSite=None`.
- **Host-Header.** Ohne feste `base_url` stammen alle Links aus dem `Host`-Header, und den wählt der Absender frei. PlanBar nimmt dann nur Anfragen an die Hosts aus `trusted_hosts` an (Vorgabe `localhost`, `127.0.0.1`, `[::1]`), alle anderen bekommen HTTP 503.
- **CSRF-Token** in allen Formularen von Terminplaner und Nutzerverwaltung. Gesperrte oder gelöschte Konten werden beim nächsten Aufruf abgemeldet.
- **Drosselung** von Anmeldeversuchen und Buchungen je IP (`throttle`). Im Docker-Betrieb übernimmt Apache die echte Besucher-IP aus dem Reverse Proxy (`mod_remoteip`), vertraut werden nur private Netze.
- **CSV-Export** stellt Werten, die mit `=`, `+`, `-` oder `@` beginnen, ein `'` voran, damit Tabellenprogramme sie nicht als Formel ausführen.

## Tests

- `php tests/run.php`: Unit-Tests ohne Netz. Die Datenbank-Szenarien starten jeweils in einem eigenen Prozess mit eigener Datenbank im Temp-Ordner und brauchen `pdo_sqlite`. Fehlt es, werden sie mit Hinweis übersprungen; in der CI wird das vorher hart geprüft.
- `tests/events_db.php`: Veranstaltungen, Gästeliste, Sperre der Terminaktionen derselben Person.
- `tests/payments_db.php`: Online-Zahlung von der Reservierung bis zur Gutschrift, Stripe nachgebildet, sevDesk über die Simulation.
- `tests/planner_http.php`: startet einen lokalen PHP-Server, meldet sich im Terminplaner an und speichert eine Veranstaltung mit Design-Vorlage. Schickt die Feldnamen aus dem HTML und findet damit Felder, die das Speichern nicht liest.
- `tests/calendar_db.php`: welche Kalender eine Aktion je nach Einstellung abfragt, beschreibt und bei einer Absage bereinigt.
- **Nachbildungen.** `Http::$transport` ersetzt den echten HTTP-Aufruf für Stripe, sevDesk und CalDAV.

## CI und Staging

Die Pipeline (`.forgejo/workflows/ci.yml`) läuft nur auf dem ursprünglichen Entwicklungsserver mit eigenen Runner-Images. Für eigene Installationen ist sie nicht nötig.

1. **Prüfen:** PHP-Syntax, nötige Erweiterungen (`pdo_sqlite`, `curl`, `openssl`, `mbstring`, `dom`, `iconv`), Testsuite.
2. **Nichts Internes im öffentlichen Spiegel:** Das Repo wird öffentlich gespiegelt. Gesucht wird nach privaten Netzadressen mit Port, Pfaden zu Zugangsdaten und Stripe-Schlüsseln. Weitere Begriffe (z. B. Kundennamen) kommen aus der Forgejo-Variable `PUBLIC_BLOCKLIST` (erweiterte Regex, eine je Zeile), damit sie nicht selbst im Repo stehen. Eine `.env` darf nicht im Repo liegen.
3. **Deploy auf Staging** (nur `main`): Port 8096 auf dem CI-Server, Adresse aus der Forgejo-Variable `CI_HOST`.
   - `config.php` wird bei jedem Deploy neu geschrieben. `secret_key` und Admin-Passwort bleiben erhalten, eine `config.php` aus PlanBar 1 wird ersetzt (Admin-Passwort dann neu setzen).
   - Keine echten Zugangsdaten. Kalender: Radicale im Docker-Netz, Zugang `buchung` mit beliebigem Passwort. Mails per `mail()` an das zentrale Mailpit. Stripe im Testmodus über das Secret `STRIPE_TEST_SECRET_KEY` (abgelehnt wird alles, was kein Testschlüssel ist), sevDesk immer simuliert.
   - Legt `demo`, `demo-veranstaltung` und `demo-seminar` an (vorbei = in die Zukunft verschoben) und lässt den Worker einmal laufen, weil Staging keinen Worker-Dienst hat.
4. **Seiten antworten:** Startseite, Terminauswahl der Demo-Aktion, Veranstaltungsliste und Anmeldung, Webhook (405 bzw. 400/503). Mit Stripe-Testschlüssel muss die Anmeldung zum bezahlten Beispiel zur Zahlseite von Stripe führen. Antworten werden erst vollständig gelesen und dann durchsucht: `curl | grep -q` bricht bei langen Antworten mit SIGPIPE ab, und mit `pipefail` scheitert dann der Schritt.

Der Demo-Mitarbeiter `demo@example.invalid` hat anfangs kein Passwort, es wird in der Nutzerverwaltung zurückgesetzt.

## Deploy auf einen VPS

Bedienung von `deploy/hetzner-deploy.sh` steht in der README. Was das Skript dabei tut:

- Code per `git archive` des gewählten Stands nach `<VPS_DIR>/app.new`, dann Wechsel zu `app/`, der vorherige Stand bleibt als `app.old/`.
- Vor jedem Deploy eine Sicherung der Datenbank nach `<VPS_DIR>/backups/` (14 bleiben). `.env` und Daten-Volume fasst das Skript nie an.
- Bei `setup` entsteht `PB_SECRET_KEY` direkt auf dem VPS und verlässt ihn nicht.
- Bei `admin-password` geht das Passwort nur über die SSH-Verbindung (stdin), nie über eine Befehlszeile. Der Hash wird ebenfalls über stdin geschrieben, damit keine Shell seine `$`-Zeichen ersetzt.
- `migrate-v1` sichert zuerst die Datenbank, solange der alte Container läuft, stoppt ihn dann (wegen `unless-stopped` startet er nicht von selbst), kopiert das Volume und übersetzt in der `.env` nur die Namen (`TB_…` → `PB_…`). Alter Ordner, Container und Volume bleiben als Rückweg.
- Image (`deploy/Dockerfile`, bauen aus der Repo-Wurzel mit `docker build -f deploy/Dockerfile -t planbar .`): `php:8.3-apache`, die offiziellen PHP-Images enthalten bereits alle nötigen Erweiterungen. Der Code gehört root und ist für Apache nur lesbar, beschreibbar ist nur `var/` (Volume). `config.php` ist `deploy/config.env.php` und liest alle Einstellungen aus Umgebungsvariablen.
- Im Container beendet der Reverse Proxy TLS. Apache sperrt alles außerhalb des Webroots. Das Image des Workers entsteht beim Bauen des Web-Containers (`pull_policy: never`).
