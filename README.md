# PlanBar

PlanBar ist eine Online-Terminbuchung für Kunden mit CalDAV-Kalender, z. B. Nextcloud (eigene Instanz oder gehostet wie Hetzner Storage Share). Eine schlanke, selbst gehostete Alternative zu kommerziellen Terminbuchungsdiensten: PHP + SQLite, ohne Composer, ohne externe Datenbank, ohne Cookies im öffentlichen Teil.

Kunden buchen über eine öffentliche Seite. Der Termin landet per CalDAV direkt im Kalender des zuständigen Mitarbeiters, und vorhandene Kalendereinträge blockieren die Zeit.

Drei Bereiche:

| Bereich | Adresse | Wer | Zweck |
|---|---|---|---|
| Buchungsseiten | `/<adresse>` | Kunden | Termin buchen bzw. zu einer Veranstaltung anmelden, absagen |
| Terminplaner | `/planer/` | Mitarbeiter (eigenes Konto) | Eigene Aktionen und Veranstaltungen, Zeitfenster, Pflichtfelder, Buchungen und Teilnehmer, Profil mit Kalender-Zugang (CalDAV) |
| Nutzerverwaltung | `/admin/` | Administrator (Zugang aus `.env` bzw. `config.php`) | Mitarbeiter anlegen, sperren, Passwort zurücksetzen, löschen; Design-Vorlagen für die Buchungsseiten; globale Einstellungen. Keine Terminplaner-Funktionen. |

Terminplaner und Nutzerverwaltung lassen sich in andere Seiten einbetten, z. B. über die Nextcloud-App „Externe Seiten“.

## Funktionen

- **Aktionen**: beliebig viele Buchungsseiten, jede mit eigenem Link (`https://termine.example.de/<adresse>`).
- **Zeitfenster pro Aktion**: Datum von/bis, Uhrzeit von/bis und Wochentage, z. B. „17.–19.01., jeweils 08:00–17:00 Uhr“. Mehrere Fenster sind möglich, etwa für eine Mittagspause. Dazu kommen Termindauer, Taktung, Puffer, Mindestvorlauf und Plätze je Termin.
- **Pflichtfelder**: frei definierbare Felder (Text, Telefon, E-Mail, Zahl, Datum, Auswahlliste, Optionen, Mehrfachauswahl, Bestätigungs-Häkchen, Hinweistext). Jedes Feld ist optional oder Pflicht und wird wahlweise **vor** der Terminauswahl auf einer eigenen Fragen-Seite abgefragt oder danach. Name und E-Mail sind immer Pflicht.
- **Ablauf**: Fragen → Termin → Ihre Daten → Prüfen → Bestätigung.
- **Kalender per CalDAV** (getestet mit Nextcloud und Radicale):
  - Belegte Zeiten werden live per CalDAV gelesen, Serientermine eingeschlossen.
  - Gebuchte Termine werden eingetragen und bei einer Absage wieder entfernt.
  - Weitere Kalender können zusätzlich Zeiten blockieren.
  - Die Kalender trägt jeder Mitarbeiter einmal in seinem Profil ein. Sie gelten für alle seine Aktionen. Eine Aktion kann stattdessen ohne Kalender laufen oder, selten nötig, einen eigenen Kalender nutzen.
- **E-Mails**:
  - Bestätigung an den Kunden mit `.ics`-Anhang und Absage-Link.
  - Benachrichtigung ohne `.ics` bei neuen Buchungen und bei Absagen: immer an den Mitarbeiter, dem die Aktion gehört (E-Mail seines Kontos), dazu an optionale weitere Empfänger der Aktion.
- **Mitarbeiter arbeiten unabhängig**: Jeder sieht im Terminplaner nur seine eigenen Aktionen und Buchungen.
  - Buchungsliste mit Filter, Absage (wahlweise mit Info an den Kunden) und CSV-Export.
  - Vorschau der freien Termine und Verbindungstest zum Kalender.
  - Profil: Name, E-Mail, Passwort, Kalender-Adressen und eigener Kalender-Zugang (Benutzer + Passwort, bei Nextcloud ein App-Passwort). Das Passwort wird mit AES-256-GCM verschlüsselt gespeichert, der Schlüssel liegt in `.env` bzw. `config.php`.
  - **Anmeldung mit der E-Mail-Adresse**: Der Anmeldename der Mitarbeiter ist ihre E-Mail-Adresse (Groß-/Kleinschreibung egal). Ändern kann sie nur die Verwaltung. Ältere Konten ohne E-Mail-Adresse melden sich mit dem bisherigen Benutzernamen an, bis die Verwaltung eine E-Mail-Adresse einträgt.
- **Nutzerverwaltung**:
  - Mitarbeiter anlegen (vorläufiges Passwort, beim ersten Anmelden muss ein eigenes gesetzt werden), sperren, Passwort zurücksetzen, Kalender-Zugang entfernen.
  - Löschen nur mit Übertragung der Aktionen an einen anderen Mitarbeiter.
  - Globale Einstellungen: Firmenname, Logo, Farbe, Kontakthinweis, Fußzeile, Impressum, Datenschutz, Systemstatus, Testmail, Mail-Protokoll. Vorgaben dafür lassen sich auch per Umgebungsvariable setzen (siehe *Konfiguration*).
- **Design-Vorlagen** für die Buchungsseiten:
  - Der Administrator legt unter *Vorlagen* beliebig viele Vorlagen an: Haupt- und Zweitfarbe, Text-, Überschriften- und Hintergrundfarben, Schrift (System, Montserrat + Open Sans, Hanken Grotesk, Mulish, Georgia), Eckenrundung, Kopfbereich (schlicht oder farbiger Balken), Knöpfe in Großbuchstaben, Zierleiste, eigenes Logo und eigener Name im Kopf, dazu optional eigenes CSS.
  - Vorschau mit Beispielinhalt direkt aus der Bearbeitung, Duplizieren, Löschen (betroffene Aktionen fallen auf das Standard-Aussehen zurück).
  - Mitarbeiter wählen im Terminplaner je Aktion unter *Design der Buchungsseite* eine Vorlage. Ohne Vorlage gelten Farbe und Logo aus den globalen Einstellungen. Die Vorlage gilt auch für die Absageseite.
  - Mitgeliefert werden zwei Beispiel-Vorlagen als Ausgangspunkt für eigene Hausfarben: **Beispiel: Modern** (Montserrat, Kopfbalken, Zierleiste) und **Beispiel: Sachlich** (Hanken Grotesk, eckige Formen). Sie werden nur angelegt, wenn noch keine Vorlage existiert, und lassen sich frei ändern oder löschen.
  - Die Schriften liegen unter `public/assets/fonts/` und werden vom eigenen Server geladen (keine Google-Fonts-Anfragen). Lizenz: SIL Open Font License 1.1, die Lizenztexte liegen daneben.
- **Veranstaltungen** (Seminare, Infoabende, Workshops): eine Aktion mit festem Termin und Platzkontingent, angelegt im Terminplaner über *+ Neue Veranstaltung*.
  - Inhalte: Titel, Untertitel, Art, Kurztext für Übersichten, Beschreibung, Zielgruppe, Bild (Upload, JPEG/PNG/WebP bis 4 MB, gespeichert unter `var/images/`), Ablauf (`19:00 Begrüßung` je Zeile), Referenten (`Name | Rolle` je Zeile), Ort mit Anfahrtshinweis, Einlass.
  - Plätze, Personen je Anmeldung, Preis pro Person (mit eingerichteter Online-Zahlung nur mit Zahlung, siehe *Online-Zahlung und Rechnung*), Anmeldeschluss, Frist für die Online-Absage (auch „bis zum Vortag“, also bis 23:59 Uhr am Tag vor der Veranstaltung), Zusatzfragen wie bei Aktionen. Teilnehmer sagen über den Link in der Bestätigungsmail selbst ab; nach Ablauf der Frist zeigt die Seite, bis wann es möglich war.
  - Sichtbarkeit *Entwurf* oder *Veröffentlicht*. **Veranstaltung absagen** storniert alle Anmeldungen und informiert die Teilnehmer per E-Mail; die Seite zeigt danach „abgesagt“.
  - Öffentliche Seite `/<adresse>`: Infos, Anmeldeformular mit Personenzahl, Prüfen, Bestätigung. Plätze werden unter Datenbanksperre gezählt, damit nicht überbucht wird.
  - Kalender: Für Veranstaltungen wird kein CalDAV-Kalender abgefragt oder beschrieben. Eine veröffentlichte Veranstaltung belegt aber die Zeit in den anderen Aktionen derselben Person (wie Buchungen, siehe `block_other_event_types`). Termine blockieren umgekehrt keine Veranstaltung.
  - Teilnehmer erscheinen unter *Buchungen* (mit Personenzahl, CSV-Export mit Spalte „Personen“). **Gästeliste drucken** (in der Veranstaltung und in der Buchungsliste) öffnet eine druckfertige A4-Liste der bestätigten Anmeldungen, nach Name sortiert, mit Zusatzfragen als Spalten und einem Kästchen zum Abhaken am Einlass; über den Druckdialog des Browsers auch als PDF. Mails: Anmeldebestätigung mit `.ics`, Benachrichtigung mit Belegung, Storno, Absage.
  - **Öffentliche Liste** `GET /api/events.php` für Webseiten, siehe *Öffentliche Liste der Veranstaltungen*.
- **Schutz vor Doppelbuchung**: Kurz vor dem Speichern wird unter einer Datenbanksperre noch einmal gegen Kalender und Datenbank geprüft. Eine Buchung sperrt die Zeit auch in den anderen Aktionen derselben Person (abschaltbar mit `block_other_event_types` bzw. `PB_BLOCK_OTHER_EVENT_TYPES`).
- **Ohne Cookies** im öffentlichen Teil: Der Zustand steckt in den Formularfeldern. Die Seite funktioniert deshalb auch eingebettet (iframe).

## Aufbau

```
config.example.php   Vorlage für config.php (Webhosting; Zugangsdaten, nie im Repo)
docker-compose.yml   Schnellstart mit Docker (Port 8080)
public/              Webroot: index.php (Buchung), storno.php, image.php (Veranstaltungsbilder), api/events.php, api/stripe-webhook.php, planer/, admin/, assets/
src/                 Code (Db, CalDav, Ical, Slots, Fields, Mailer, Booking, Event, User, Auth, Templates, view, helpers, guest_list;
                     Online-Zahlung: Payments, Stripe, Sevdesk, Http, admin_payments)
bin/                 admin-hash.php (Passwort-Hash), demo.php (Beispiel-Aktion), demo-event.php (Beispiel-Veranstaltungen), backup.php (SQLite-Sicherung),
                     worker.php (Hintergrundlauf der Online-Zahlung)
docs/                entwicklung.md (Aufbau und Funktionsweise für Entwickler), Konzepte (z. B. konzept-eventbuchung-stripe-sevdesk.md)
deploy/              Docker-Image, .env-Vorlage, Compose-Datei und Deploy-Skript für einen VPS hinter Reverse Proxy
tests/               run.php (Unit-Tests und Aufruf der Datenbank-Szenarien *_db.php)
var/                 entsteht zur Laufzeit: planbar.sqlite, error.log, images/ (Veranstaltungsbilder), mails/ (Testmodus, nur lokal und in Tests)
```

Voraussetzungen: PHP ≥ 8.1 mit `pdo_sqlite` (SQLite ≥ 3.25), `curl`, `openssl`, `mbstring`, `dom` und `iconv`. Composer und eine Datenbank werden nicht gebraucht.

## Öffentliche Liste der Veranstaltungen

`GET /api/events.php` liefert alle veröffentlichten und abgesagten Veranstaltungen, die noch nicht vorbei sind, nach Beginn sortiert. Die Antwort enthält keine Teilnehmerdaten und darf von jeder Webseite abgerufen werden (CORS offen, 60 Sekunden Cache). Gedacht ist sie für eine Webseite, die daraus regelmäßig eine eigene Übersicht erzeugt; angemeldet wird immer auf der Seite in `url`.

```json
{
  "version": 1,
  "generated": "2027-01-07T12:00:00+01:00",
  "events": [{
    "id": 7, "slug": "infoabend-2027-01", "title": "Infoabend", "subtitle": "", "category": "Infoabend",
    "summary": "Kurztext für Übersichten", "description": "Beschreibung (Absätze, **fett**)", "audience": "",
    "start": "2027-01-28T19:00:00+01:00", "end": "2027-01-28T21:00:00+01:00", "doors_open": "2027-01-28T18:45:00+01:00",
    "registration_deadline": "2027-01-28T19:00:00+01:00",
    "venue": {"name": "Gemeindesaal", "street": "Musterweg 1", "postal_code": "12345", "city": "Musterstadt", "note": ""},
    "image": "https://termine.example.de/image.php?n=ev-7-0123456789ab.jpg",
    "agenda": [{"time": "19:00", "title": "Begrüßung"}], "speakers": [{"name": "Erika Beispiel", "role": "Referentin"}],
    "price_cents": 2500, "price_note": "", "capacity": 25, "seats_free": 18, "max_persons": 3,
    "status": "published", "registration_open": true, "url": "https://termine.example.de/infoabend-2027-01",
    "updated": "2027-01-06T10:00:00+01:00"
  }]
}
```

- `status`: `published` oder `cancelled` (abgesagte bleiben bis zu ihrem Ende in der Liste). `doors_open`, `image` und `updated` können `null` sein.
- `registration_open` ist `false`, wenn der Anmeldeschluss vorbei oder alles ausgebucht ist. `seats_free` ist eine Momentaufnahme.
- `version` wird nur bei inkompatiblen Änderungen erhöht. Neue Felder können ohne neue Version dazukommen.

## Online-Zahlung und Rechnung (Zusatzmodul)

Für Veranstaltungen mit Preis: Teilnehmer bezahlen bei der Anmeldung über Stripe. Danach bekommen sie automatisch eine Rechnung aus sevDesk, die dort schon als bezahlt verbucht ist. Hintergrund und Entscheidungen: [docs/konzept-eventbuchung-stripe-sevdesk.md](docs/konzept-eventbuchung-stripe-sevdesk.md).

- **Ein und aus:** Ohne Stripe-Schlüssel läuft alles wie bisher. Mit Schlüssel gilt für **jede** Veranstaltung mit Preis: Anmeldung nur mit Online-Zahlung. Ohne sevDesk-Token gibt es Zahlung ohne automatische Rechnung.
- **Ablauf für Teilnehmer:**
  1. Anmeldeformular mit Rechnungsanschrift (Firma und USt-IdNr. optional), dann Prüfen.
  2. „Weiter zur Zahlung“ führt zur Zahlseite von Stripe. Die Plätze sind 30 Minuten reserviert.
  3. Nach der Zahlung kommen Bestätigung und Rechnung per E-Mail.
  4. Wer auf der Zahlseite abbricht, gibt die Plätze sofort wieder frei.
- **Zahlarten:** alle, die im Stripe-Dashboard aktiviert sind und zu Euro passen. PlanBar gibt keine Liste vor. Zahlarten mit späterer Bestätigung halten den Platz, bis Stripe Erfolg oder Fehlschlag meldet.
- **Absage:**
  - Teilnehmer sagen über den Link in der Bestätigungsmail innerhalb der Frist der Veranstaltung ab, z. B. „bis zum Vortag (23:59 Uhr)“. Der Betrag wird dann voll über Stripe erstattet, und sevDesk schickt eine Gutschrift.
  - Im Terminplaner kann beim Absagen gewählt werden, ob erstattet wird.
  - **Veranstaltung absagen** erstattet allen.
  - Die Stripe-Gebühr bekommt der Betreiber bei einer Erstattung nicht zurück.
- **Rechnung (sevDesk):**
  - Ablauf: Kontakt anlegen (bei derselben E-Mail und Anschrift wiederverwendet), Rechnung mit Leistungsdatum = Rechnungsdatum, Veranstaltungstag im Positionstext, Bruttopreis, Versand per Mail aus sevDesk.
  - Danach wird die Rechnung auf dem Verrechnungskonto „Stripe“ als bezahlt gebucht.
  - Bei Fehlern versucht PlanBar es mit wachsendem Abstand erneut und schreibt dem Mitarbeiter nach dem 3. und 8. Versuch. Im Terminplaner gibt es „Rechnung erneut versuchen“.
- **Im Terminplaner:** Zahlungsstand, Rechnungs- und Gutschriftnummer und Rechnungsanschrift stehen bei der Anmeldung, der CSV-Export hat die Spalten Zahlung, Betrag, Rechnung und Gutschrift.

**Einrichtung** (Nutzerverwaltung → *Einstellungen* → *Zahlung und Rechnung*):

1. **Stripe-Schlüssel:** Im Stripe-Dashboard unter *Entwickler → API-Schlüssel* einen **eingeschränkten Schlüssel** anlegen (`rk_live_…`) mit den Rechten Checkout Sessions: Schreiben, PaymentIntents: Lesen, Refunds: Schreiben. PlanBar prüft ihn beim Speichern und zeigt danach nur die letzten vier Zeichen.
2. **Webhook:** Im Stripe-Dashboard unter *Entwickler → Webhooks* einen Endpunkt `https://<adresse>/api/stripe-webhook.php` anlegen mit den Ereignissen `checkout.session.completed`, `checkout.session.expired`, `checkout.session.async_payment_succeeded`, `checkout.session.async_payment_failed` und `charge.refunded`, dann das Geheimnis `whsec_…` eintragen. Ohne Webhook funktioniert es auch: PlanBar fragt bei der Rückkehr des Kunden und jede Minute im Hintergrund selbst bei Stripe nach.
3. **Belege von Stripe abschalten:** *Einstellungen → Geschäft → Kunden-E-Mails → Erfolgreiche Zahlungen* aus, sonst bekommt der Kunde zusätzlich zur Rechnung einen Stripe-Beleg.
4. **sevDesk-Token** eintragen (sevDesk → Einstellungen → Benutzer). Die Seite zeigt den Firmennamen des Kontos zur Kontrolle. Danach Zahlungsart (z. B. „Online-Zahlung“), Verrechnungskonto (Offline-Konto „Stripe“ in sevDesk anlegen), Ansprechpartner und Steuersatz wählen.
5. Mit einem Testschlüssel (`rk_test_…`/`sk_test_…`) ausprobieren: Die Anmeldeseite zeigt dann „Testmodus“, Testkarte `4242 4242 4242 4242`. Im Testmodus werden Rechnungen und Gutschriften nur **simuliert**: Der Teilnehmer bekommt eine Mail mit dem Hinweis „Simulation“, im sevDesk-Konto entsteht nichts. Erst mit dem Liveschlüssel gehen sie an sevDesk.

**Betrieb:**
- Docker: Der Dienst `worker` (Container `planbar-worker`) läuft automatisch mit.
- Webhosting: einen Cronjob jede Minute einrichten: `php /pfad/bin/worker.php`.
- Der Hintergrundlauf gibt abgelaufene Reservierungen frei, gleicht offene Zahlungen mit Stripe ab und holt fehlgeschlagene Rechnungen nach.

**Staging:**
- Stripe läuft im Testmodus mit dem Forgejo-Secret `STRIPE_TEST_SECRET_KEY`. Fehlt es, kann der Testschlüssel in der Nutzerverwaltung eingetragen werden.
- sevDesk läuft dort immer als **Simulation** (`payments.sevdesk_api_url = 'simulation'`): Rechnungs- und Gutschrift-Mails kommen im Mailpit an, eine echte Rechnung entsteht nicht.
- Beispiel: `/demo-seminar`.

## Lokal testen

```sh
php tests/run.php                 # Unit-Tests
php -S localhost:8000 -t public   # braucht pdo_sqlite
```

Die Integrationstests laufen auf dem Staging (siehe unten), weil das lokale PHP hier kein `pdo_sqlite` hat.

## Konfiguration

Alles, was je Installation verschieden ist, kommt aus der Konfiguration oder wird in der Oberfläche gepflegt. Im Code stehen keine echten Adressen, Firmennamen oder Zugangsdaten.

| Wo | Was |
|---|---|
| **Umgebungsvariablen** (`.env`, Vorlage `deploy/env.example`) – Docker | Adresse, Zeitzone, Admin-Zugang, Schlüssel, Mailversand (SMTP), optional Vorgaben für Firmenname, Logo, Farbe und Texte |
| **`config.php`** (Vorlage `config.example.php`) – Webhosting ohne Docker | dieselben Werte als PHP-Array |
| **Nutzerverwaltung** `/admin/` | Firmenname, Logo, Akzentfarbe, Kontakthinweis, Fußzeile, Impressum, Datenschutz, Übersichtsseite, Einbetten erlaubt für (z. B. Nextcloud); Design-Vorlagen; Mitarbeiter |
| **Terminplaner** `/planer/` | je Mitarbeiter: Aktionen, Zeitfenster, Felder, Kalender, Benachrichtigungen, Kalender-Zugang |

Die Werte im Docker-Image (Umgebungsvariable) bzw. in `config.php` (Schlüssel im PHP-Array):

| Variable | `config.php` | Standard | Bedeutung |
|---|---|---|---|
| `PB_BASE_URL` | `base_url` | – | **Pflicht**, sobald die Anwendung unter einem eigenen Namen erreichbar ist. Öffentliche Adresse des Webroots ohne `/` am Ende, z. B. `https://termine.example.de` |
| `PB_TRUSTED_HOSTS` | `trusted_hosts` | `localhost, 127.0.0.1, [::1]` | Nur bei leerer Adresse: angenommene Hostnamen ohne `http://` und Port, z. B. für einen Test im eigenen Netz. Andere Aufrufe beantwortet PlanBar mit HTTP 503. Eine eigene Liste ersetzt die Vorgabe; im Docker-Image braucht der Healthcheck `127.0.0.1` |
| `PB_TIMEZONE` | `timezone` | `Europe/Berlin` | Zeitzone für Termine, Kalender und Container |
| `PB_BLOCK_OTHER_EVENT_TYPES` | `block_other_event_types` | `true` | Eine Buchung sperrt die Zeit auch in allen anderen Aktionen derselben Person. `false` = Aktionen laufen parallel (z. B. getrennte Räume oder Teams), dann sperrt nur der Kalender |
| `PB_ADMIN_USER` | `admin.user` | `admin` | Anmeldename der Nutzerverwaltung |
| `PB_ADMIN_PASSWORD_HASH` | `admin.password_hash` | – | Hash aus `php bin/admin-hash.php`, in der `.env` in 'einfachen Anführungszeichen' |
| `PB_SECRET_KEY` | `secret_key` | – | **Pflicht.** Verschlüsselt die Kalender-Passwörter der Mitarbeiter und die Schlüssel der Online-Zahlung. Erzeugen mit `openssl rand -base64 32`, danach nie mehr ändern, sonst müssen alle ihr App-Passwort neu eintragen |
| `PB_MAIL_TEST_MODE` | `mail.test_mode` | `true` | `true` = Mails nur unter `var/mails/` ablegen, nichts versenden (Mail-Protokoll in der Nutzerverwaltung) |
| `PB_MAIL_SENDER`, `PB_MAIL_SENDER_NAME` | `mail.sender`, `mail.sender_name` | `termine@example.invalid`, `PlanBar` | Absender; der Name wird durch den Firmennamen ersetzt, sobald einer gesetzt ist |
| `PB_SMTP_HOST`, `PB_SMTP_PORT`, `PB_SMTP_SECURITY`, `PB_SMTP_USER`, `PB_SMTP_PASSWORD` | `mail.smtp_host` usw. | –, `587`, `tls` | SMTP-Versand (`tls` = STARTTLS, `ssl`, `none`). Ohne Host gilt PHP `mail()` (Webhosting). Im Container nötig, dort gibt es kein `mail()` |
| `PB_EMBED_ALLOWED` | `embed_allowed` | – | Optional, normalerweise leer: zusätzliche Adressen (durch Komma getrennt), unter denen Terminplaner und Nutzerverwaltung eingebettet werden dürfen. Üblich ist die Einstellung in der Nutzerverwaltung. Öffentliche Buchungsseiten dürfen immer überall eingebettet werden |
| `PB_CALDAV_USER`, `PB_CALDAV_PASSWORD` | `caldav.user`, `caldav.password` | – | Optional, normalerweise leer: zentraler CalDAV-Zugang für Mitarbeiter ohne eigenen |
| `PB_STRIPE_SECRET_KEY`, `PB_STRIPE_WEBHOOK_SECRET`, `PB_SEVDESK_TOKEN` | `payments.stripe_key`, `payments.stripe_webhook_secret`, `payments.sevdesk_token` | – | Optional, normalerweise leer: Online-Zahlung und Rechnung. Üblich ist die Eingabe in der Nutzerverwaltung (verschlüsselt). Hier gesetzt haben sie Vorrang und sind dort gesperrt |
| `PB_COMPANY`, `PB_LOGO_URL`, `PB_COLOR`, `PB_CONTACT_NOTE`, `PB_FOOTER`, `PB_IMPRINT_URL`, `PB_PRIVACY_URL`, `PB_OVERVIEW` | `presets.company` usw. | – | Vorgaben für die Einstellungen der Nutzerverwaltung (Farbe als `#rrggbb`, Zeilenumbrüche als `\n`, `PB_OVERVIEW`: Startseite listet alle aktiven Aktionen) |
| `PB_PORT` | – | `8080` | Nur `docker-compose.yml` in der Repo-Wurzel: Port auf dem Host |
| `PROXY_NETWORK` | – | `proxy` | Nur `deploy/docker-compose.yml`: Docker-Netz des Reverse Proxy |

`config.php` liegt neben `src/`, nicht im Webroot und nicht im Repo. Nach Änderungen an der `.env` den Container neu erstellen (`docker compose up -d` bzw. `deploy/hetzner-deploy.sh restart`).

**Vorgaben und Nutzerverwaltung:** Ein in der Nutzerverwaltung gespeicherter Wert hat immer Vorrang. Bleibt ein Feld dort leer, gilt die Vorgabe aus der Umgebung bzw. `config.php`. Wer alles über die Oberfläche pflegen will, lässt `PB_COMPANY` usw. leer.

## Schnellstart mit Docker

```sh
git clone https://github.com/pandora1986/PlanBar.git planbar && cd planbar
cp deploy/env.example .env
sed -i "s|^PB_SECRET_KEY=.*|PB_SECRET_KEY=$(openssl rand -base64 32)|" .env
docker compose up -d --build
docker compose exec planbar php bin/admin-hash.php   # Ausgabe als PB_ADMIN_PASSWORD_HASH in die .env
docker compose up -d                                       # .env neu einlesen
```

Danach `http://localhost:8080/admin/` öffnen, unter *Einstellungen* Firmenname usw. eintragen und unter *Mitarbeiter* die Konten anlegen. Für den echten Betrieb einen Reverse Proxy mit HTTPS davorsetzen, `PB_BASE_URL` setzen und den Mailversand einrichten (`PB_SMTP_…`, `PB_MAIL_TEST_MODE=false`). Die Datenbank liegt im Volume `data`.

**Update einer bestehenden Installation:** Ist `PB_BASE_URL` bzw. `base_url` leer, vor dem Update eintragen. Sonst antwortet PlanBar unter dem eigenen Namen mit HTTP 503. Grund: Die Links in den Mails kamen sonst aus dem frei wählbaren `Host`-Header.

## Update von PlanBar 1 (Terminbuchung)

Mit Version 2 heißen alle Einstellungen, Datenbanktabellen und technischen Namen englisch, das Präfix der Umgebungsvariablen ist `PB_` statt `TB_`. Alte Namen werden nicht mehr gelesen.

- **Datenbank:** wird beim ersten Aufruf automatisch migriert (Tabellen, Spalten und gespeicherte Werte). Aus `var/termine.sqlite` wird `var/planbar.sqlite`. Vorher eine Sicherung anlegen (`php bin/backup.php <datei>`).
- **`.env` (Docker):** Variablen umbenennen, die Werte bleiben. Auf dem VPS erledigt das `deploy/hetzner-deploy.sh migrate-v1` (siehe unten).
- **`config.php` (Webhosting):** Schlüssel umbenennen, Vorlage ist `config.example.php`.
- **Absage-Links und Kalendereinträge** aus Version 1 funktionieren weiter.

| Bis Version 1 | Ab Version 2 |
|---|---|
| `TB_BASIS_URL` / `basis_url` | `PB_BASE_URL` / `base_url` |
| `TB_ZEITZONE` / `zeitzone` | `PB_TIMEZONE` / `timezone` |
| `TB_SCHLUESSEL` / `schluessel` | `PB_SECRET_KEY` / `secret_key` |
| `TB_ADMIN_BENUTZER`, `TB_ADMIN_PASSWORT_HASH` / `admin.benutzer`, `admin.passwort_hash` | `PB_ADMIN_USER`, `PB_ADMIN_PASSWORD_HASH` / `admin.user`, `admin.password_hash` |
| `TB_MAIL_TESTMODUS`, `TB_MAIL_ABSENDER`, `TB_MAIL_ABSENDER_NAME` / `mail.testmodus`, `mail.absender`, `mail.absender_name` | `PB_MAIL_TEST_MODE`, `PB_MAIL_SENDER`, `PB_MAIL_SENDER_NAME` / `mail.test_mode`, `mail.sender`, `mail.sender_name` |
| `TB_SMTP_HOST`, `TB_SMTP_PORT`, `TB_SMTP_SICHERHEIT`, `TB_SMTP_BENUTZER`, `TB_SMTP_PASSWORT` / `mail.smtp_*` | `PB_SMTP_HOST`, `PB_SMTP_PORT`, `PB_SMTP_SECURITY`, `PB_SMTP_USER`, `PB_SMTP_PASSWORD` / `mail.smtp_host`, `smtp_port`, `smtp_security`, `smtp_user`, `smtp_password` |
| `TB_CALDAV_BENUTZER`, `TB_CALDAV_PASSWORT` / `caldav.benutzer`, `caldav.passwort` | `PB_CALDAV_USER`, `PB_CALDAV_PASSWORD` / `caldav.user`, `caldav.password` |
| `TB_EINBETTEN_ERLAUBT` / `einbetten_erlaubt` | `PB_EMBED_ALLOWED` / `embed_allowed` |
| `TB_VERTRAUTE_HOSTS` / `vertraute_hosts` | `PB_TRUSTED_HOSTS` / `trusted_hosts` |
| `TB_ANDERE_AKTIONEN_SPERREN` / `andere_aktionen_sperren` | `PB_BLOCK_OTHER_EVENT_TYPES` / `block_other_event_types` |
| `TB_FIRMA`, `TB_LOGO_URL`, `TB_FARBE`, `TB_KONTAKT_HINWEIS`, `TB_FUSSZEILE`, `TB_IMPRESSUM_URL`, `TB_DATENSCHUTZ_URL`, `TB_UEBERSICHT` / `vorgaben` | `PB_COMPANY`, `PB_LOGO_URL`, `PB_COLOR`, `PB_CONTACT_NOTE`, `PB_FOOTER`, `PB_IMPRINT_URL`, `PB_PRIVACY_URL`, `PB_OVERVIEW` / `presets` |
| `TB_PORT`, `PROXY_NETZ` | `PB_PORT`, `PROXY_NETWORK` |
| `daten_dir` | `data_dir` |

## Einrichtung

### 1. Kalender (CalDAV), Beispiel Nextcloud

PlanBar braucht je Mitarbeiter einen CalDAV-Kalender mit Schreibrecht. Für Nextcloud (auch Storage Share) macht das jeder Mitarbeiter mit seinem eigenen Konto:

1. Optional einen eigenen Kalender für Online-Buchungen anlegen, z. B. „Termine Online“. Der normale Kalender geht auch.
2. *Persönliche Einstellungen → Sicherheit → Neues App-Passwort erstellen*, Name z. B. „Terminplaner“.
3. CalDAV-Adresse des Kalenders kopieren: Kalender-App → „…“ am Kalender → *Interne Adresse kopieren*. Das Format ist `https://<host>/remote.php/dav/calendars/<benutzer>/<kalender>/`.
4. Im Terminplaner unter *Profil → Kalender (CalDAV)* die Kalender-Adresse, den Nextcloud-Benutzernamen und das App-Passwort eintragen und mit *Speichern und testen* prüfen. Weitere Kalender, die nur belegte Zeiten liefern (z. B. der persönliche), kommen ins Feld darunter.

Andere CalDAV-Server funktionieren genauso. Neue Aktionen nutzen automatisch den Kalender aus dem Profil.

Optional: App **Externe Seiten** (External sites) installieren und `https://termine.example.de/planer/` für die Mitarbeiter eintragen, `https://termine.example.de/admin/` nur für die Verwaltung. Damit der Browser die Seiten im Rahmen anzeigt, in der Nutzerverwaltung unter *Einstellungen → Einbetten erlaubt für* die Adresse der Nextcloud eintragen, z. B. `https://cloud.example.de`.

### 2. Webhosting mit PHP (z. B. Hetzner-Webhosting)

1. Ordner hochladen, z. B. nach `termine/`: `public/`, `src/`, `bin/` und `config.example.php`.
2. Die Domain bzw. Subdomain auf `termine/public` als Dokumentenverzeichnis zeigen lassen. `src/`, `var/` und `config.php` liegen dann außerhalb des Webroots.
3. `config.example.php` nach `config.php` kopieren und ausfüllen:
   - `base_url`
   - `secret_key`: einmal erzeugen mit `php -r 'echo base64_encode(random_bytes(32)), PHP_EOL;'` und **nie mehr ändern**, sonst müssen alle Mitarbeiter ihr App-Passwort neu eintragen
   - `mail` (`sender`, `test_mode => false`)
   - `admin.password_hash`: mit `php bin/admin-hash.php` erzeugen
   - optional `presets` (Firmenname, Logo, Farbe …), sonst alles in der Nutzerverwaltung
4. Das PHP muss `termine/var/` beschreiben können. Der Ordner wird beim ersten Aufruf angelegt.
5. `https://termine.example.de/admin/` öffnen und unter *Einstellungen* Firmenname, Kontakthinweis und Datenschutz-Link eintragen. Danach *Testmail senden*.
6. Unter *Mitarbeiter* die Konten anlegen. Die angezeigten Zugangsdaten (Adresse, E-Mail-Adresse als Anmeldename, vorläufiges Passwort) an die Mitarbeiter weitergeben.
7. Die Mitarbeiter melden sich unter `/planer/` an, setzen ein eigenes Passwort, hinterlegen im Profil ihren Kalender und den Zugang dazu und legen ihre erste Aktion an.

Zugangsdaten gehören nur in `config.php` bzw. `.env`, nie ins Repo (beide stehen in `.gitignore`).

### Hinweise

- **Terminplaner/Nutzerverwaltung im iframe**: Die Sitzung nutzt bei HTTPS das Cookie-Attribut `SameSite=None`. Browser, die Cookies von Drittseiten grundsätzlich sperren (Safari, Firefox im strengen Modus), lassen die Anmeldung in „Externe Seiten“ trotzdem scheitern. Dann die Seite in einem neuen Tab öffnen. Am wenigsten Probleme gibt es mit einer Subdomain derselben Domain wie die einbettende Seite (z. B. Nextcloud).
- **Termine im Kalender verschieben oder löschen**: Bei Einzelterminen (1 Platz) zählt die Kalenderbelegung. Wer einen gebuchten Termin im Kalender verschiebt, blockiert die neue Zeit. Die alte Zeit bleibt aber gesperrt, solange die Buchung im Admin-Bereich nicht abgesagt ist. Absagen deshalb über den Admin-Bereich machen, damit auch der Kunde informiert wird.
- **Mitarbeiter löschen**: Seine Aktionen samt Buchungen gehen an einen anderen Mitarbeiter. Neue Termine kommen dann in dessen Kalender aus dem Profil (bei Aktionen mit eigenem Kalender weiter in diesen, aber über den Zugang des neuen Mitarbeiters). Schon eingetragene Termine bleiben, wo sie sind, und werden bei einer Absage dort entfernt. Wer nur vorübergehend nicht arbeitet, wird besser gesperrt.
- **Bestehende Aktionen ohne Mitarbeiter** (aus der Zeit vor der Nutzerverwaltung) zeigt die Nutzerverwaltung an und ordnet sie einem Mitarbeiter zu.
- **Mehrere Plätze je Termin**: Dann zählen die Buchungen in der Datenbank. Die eigenen Kalendereinträge der Aktion blockieren in diesem Fall nicht.

### Alternative: Docker-Container auf einem VPS hinter Reverse Proxy

Statt Webhosting läuft die Anwendung als einzelner Container (PHP 8.3 + Apache) hinter einem Reverse Proxy, hier am Beispiel nginx Proxy Manager. Das Deploy-Skript heißt aus historischen Gründen `hetzner-deploy.sh`, funktioniert aber mit jedem Server mit SSH und Docker. Der Container öffnet keinen Port nach außen. Die Dateien liegen unter `deploy/`:

| Datei | Zweck |
|---|---|
| `deploy/Dockerfile` | Image auf Basis von `php:8.3-apache`, Webroot `public/`, nur `var/` beschreibbar |
| `deploy/apache.conf`, `deploy/php.ini` | Apache mit echter Besucher-IP aus dem Proxy (`mod_remoteip`), PHP-Produktionseinstellungen |
| `deploy/docker-compose.yml` | Container `planbar` und `planbar-worker` (Hintergrundlauf der Online-Zahlung, jede Minute), Volume `planbar-data` (SQLite, Log), Einstellungen per `env_file` aus `.env`, Netz des Proxys |
| `deploy/config.env.php`, `deploy/env.example` | `config.php` im Image liest alle Einstellungen aus Umgebungsvariablen (`PB_…`); Vorlage für die `.env` |
| `deploy/hetzner-deploy.sh` | Einrichten, Ausliefern, Zurückrollen, Neustart, Status, Umzug von Version 1, per SSH vom eigenen Rechner aus |
| `deploy/hetzner.example.sh` | Vorlage für `deploy/hetzner.sh` (nicht im Repo): SSH-Ziel (Eintrag aus `~/.ssh/config` oder `user@host`), Verzeichnis auf dem VPS, auszuliefernder Stand `DEPLOY_REF` (Standard `origin/main`; ist das Git-Remote vom eigenen Rechner aus nicht erreichbar, `main` für den lokalen Stand). Enthält keine Passwörter, die Anmeldung läuft über den SSH-Schlüssel |

Auf dem VPS entsteht unter `VPS_DIR` (Standard `/root/planbar`):

```
app/        Code des aktuellen Stands (wird bei jedem Deploy ersetzt), app/REVISION = Commit
app.old/    vorheriger Stand für „rollback“
.env        Einstellungen und Zugangsdaten (PB_…, chmod 600), gehört dem Server, wird nie überschrieben;
            optional PROXY_NETWORK=<Docker-Netz des nginx Proxy Manager>, Standard „proxy“
backups/    SQLite-Sicherungen vor jedem Deploy (die letzten 14)
```

Erstes Einrichten (vom eigenen Rechner mit SSH-Schlüssel für den VPS und einem Checkout dieses Repos):

1. `cp deploy/hetzner.example.sh deploy/hetzner.sh` und SSH-Ziel und Verzeichnis prüfen.
2. `deploy/hetzner-deploy.sh setup`: legt das Verzeichnis an, prüft das Proxy-Netz und lädt `deploy/env.example` als `.env` hoch. `PB_SECRET_KEY` wird dabei auf dem VPS erzeugt.
3. Auf dem VPS die `.env` ausfüllen (Bedeutung der Werte siehe *Konfiguration*). Dabei gilt:
   - Werte mit `$` oder Leerzeichen in 'einfache Anführungszeichen' setzen, sonst ersetzt Docker Compose die `$`-Teile. Das betrifft vor allem den Passwort-Hash.
   - **Mail nur per SMTP.** Im Container gibt es kein `mail()`, also `PB_SMTP_HOST`, `PB_SMTP_USER` und `PB_SMTP_PASSWORD` eintragen und `PB_MAIL_TEST_MODE=false` setzen.
   - `PB_BASE_URL` ist die öffentliche Adresse, z. B. `https://termine.example.de`.
   - Das Admin-Passwort nach dem ersten Deploy vom eigenen Rechner aus setzen: `deploy/hetzner-deploy.sh admin-password` fragt es zweimal verdeckt ab, schreibt den Hash in die `.env`, startet den Container neu und prüft, ob das Passwort passt.
   - Nach jeder Änderung an der `.env`: `deploy/hetzner-deploy.sh restart`.
4. `deploy/hetzner-deploy.sh` liefert `origin/main` aus. Davor fragt es nach, danach wartet es, bis der Container gesund ist.
5. Im nginx Proxy Manager einen Proxy Host anlegen: Domain z. B. `termine.example.de`, Ziel `http://planbar:80` und SSL mit Let's Encrypt („Force SSL“). Der Proxy Manager setzt `X-Forwarded-For` und `X-Forwarded-Proto` selbst.
6. `https://termine.example.de/admin/` öffnen und weiter wie oben ab Schritt 5 (Einstellungen, Testmail, Mitarbeiter).

Im Betrieb:

```sh
deploy/hetzner-deploy.sh                 # neuen Stand ausliefern (sichert vorher die Datenbank)
deploy/hetzner-deploy.sh rollback        # vorherigen Stand wiederherstellen (Datenbank bleibt, wie sie ist)
deploy/hetzner-deploy.sh restart         # Container neu erstellen, z. B. nach Änderungen an der .env
deploy/hetzner-deploy.sh admin-password  # Admin-Passwort neu setzen (inkl. Neustart und Prüfung)
deploy/hetzner-deploy.sh status          # Revision, Container-Status, letzte Sicherungen
# auf dem VPS:
docker logs -f planbar                                  # Apache-/PHP-Log
docker logs planbar-worker                              # Hintergrundlauf (Fehler stehen auch in var/error.log)
docker exec planbar cat var/error.log                   # Fehlerprotokoll der Anwendung
docker exec planbar php bin/backup.php /tmp/b.sqlite    # Sicherung von Hand
```

Datenbank-Migrationen laufen beim ersten Seitenaufruf nach dem Deploy automatisch.

**Update auf 2.2 (Kalender im Profil, Felder per Ziehen sortieren):** Die Datenbank wird auf Schema 9 gehoben. Dabei wandert je Mitarbeiter der Kalender seiner zuletzt angelegten aktiven Aktion ins Profil. Aktionen mit genau diesem Kalender nutzen danach das Profil, Aktionen mit abweichendem Kalender behalten ihn als „eigenen Kalender“, Aktionen ohne Kalender bleiben ohne. Die CSS-Klassen und -Variablen der Seiten heißen jetzt englisch (z. B. `.card` statt `.karte`, `--accent` statt `--akzent`). Eigenes CSS in gespeicherten Vorlagen wird automatisch übersetzt, CSS außerhalb von PlanBar muss von Hand angepasst werden. Für Kunden ändert sich nichts.

**Update auf 2.1 (Online-Zahlung):** `deploy/hetzner-deploy.sh` wie gewohnt. Dabei kommt der Container `planbar-worker` dazu, die Datenbank wird auf Schema 7 gehoben. Ohne Stripe-Schlüssel ändert sich für Besucher nichts. Danach die Schritte unter *Online-Zahlung und Rechnung* in der Nutzerverwaltung.

**Umzug eines Servers von Version 1** (Container `terminbuchung`, Ordner `/root/terminbuchung`):

1. In `deploy/hetzner.sh` `VPS_DIR="/root/planbar"` eintragen (früher `VPS_ZIEL`).
2. `deploy/hetzner-deploy.sh migrate-v1`: sichert die Datenbank, stoppt den alten Container, kopiert das Volume `terminbuchung-daten` nach `planbar-data` und übersetzt die `.env` nach `/root/planbar/.env`.
3. `deploy/hetzner-deploy.sh`: liefert PlanBar aus; die Datenbank wird beim Start migriert.
4. Im nginx Proxy Manager das Ziel des Proxy Hosts von `terminbuchung` auf `planbar` (Port 80) ändern.

Alter Ordner, Container und Volume bleiben unverändert. Zurück geht es mit `docker start terminbuchung` und dem alten Ziel im Proxy Manager.

## Entwicklung

- Aufbau, Datenmodell, Abläufe und die Gründe hinter einzelnen Lösungen: [docs/entwicklung.md](docs/entwicklung.md). Im Code stehen keine erklärenden Kommentare, Bezeichner sind englisch.
- Tests: `php tests/run.php` (die Datenbank-Szenarien brauchen `pdo_sqlite`).
- Lokal starten: `php -S localhost:8000 -t public` (braucht `pdo_sqlite`) oder `docker compose up -d --build`.

## Lizenz

- PlanBar: [GNU Affero General Public License v3.0](LICENSE) (AGPL-3.0). Wer die Software verändert und als Webdienst für andere betreibt, muss den geänderten Quellcode den Nutzern zugänglich machen.
- Schriften unter `public/assets/fonts/`: SIL Open Font License 1.1 (Montserrat, Open Sans, Hanken Grotesk, Mulish), Lizenztexte `OFL-*.txt` daneben.
