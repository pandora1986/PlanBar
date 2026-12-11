# PlanBar

PlanBar ist eine Online-Terminbuchung für Kunden mit Nextcloud-Kalender (eigene Nextcloud oder gehostet, z. B. Hetzner Storage Share). Eine schlanke, selbst gehostete Alternative zu kommerziellen Terminbuchungsdiensten: PHP + SQLite, ohne Composer, ohne externe Datenbank, ohne Cookies im öffentlichen Teil.

Kunden buchen über eine öffentliche Seite. Der Termin landet per CalDAV direkt im Nextcloud-Kalender des zuständigen Mitarbeiters, und vorhandene Kalendereinträge blockieren die Zeit.

Drei Bereiche:

| Bereich | Adresse | Wer | Zweck |
|---|---|---|---|
| Buchungsseiten | `/<adresse>` | Kunden | Termin buchen, absagen |
| Terminplaner | `/planer/` | Mitarbeiter (eigenes Konto) | Eigene Aktionen, Zeitfenster, Pflichtfelder, Buchungen, Profil mit Nextcloud-Zugang |
| Nutzerverwaltung | `/admin/` | Administrator (Zugang aus `.env` bzw. `config.php`) | Mitarbeiter anlegen, sperren, Passwort zurücksetzen, löschen; Design-Vorlagen für die Buchungsseiten; globale Einstellungen. Keine Terminplaner-Funktionen. |

Terminplaner und Nutzerverwaltung lassen sich über die Nextcloud-App „Externe Seiten“ in Nextcloud einbinden.

## Funktionen

- **Aktionen**: beliebig viele Buchungsseiten, jede mit eigenem Link (`https://termine.example.de/<adresse>`).
- **Zeitfenster pro Aktion**: Datum von/bis, Uhrzeit von/bis und Wochentage, z. B. „17.–19.01., jeweils 08:00–17:00 Uhr“. Mehrere Fenster sind möglich, etwa für eine Mittagspause. Dazu kommen Termindauer, Taktung, Puffer, Mindestvorlauf und Plätze je Termin.
- **Pflichtfelder**: frei definierbare Felder (Text, Telefon, E-Mail, Zahl, Datum, Auswahlliste, Optionen, Mehrfachauswahl, Bestätigungs-Häkchen, Hinweistext). Jedes Feld ist optional oder Pflicht und wird wahlweise **vor** der Terminauswahl auf einer eigenen Fragen-Seite abgefragt oder danach. Name und E-Mail sind immer Pflicht.
- **Ablauf**: Fragen → Termin → Ihre Daten → Prüfen → Bestätigung.
- **Nextcloud-Kalender**:
  - Belegte Zeiten werden live per CalDAV gelesen, Serientermine eingeschlossen.
  - Gebuchte Termine werden eingetragen und bei einer Absage wieder entfernt.
  - Weitere Kalender können zusätzlich Zeiten blockieren.
- **E-Mails**:
  - Bestätigung an den Kunden mit `.ics`-Anhang und Absage-Link.
  - Benachrichtigung ohne `.ics` bei neuen Buchungen und bei Absagen: immer an den Mitarbeiter, dem die Aktion gehört (E-Mail seines Kontos), dazu an optionale weitere Empfänger der Aktion.
- **Mitarbeiter arbeiten unabhängig**: Jeder sieht im Terminplaner nur seine eigenen Aktionen und Buchungen.
  - Buchungsliste mit Filter, Absage (wahlweise mit Info an den Kunden) und CSV-Export.
  - Vorschau der freien Termine und Verbindungstest zum Kalender.
  - Profil: Name, E-Mail, Passwort und eigener Nextcloud-Zugang (Benutzer + App-Passwort). Das App-Passwort wird mit AES-256-GCM verschlüsselt gespeichert, der Schlüssel liegt in `.env` bzw. `config.php`.
  - **Anmeldung mit der E-Mail-Adresse**: Der Anmeldename der Mitarbeiter ist ihre E-Mail-Adresse (Groß-/Kleinschreibung egal). Ändern kann sie nur die Verwaltung. Ältere Konten ohne E-Mail-Adresse melden sich mit dem bisherigen Benutzernamen an, bis die Verwaltung eine E-Mail-Adresse einträgt.
- **Nutzerverwaltung**:
  - Mitarbeiter anlegen (vorläufiges Passwort, beim ersten Anmelden muss ein eigenes gesetzt werden), sperren, Passwort zurücksetzen, Nextcloud-Zugang entfernen.
  - Löschen nur mit Übertragung der Aktionen an einen anderen Mitarbeiter.
  - Globale Einstellungen: Firmenname, Logo, Farbe, Kontakthinweis, Fußzeile, Impressum, Datenschutz, Systemstatus, Testmail, Mail-Protokoll. Vorgaben dafür lassen sich auch per Umgebungsvariable setzen (siehe *Konfiguration*).
- **Design-Vorlagen** für die Buchungsseiten:
  - Der Administrator legt unter *Vorlagen* beliebig viele Vorlagen an: Haupt- und Zweitfarbe, Text-, Überschriften- und Hintergrundfarben, Schrift (System, Montserrat + Open Sans, Hanken Grotesk, Georgia), Eckenrundung, Kopfbereich (schlicht oder farbiger Balken), Knöpfe in Großbuchstaben, Zierleiste, eigenes Logo und eigener Name im Kopf, dazu optional eigenes CSS.
  - Vorschau mit Beispielinhalt direkt aus der Bearbeitung, Duplizieren, Löschen (betroffene Aktionen fallen auf das Standard-Aussehen zurück).
  - Mitarbeiter wählen im Terminplaner je Aktion unter *Design der Buchungsseite* eine Vorlage. Ohne Vorlage gelten Farbe und Logo aus den globalen Einstellungen. Die Vorlage gilt auch für die Absageseite.
  - Mitgeliefert werden zwei Beispiel-Vorlagen als Ausgangspunkt für eigene Hausfarben: **Beispiel: Modern** (Montserrat, Kopfbalken, Zierleiste) und **Beispiel: Sachlich** (Hanken Grotesk, eckige Formen). Sie werden nur angelegt, wenn noch keine Vorlage existiert, und lassen sich frei ändern oder löschen.
  - Die Schriften liegen unter `public/assets/fonts/` und werden vom eigenen Server geladen (keine Google-Fonts-Anfragen). Lizenz: SIL Open Font License 1.1, die Lizenztexte liegen daneben.
- **Schutz vor Doppelbuchung**: Kurz vor dem Speichern wird unter einer Datenbanksperre noch einmal gegen Kalender und Datenbank geprüft. Eine Buchung sperrt die Zeit auch in den anderen Aktionen derselben Person (abschaltbar mit `andere_aktionen_sperren` bzw. `TB_ANDERE_AKTIONEN_SPERREN`).
- **Ohne Cookies** im öffentlichen Teil: Der Zustand steckt in den Formularfeldern. Die Seite funktioniert deshalb auch eingebettet (iframe).

## Aufbau

```
config.example.php   Vorlage für config.php (Webhosting; Zugangsdaten, nie im Repo)
docker-compose.yml   Schnellstart mit Docker (Port 8080)
public/              Webroot: index.php (Buchung), storno.php, planer/, admin/, assets/
src/                 Code (Db, CalDav, Ical, Slots, Felder, Mailer, Buchung, Nutzer, Auth, Vorlagen, Ansicht)
bin/                 admin-hash.php (Passwort-Hash), demo.php (Beispiel-Aktion), backup.php (SQLite-Sicherung)
deploy/              Docker-Image, .env-Vorlage, Compose-Datei und Deploy-Skript für einen VPS hinter Reverse Proxy
tests/run.php        Unit-Tests ohne Abhängigkeiten
var/                 entsteht zur Laufzeit: termine.sqlite, fehler.log, mails/ (Testmodus, nur lokal und in Tests)
```

Voraussetzungen: PHP ≥ 8.1 mit `pdo_sqlite`, `curl`, `openssl`, `mbstring`, `dom` und `iconv`. Composer und eine Datenbank werden nicht gebraucht.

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
| **Terminplaner** `/planer/` | je Mitarbeiter: Aktionen, Zeitfenster, Felder, Kalender, Benachrichtigungen, Nextcloud-Zugang |

Die Umgebungsvariablen im Docker-Image:

| Variable | Standard | Bedeutung |
|---|---|---|
| `TB_BASIS_URL` | – | **Pflicht**, sobald die Anwendung unter einem eigenen Namen erreichbar ist. Öffentliche Adresse ohne `/` am Ende, z. B. `https://termine.example.de` |
| `TB_VERTRAUTE_HOSTS` | `localhost, 127.0.0.1, [::1]` | Nur bei leerer `TB_BASIS_URL`: angenommene Hostnamen (`config.php`: `vertraute_hosts`). Andere Aufrufe beantwortet PlanBar mit HTTP 503 |
| `TB_ZEITZONE` | `Europe/Berlin` | Zeitzone für Termine und Container |
| `TB_ANDERE_AKTIONEN_SPERREN` | `true` | Eine Buchung sperrt die Zeit auch in allen anderen Aktionen derselben Person. `false` = Aktionen laufen parallel, dann sperrt nur der Kalender (`config.php`: `andere_aktionen_sperren`) |
| `TB_ADMIN_BENUTZER` | `admin` | Anmeldename der Nutzerverwaltung |
| `TB_ADMIN_PASSWORT_HASH` | – | Hash aus `php bin/admin-hash.php`, in 'einfachen Anführungszeichen' |
| `TB_SCHLUESSEL` | – | **Pflicht.** `openssl rand -base64 32`, danach nie mehr ändern |
| `TB_MAIL_TESTMODUS` | `true` | `true` = Mails nur unter `var/mails/` ablegen (Mail-Protokoll in der Nutzerverwaltung) |
| `TB_MAIL_ABSENDER`, `TB_MAIL_ABSENDER_NAME` | `termine@example.invalid`, `Terminbuchung` | Absender; der Name wird durch den Firmennamen ersetzt, sobald einer gesetzt ist |
| `TB_SMTP_HOST`, `TB_SMTP_PORT`, `TB_SMTP_SICHERHEIT`, `TB_SMTP_BENUTZER`, `TB_SMTP_PASSWORT` | –, `587`, `tls` | SMTP-Versand (`tls` = STARTTLS, `ssl`, `keine`). Im Container nötig, dort gibt es kein `mail()` |
| `TB_EINBETTEN_ERLAUBT` | – | Optional, normalerweise leer: zusätzliche Adressen (durch Komma getrennt), unter denen Terminplaner und Nutzerverwaltung eingebettet werden dürfen. Üblich ist die Einstellung in der Nutzerverwaltung |
| `TB_CALDAV_BENUTZER`, `TB_CALDAV_PASSWORT` | – | Optional: zentraler Nextcloud-Zugang für Mitarbeiter ohne eigenen |
| `TB_FIRMA`, `TB_LOGO_URL`, `TB_FARBE`, `TB_KONTAKT_HINWEIS`, `TB_FUSSZEILE`, `TB_IMPRESSUM_URL`, `TB_DATENSCHUTZ_URL`, `TB_UEBERSICHT` | – | Vorgaben für die Einstellungen der Nutzerverwaltung (Zeilenumbrüche als `\n`) |
| `TB_PORT` | `8080` | Nur `docker-compose.yml` in der Repo-Wurzel: Port auf dem Host |
| `PROXY_NETZ` | `proxy` | Nur `deploy/docker-compose.yml`: Docker-Netz des Reverse Proxy |

**Vorgaben und Nutzerverwaltung:** Ein in der Nutzerverwaltung gespeicherter Wert hat immer Vorrang. Bleibt ein Feld dort leer, gilt die Vorgabe aus der Umgebung bzw. `config.php`. Wer alles über die Oberfläche pflegen will, lässt `TB_FIRMA` usw. leer.

## Schnellstart mit Docker

```sh
git clone https://github.com/pandora1986/PlanBar.git planbar && cd planbar
cp deploy/env.example .env
sed -i "s|^TB_SCHLUESSEL=.*|TB_SCHLUESSEL=$(openssl rand -base64 32)|" .env
docker compose up -d --build
docker compose exec planbar php bin/admin-hash.php   # Ausgabe als TB_ADMIN_PASSWORT_HASH in die .env
docker compose up -d                                       # .env neu einlesen
```

Danach `http://localhost:8080/admin/` öffnen, unter *Einstellungen* Firmenname usw. eintragen und unter *Mitarbeiter* die Konten anlegen. Für den echten Betrieb einen Reverse Proxy mit HTTPS davorsetzen, `TB_BASIS_URL` setzen und den Mailversand einrichten (`TB_SMTP_…`, `TB_MAIL_TESTMODUS=false`). Die Datenbank liegt im Volume `daten`.

**Update einer bestehenden Installation:** Ist `TB_BASIS_URL` bzw. `basis_url` leer, vor dem Update eintragen. Sonst antwortet PlanBar unter dem eigenen Namen mit HTTP 503. Grund: Die Links in den Mails kamen sonst aus dem frei wählbaren `Host`-Header.

## Einrichtung

### 1. Nextcloud (Storage Share)

Jeder Mitarbeiter macht das mit seinem eigenen Nextcloud-Konto:

1. Optional einen eigenen Kalender für Online-Buchungen anlegen, z. B. „Termine Online“. Der normale Kalender geht auch.
2. *Persönliche Einstellungen → Sicherheit → Neues App-Passwort erstellen*, Name z. B. „Terminplaner“.
3. CalDAV-Adresse des Kalenders kopieren: Kalender-App → „…“ am Kalender → *Interne Adresse kopieren*. Das Format ist `https://<host>/remote.php/dav/calendars/<benutzer>/<kalender>/`.
4. Im Terminplaner unter *Profil* den Nextcloud-Benutzernamen und das App-Passwort eintragen und die Kalender-Adresse in der Aktion.

Optional: App **Externe Seiten** (External sites) installieren und `https://termine.example.de/planer/` für die Mitarbeiter eintragen, `https://termine.example.de/admin/` nur für die Verwaltung. Damit der Browser die Seiten im Rahmen anzeigt, in der Nutzerverwaltung unter *Einstellungen → Einbetten erlaubt für* die Adresse der Nextcloud eintragen, z. B. `https://cloud.example.de`.

### 2. Webhosting mit PHP (z. B. Hetzner-Webhosting)

1. Ordner hochladen, z. B. nach `termine/`: `public/`, `src/`, `bin/` und `config.example.php`.
2. Die Domain bzw. Subdomain auf `termine/public` als Dokumentenverzeichnis zeigen lassen. `src/`, `var/` und `config.php` liegen dann außerhalb des Webroots.
3. `config.example.php` nach `config.php` kopieren und ausfüllen:
   - `basis_url`
   - `schluessel`: einmal erzeugen mit `php -r 'echo base64_encode(random_bytes(32)), PHP_EOL;'` und **nie mehr ändern**, sonst müssen alle Mitarbeiter ihr App-Passwort neu eintragen
   - `mail` (Absender, `testmodus => false`)
   - `admin.passwort_hash`: mit `php bin/admin-hash.php` erzeugen
   - optional `vorgaben` (Firmenname, Logo, Farbe …), sonst alles in der Nutzerverwaltung
4. Das PHP muss `termine/var/` beschreiben können. Der Ordner wird beim ersten Aufruf angelegt.
5. `https://termine.example.de/admin/` öffnen und unter *Einstellungen* Firmenname, Kontakthinweis und Datenschutz-Link eintragen. Danach *Testmail senden*.
6. Unter *Mitarbeiter* die Konten anlegen. Die angezeigten Zugangsdaten (Adresse, E-Mail-Adresse als Anmeldename, vorläufiges Passwort) an die Mitarbeiter weitergeben.
7. Die Mitarbeiter melden sich unter `/planer/` an, setzen ein eigenes Passwort, hinterlegen im Profil ihren Nextcloud-Zugang und legen ihre erste Aktion an.

Zugangsdaten gehören nur in `config.php` bzw. `.env`, nie ins Repo (beide stehen in `.gitignore`).

### Hinweise

- **Terminplaner/Nutzerverwaltung im iframe**: Die Sitzung nutzt bei HTTPS das Cookie-Attribut `SameSite=None`. Browser, die Cookies von Drittseiten grundsätzlich sperren (Safari, Firefox im strengen Modus), lassen die Anmeldung in „Externe Seiten“ trotzdem scheitern. Dann die Seite in einem neuen Tab öffnen. Am wenigsten Probleme gibt es mit einer Subdomain derselben Domain wie Nextcloud.
- **Termine in Nextcloud verschieben oder löschen**: Bei Einzelterminen (1 Platz) zählt die Kalenderbelegung. Wer einen gebuchten Termin in Nextcloud verschiebt, blockiert die neue Zeit. Die alte Zeit bleibt aber gesperrt, solange die Buchung im Admin-Bereich nicht abgesagt ist. Absagen deshalb über den Admin-Bereich machen, damit auch der Kunde informiert wird.
- **Mitarbeiter löschen**: Seine Aktionen samt Buchungen gehen an einen anderen Mitarbeiter. Neue Kalendereinträge laufen dann über dessen Nextcloud-Zugang, die Kalender-Adressen der Aktionen also ggf. anpassen. Wer nur vorübergehend nicht arbeitet, wird besser gesperrt.
- **Bestehende Aktionen ohne Mitarbeiter** (aus der Zeit vor der Nutzerverwaltung) zeigt die Nutzerverwaltung an und ordnet sie einem Mitarbeiter zu.
- **Mehrere Plätze je Termin**: Dann zählen die Buchungen in der Datenbank. Die eigenen Kalendereinträge der Aktion blockieren in diesem Fall nicht.

### Alternative: Docker-Container auf einem VPS hinter Reverse Proxy

Statt Webhosting läuft die Anwendung als einzelner Container (PHP 8.3 + Apache) hinter einem Reverse Proxy, hier am Beispiel nginx Proxy Manager. Das Deploy-Skript heißt aus historischen Gründen `hetzner-deploy.sh`, funktioniert aber mit jedem Server mit SSH und Docker. Der Container öffnet keinen Port nach außen. Die Dateien liegen unter `deploy/`:

| Datei | Zweck |
|---|---|
| `deploy/Dockerfile` | Image auf Basis von `php:8.3-apache`, Webroot `public/`, nur `var/` beschreibbar |
| `deploy/apache.conf`, `deploy/php.ini` | Apache mit echter Besucher-IP aus dem Proxy (`mod_remoteip`), PHP-Produktionseinstellungen |
| `deploy/docker-compose.yml` | Service `terminbuchung`, Volume `terminbuchung-daten` (SQLite, Log), Einstellungen per `env_file` aus `.env`, Netz des Proxys |
| `deploy/config.env.php`, `deploy/env.example` | `config.php` im Image liest alle Einstellungen aus Umgebungsvariablen (`TB_…`); Vorlage für die `.env` |
| `deploy/hetzner-deploy.sh` | Einrichten, Ausliefern, Zurückrollen, Neustart, Status, per SSH vom eigenen Rechner aus |
| `deploy/hetzner.example.sh` | Vorlage für `deploy/hetzner.sh` (SSH-Ziel, Verzeichnis, Stand). Enthält keine Passwörter |

Auf dem VPS entsteht unter `VPS_ZIEL` (Standard `/root/terminbuchung`):

```
app/        Code des aktuellen Stands (wird bei jedem Deploy ersetzt), app/REVISION = Commit
app.alt/    vorheriger Stand für „zurueck“
.env        Einstellungen und Zugangsdaten (TB_…, chmod 600), gehört dem Server, wird nie überschrieben;
            optional PROXY_NETZ=<Docker-Netz des nginx Proxy Manager>, Standard „proxy“
backups/    SQLite-Sicherungen vor jedem Deploy (die letzten 14)
```

Erstes Einrichten (vom eigenen Rechner mit SSH-Schlüssel für den VPS und einem Checkout dieses Repos):

1. `cp deploy/hetzner.example.sh deploy/hetzner.sh` und SSH-Ziel und Verzeichnis prüfen.
2. `deploy/hetzner-deploy.sh einrichten`: legt das Verzeichnis an, prüft das Proxy-Netz und lädt `deploy/env.example` als `.env` hoch. `TB_SCHLUESSEL` wird dabei auf dem VPS erzeugt.
3. Auf dem VPS die `.env` ausfüllen (Bedeutung der Werte siehe *Konfiguration*). Dabei gilt:
   - Werte mit `$` oder Leerzeichen in 'einfache Anführungszeichen' setzen, sonst ersetzt Docker Compose die `$`-Teile. Das betrifft vor allem den Passwort-Hash.
   - **Mail nur per SMTP.** Im Container gibt es kein `mail()`, also `TB_SMTP_HOST`, `TB_SMTP_BENUTZER` und `TB_SMTP_PASSWORT` eintragen und `TB_MAIL_TESTMODUS=false` setzen.
   - `TB_BASIS_URL` ist die öffentliche Adresse, z. B. `https://termine.example.de`.
   - Das Admin-Passwort nach dem ersten Deploy vom eigenen Rechner aus setzen: `deploy/hetzner-deploy.sh admin-passwort` fragt es zweimal verdeckt ab, schreibt den Hash in die `.env`, startet den Container neu und prüft, ob das Passwort passt.
   - Nach jeder Änderung an der `.env`: `deploy/hetzner-deploy.sh neustart`.
4. `deploy/hetzner-deploy.sh` liefert `origin/main` aus. Davor fragt es nach, danach wartet es, bis der Container gesund ist.
5. Im nginx Proxy Manager einen Proxy Host anlegen: Domain z. B. `termine.example.de`, Ziel `http://terminbuchung:80` und SSL mit Let's Encrypt („Force SSL“). Der Proxy Manager setzt `X-Forwarded-For` und `X-Forwarded-Proto` selbst.
6. `https://termine.example.de/admin/` öffnen und weiter wie oben ab Schritt 5 (Einstellungen, Testmail, Mitarbeiter).

Im Betrieb:

```sh
deploy/hetzner-deploy.sh            # neuen Stand ausliefern (sichert vorher die Datenbank)
deploy/hetzner-deploy.sh zurueck    # vorherigen Stand wiederherstellen (Datenbank bleibt, wie sie ist)
deploy/hetzner-deploy.sh neustart   # Container neu erstellen, z. B. nach Änderungen an der .env
deploy/hetzner-deploy.sh admin-passwort  # Admin-Passwort neu setzen (inkl. Neustart und Prüfung)
deploy/hetzner-deploy.sh status     # Revision, Container-Status, letzte Sicherungen
# auf dem VPS:
docker logs -f terminbuchung                                  # Apache-/PHP-Log
docker exec terminbuchung cat var/fehler.log                  # Fehlerprotokoll der Anwendung
docker exec terminbuchung php bin/backup.php /tmp/b.sqlite    # Sicherung von Hand
```

Datenbank-Migrationen laufen beim ersten Seitenaufruf nach dem Deploy automatisch.

## Entwicklung

- Unit-Tests: `php tests/run.php` (ohne Abhängigkeiten).
- Lokal starten: `php -S localhost:8000 -t public` (braucht `pdo_sqlite`) oder `docker compose up -d --build`.

## Lizenz

- PlanBar: [GNU Affero General Public License v3.0](LICENSE) (AGPL-3.0). Wer die Software verändert und als Webdienst für andere betreibt, muss den geänderten Quellcode den Nutzern zugänglich machen.
- Schriften unter `public/assets/fonts/`: SIL Open Font License 1.1 (Montserrat, Open Sans, Hanken Grotesk), Lizenztexte `OFL-*.txt` daneben.
