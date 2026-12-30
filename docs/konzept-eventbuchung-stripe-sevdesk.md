# Konzept: Bezahlte Veranstaltungen mit Stripe und Rechnung aus sevDesk

Stand: 30.12.2026 · Status: **umgesetzt in PlanBar 2.1** (Bedienung und Einrichtung: README, Abschnitt *Online-Zahlung und Rechnung*) · Grundlage: PlanBar 2 mit Veranstaltungen (Schema-Version 6)

## Ziel

Ein Interessent meldet sich über die Webseite zu einer kostenpflichtigen Veranstaltung an und bezahlt direkt per Stripe. Danach bekommt er automatisch eine Rechnung aus dem sevDesk-Konto des Betreibers, die dort schon als bezahlt verbucht ist. Kostenlose Veranstaltungen und Termine laufen weiter wie bisher.

Das Ganze ist ein **Zusatzmodul**: Ohne Stripe-Schlüssel bleibt PlanBar genau wie heute. Der sevDesk-Teil lässt sich zusätzlich abschalten. Dann gibt es Zahlung ohne automatische Rechnung.

**Entscheidungen (30.12.2026):**
- **Nur online bezahlen.** Ist das Modul aktiv, gilt für jede Veranstaltung mit Preis: Anmeldung nur mit Zahlung, keine Zahlung vor Ort.
- **Zahlarten:** alle, die im Stripe-Dashboard aktiviert sind. PlanBar gibt keine Liste vor (`payment_method_types` bleibt weg), Stripe zeigt je Kunde die passenden an.
- **Rechnung** direkt nach erfolgter Zahlung, per Mail aus sevDesk.
- **Storno:** kostenfrei bis zum Vortag (23:59 Uhr), online über den Link in der Bestätigungsmail, mit voller Erstattung. Danach ist keine kostenfreie Absage mehr möglich, der Link zeigt dann die abgelaufene Frist. Die Frist „bis zum Vortag“ gibt es schon unabhängig vom Modul.
- Dadurch gehört die **Erstattung mit Stornorechnung** (bisher Stufe 2) zur ersten Ausbaustufe.

## Ergebnis in Kürze

Das geht mit der vorhandenen API von Stripe und sevDesk. Einen fertigen Baustein dafür gibt es nicht, PlanBar verbindet die beiden Dienste selbst:

- **Stripe Checkout** übernimmt die Zahlung. PlanBar legt je Anmeldung eine Checkout-Sitzung an und leitet den Kunden dorthin weiter. Ein **Webhook** und ein Abgleich im Hintergrund melden PlanBar zuverlässig, dass bezahlt wurde.
- **sevDesk** erstellt die Rechnung über die REST-API: Kontakt anlegen, Rechnung als Entwurf speichern, per E-Mail versenden, als bezahlt verbuchen. Die Aufrufe zum Anlegen von Kontakt und Rechnungsentwurf sind in einem anderen Projekt schon gegen ein echtes Konto erprobt (siehe Abschnitt 3).
- Beides geht ohne Bibliotheken, mit reinem HTTP über `curl` und `hash_hmac`. Das passt zu PlanBar (kein Composer).

Geschätzter Aufwand: etwa 6 Tage für Zahlung, Rechnung, Erstattung mit Stornorechnung, Tests und Staging.

Verworfen:

| Alternative | Warum nicht |
|---|---|
| Rechnung von Stripe (`invoice_creation` in Checkout) | Rechnungen kämen aus Stripe mit eigenem Nummernkreis statt aus sevDesk, und die Funktion kostet extra. |
| sevDesk-Erweiterung „Stripe by MiracleSync“ (ab 11 €/Monat) | Sie importiert Stripe-Zahlungen, Gebühren und *Stripe*-Rechnungen nach sevDesk, erstellt aber keine sevDesk-Rechnung je Anmeldung. Für den Abgleich der Auszahlungen vielleicht nützlich (Abschnitt 7). |
| Stripe Payment Links (ein fester Link je Veranstaltung) | Keine Zuordnung zur einzelnen Anmeldung, keine Platzreservierung, kein Ablauf. Bei begrenzten Plätzen ungeeignet. |

## 1. Ablauf

```
Webseite ──„Jetzt anmelden“──▶ Anmeldeseite (Personen, Rechnungsangaben, Prüfen)
                                    │ 1. Buchung status = 'pending_payment', Plätze reserviert
                                    │ 2. Checkout-Sitzung bei Stripe (30 Min. gültig)
                                    ▼
                               Stripe-Zahlseite ──bezahlt──▶ PlanBar „Danke“ (fragt Stripe selbst ab)
                                    │
                                    │ 3. Webhook checkout.session.completed (signiert)
                                    ▼
                          PlanBar: status = 'confirmed', Bestätigungsmails wie heute
                                    │ 4. Rechnungsauftrag
                                    ▼
                          Hintergrundlauf: sevDesk Kontakt → Rechnung → versenden → als bezahlt buchen
```

1. **Anmeldung:** wie heute auf der Anmeldeseite der Veranstaltung (`src/event_page.php`). Ist `events.price_cents > 0` und das Modul aktiv, kommen im Schritt „Ihre Daten“ die Rechnungsangaben dazu: optional Firma und USt-IdNr., Anschrift. Name und E-Mail gibt es schon. PlanBar erfasst diese Angaben selbst, nicht Stripe. So liegen sie an einer Stelle und gehen unverändert auf die Rechnung. Der Knopf heißt dann „Weiter zur Zahlung“ statt „Verbindlich anmelden“.
2. **Reservierung:** `Event::register()` legt die Buchung unter der vorhandenen Datenbanksperre (`BEGIN IMMEDIATE`) mit `status = 'pending_payment'` an, nicht mit `'confirmed'`. Damit nicht überbucht wird, während jemand bezahlt, zählen offene Zahlungen als belegte Plätze. Betroffen sind alle Stellen, die heute nur `status = 'confirmed'` zählen: `Event::taken()`, `Event::publicList()` und die Teilnehmerliste im Terminplaner. Am besten über eine gemeinsame Konstante, z. B. `Event::SEAT_STATUSES = ['confirmed', 'pending_payment']`. Bestätigungsmails gehen erst nach der Zahlung raus.
3. **Checkout-Sitzung** (`POST https://api.stripe.com/v1/checkout/sessions`, formularkodiert):
   - `mode=payment`
   - eine Position mit `price_data` (EUR, Bruttopreis je Person, Name „Teilnahme <Titel> am <Datum>“) und `quantity` = Personenzahl
   - `customer_email`
   - `client_reference_id` = Buchungs-ID
   - `metadata[booking]` und `metadata[event_type]`
   - `expires_at` = jetzt + 30 Minuten (das Minimum bei Stripe)
   - `success_url=<base_url>/<adresse>?paid={CHECKOUT_SESSION_ID}` und `cancel_url` zurück zur Anmeldeseite

   PlanBar speichert die Sitzungs-ID und leitet mit `303` auf `session.url` weiter. Schlägt das Anlegen fehl, wird die Buchung sofort wieder freigegeben, und die Seite zeigt eine verständliche Meldung.
4. **Zahlung bei Stripe.** Aktiviert sind Karte, Apple Pay, Google Pay, Link, PayPal, Klarna, Amazon Pay, Billie, BLIK und TWINT. Stripe zeigt davon nur, was zu Betrag, Währung und Kunde passt:
   - **BLIK** gibt es nur in Złoty und **TWINT** nur in Franken. Bei Preisen in Euro erscheinen beide nicht.
   - **Billie** (Kauf auf Rechnung für Firmen) erscheint nur für Geschäftskunden mit Firmenangabe.

   Meldet eine Zahlart „bezahlt“ erst später, bleibt die Sitzung bei `payment_status=unpaid`. Dann gilt die Buchung als reserviert, bis `checkout.session.async_payment_succeeded` bzw. `…_failed` kommt. Welche der aktivierten Zahlarten das betrifft, wird an einer Testsitzung geprüft (Abschnitt 9). Solange eine solche Zahlung offen ist, bleibt der Platz belegt, auch über die 30 Minuten hinaus.
5. **Webhook** `POST /api/stripe-webhook.php`:
   - Signatur prüfen: Kopfzeile `Stripe-Signature` (`t=…,v1=…`), HMAC-SHA256 über `t + "." + roher Body` mit dem `whsec_`-Geheimnis, höchstens 5 Minuten Abweichung, Vergleich mit `hash_equals`.
   - `checkout.session.completed` mit `payment_status=paid`: Buchung von `pending_payment` auf `confirmed` setzen, `Booking::sendMails($booking, $eventType, 'new')` wie bei kostenlosen Veranstaltungen, Rechnungsauftrag anlegen.
   - `checkout.session.expired`: Buchung auf `expired` setzen, die Plätze werden frei.
   - **Idempotent:** Stripe liefert Ereignisse bis zu drei Tage lang erneut und ohne feste Reihenfolge. Jede Sitzung wird genau einmal verarbeitet: Statuswechsel nur von `pending_payment` aus, unter der Datenbanksperre, dazu die Ereignis-IDs in einer eigenen Tabelle. Die Antwort `200` kommt sofort, sevDesk läuft getrennt.
6. **Danke-Seite:** Sie fragt die Sitzung selbst bei Stripe ab (`GET /v1/checkout/sessions/{id}`) und verbucht die Zahlung, falls der Webhook noch nicht da war. Das empfiehlt Stripe, und so funktioniert die Zahlung auch dort, wo Stripe keinen Webhook zustellen kann (Staging, siehe Abschnitt 8).
7. **Abgleich im Hintergrund:** Der Hintergrundlauf (Abschnitt 2) fragt Buchungen, die länger als 35 Minuten auf `pending_payment` stehen, bei Stripe ab. Er verbucht sie oder lässt sie ablaufen. So bleibt kein Platz hängen, wenn ein Webhook verloren geht.

## 2. Rechnung aus sevDesk

Die Rechnung entsteht in einem **Hintergrundlauf** `bin/worker.php`, nicht im Webhook. sevDesk ist langsamer und hat ein unveröffentlichtes Rate-Limit, Stripe will aber schnell eine Antwort.

- **Docker:** Das Image hat keinen Cron. `deploy/docker-compose.yml` bekommt einen zweiten Dienst `worker` mit demselben Image und demselben Volume. Er ruft in einer Schleife einmal pro Minute `php bin/worker.php` auf.
- **Webhosting:** ein Cronjob im Minutentakt.

Je bestätigter, bezahlter Buchung ohne fertige Rechnung:

1. **Kontakt** suchen bzw. anlegen:
   - Suche über die E-Mail.
   - Neu: `POST /Contact`, Kategorie Kunde (3), als Person (`surename`/`familyname`) oder Firma (`name`).
   - Anschrift über `POST /ContactAddress` (Kategorie Rechnungsanschrift), E-Mail über `POST /CommunicationWay`.
2. **Rechnungsentwurf** `POST /Invoice/Factory/saveInvoice`:
   - Position „Teilnahme <Titel>, <Datum>“, Menge = Personen, Bruttopreis (`showNet=0`), Steuersatz aus der Konfiguration
   - `taxRule` = 1, `contactPerson` aus `GET /SevUser`, `paymentMethod` = Zahlungsart „Stripe/Online-Zahlung“ des Kontos
   - Anschriftsblock `address`, Anschrift am Kontakt mit der Kategorie **Rechnungsanschrift**. Die ID ist je Konto nachzuschlagen (`GET /Category?objectType=ContactAddress`), nicht fest einzutragen.
   - Leistungsdatum (`deliveryDate`) = Rechnungsdatum. Den Veranstaltungstag nennt der Positionstext („Teilnahme <Titel> am <Datum>“). Eine Rechnung vom Typ `RE` mit Leistungsdatum *nach* dem Rechnungsdatum lehnt sevDesk ab („Use invoiceType AR instead“). So vom Betreiber festgelegt (30.12.2026).
   - Fußtext „Bereits bezahlt per Stripe am <Datum>. Vielen Dank.“ als HTML (`<br>` für Zeilenumbrüche, einfache `\n` fallen im PDF weg). sevDesk setzt selbst den Platzhalter `[%PAYPAL%]` davor. Er wird nicht gedruckt (Fehler in sevDesk) und kann ignoriert werden.

   Die zurückgegebene Rechnungs-ID wird **sofort** gespeichert. So entsteht bei einem Abbruch keine zweite Rechnung.
3. **Versand** `POST /Invoice/{id}/sendViaEmail` mit `toEmail`, `subject`, `text`. Erst dabei vergibt sevDesk die Rechnungsnummer, und der Status wechselt von 100 auf 200 (`sendType` VM). Die Mail kommt mit dem sevDesk-Layout und PDF. Getestet am 30.12.2026.
4. **Als bezahlt buchen** `PUT /Invoice/{id}/bookAmount`:
   - `amount` = Bruttobetrag, `date` = Zahltag, `type` = `FULL_PAYMENT`
   - `checkAccount` = Verrechnungskonto „Stripe“

   Das Verrechnungskonto „Stripe“ (Typ offline) ist im Konto angelegt, PlanBar legt es also nicht selbst an. `date` ist ein Unix-Zeitstempel. sevDesk legt den Zahlungseingang auf dem Konto selbst an, eine Banktransaktion ist nicht nötig. Die Rechnung hat danach den Status 1000 (bezahlt). Getestet am 30.12.2026.
5. **Speichern:** Rechnungsnummer und Status an der Zahlung. Der Terminplaner zeigt sie in der Teilnehmerliste der Veranstaltung.

**Fehler:** Schlägt ein Schritt fehl, setzt der nächste Lauf genau dort wieder an (Schritte `contact`, `draft`, `sent`, `booked`). Nach 5 Fehlversuchen oder 24 Stunden bekommt der Mitarbeiter, dem die Veranstaltung gehört, eine Mail. Die Zahlung bleibt davon unberührt, der Kunde ist angemeldet.

**Nur erlaubte Aufrufe:** Wie im anderen Projekt bekommt der sevDesk-Client eine feste Liste der erlaubten Endpunkte. Alles andere wirft eine Ausnahme.

## 3. Bekannte Stolperstellen bei sevDesk

Diese Punkte sind in einem anderen Projekt gegen ein echtes sevDesk-Konto belegt:

- Die Nutzdaten für `saveInvoice` müssen JSON sein. Formularkodiert kommt eine irreführende Fehlermeldung zu `invoiceType`.
- `taxRule` und `contactPerson` sind Pflicht. Fehlt `contactPerson`, kommt ein roher SQL-Fehler.
- Prozentangaben als Bruchteil (0,19), nicht als 19.
- `PUT /Invoice/{id}` mit `status` gibt es nicht mehr. Der Status ändert sich nur über die Aktionen (`sendViaEmail`, `sendBy`, `bookAmount`).
- Anschriften und E-Mail-Adressen sind eigene Objekte (`ContactAddress`, `CommunicationWay`), nicht Felder am Kontakt.

Dort ebenfalls noch **nicht** gegen das echte Konto geprüft: der Weg vom Entwurf zur versendeten und bezahlten Rechnung (`sendViaEmail`, `sendBy`, `bookAmount`). Siehe Abschnitt 9.

## 4. Absage und Erstattung

- **Absage durch den Kunden** über den vorhandenen Link `storno.php?t=…` in der Bestätigungsmail, solange die Frist der Veranstaltung läuft. Vorgesehen ist „bis zum Vortag (23:59 Uhr)“. Innerhalb der Frist wird voll erstattet, danach ist online keine Absage mehr möglich. Absagen nach der Frist (aus Kulanz) macht der Mitarbeiter im Terminplaner und entscheidet dort, ob erstattet wird.
- **Erstattung** über `POST /v1/refunds` mit `payment_intent` (Teilbetrag möglich), ausgelöst aus `Booking::cancel()` oder von Hand im Stripe-Dashboard. Stripe behält seine Gebühr dabei ein. Bei kostenfreien Absagen trägt also der Betreiber die Gebühr.
- **Webhook** `refund.created` bzw. `charge.refunded`: In sevDesk entsteht zur Rechnung eine Gutschrift. Die Zahlung bekommt den Status `refunded`. Ablauf, getestet am 30.12.2026:
  1. `POST /Invoice/{id}/cancelInvoice`: Bei einer **bezahlten** Rechnung entsteht keine Stornorechnung, sondern eine Gutschrift (`CreditNote`, Nummer `GU-…`) als **Entwurf** (Status 100). Die Rechnung selbst bleibt auf „bezahlt“.
  2. Gutschrift versenden: `POST /CreditNote/{id}/sendViaEmail` an den Kunden, oder nur als versendet markieren mit `PUT /CreditNote/{id}/sendBy` (`sendType` VPDF). Status 200.
  3. Rückzahlung buchen: `PUT /CreditNote/{id}/bookAmount` mit **negativem** Betrag (`amount: -<brutto>`) auf das Konto „Stripe“. Status 1000, das Konto ist danach ausgeglichen. Mit positivem Betrag bucht sevDesk einen zweiten *Zahlungseingang* und setzt die Gutschrift auf 750 (teilbezahlt). Korrigieren lässt sich das mit `PUT /CreditNote/{id}/resetToOpen`, das die Buchung wieder entfernt.
- **Absage der ganzen Veranstaltung** (`Event::cancelEvent()`): Alle bezahlten Anmeldungen werden voll erstattet, die Teilnehmer bekommen die vorhandene Absagemail mit einem Hinweis auf die Erstattung.

## 5. Einstellungen

Je Veranstaltung (Terminplaner, *Veranstaltung bearbeiten*):

- Preis je Person (brutto, gibt es schon: `price_cents`) und die Frist für die Online-Absage (gibt es schon, inkl. „bis zum Vortag“). Ist das Modul aktiv, gilt Online-Zahlung für jede Veranstaltung mit Preis.

Global in der **Nutzerverwaltung** (`/admin/` → *Einstellungen → Zahlung und Rechnung*), nur für den Administrator:

| Einstellung | Inhalt |
|---|---|
| Stripe-Schlüssel | Eingeschränkter Schlüssel (`rk_live_…` bzw. `rk_test_…`) nur mit den nötigen Rechten: Checkout Sessions schreiben, PaymentIntents lesen, Refunds schreiben, Charges lesen. Leer = Modul aus. |
| Stripe-Webhook-Geheimnis | `whsec_…` des Webhook-Endpunkts |
| sevDesk-Token | API-Token des sevDesk-Kontos. Er hat vollen Kontozugriff, eingeschränkte Rechte bietet sevDesk nicht. Leer = keine automatische Rechnung. |
| Zahlungsart, Verrechnungskonto | Auswahllisten, die PlanBar nach dem Speichern des Tokens aus sevDesk lädt (`GET /PaymentMethod`, `GET /CheckAccount`) |
| Steuersatz | Standard 19 % |

**Umgang mit den Schlüsseln in der Oberfläche:**
- **Verschlüsselt gespeichert** wie heute die CalDAV-Passwörter der Mitarbeiter (`User::encrypt`, AES-256-GCM mit `PB_SECRET_KEY`). Eine kopierte Datenbank oder Sicherung enthält die Schlüssel also nicht im Klartext.
- **Nur schreibbar:** Nach dem Speichern zeigt die Seite nur die Art und die letzten vier Zeichen (z. B. „`rk_live_…a1B2`, gespeichert am 12.01.2027“), nie den ganzen Schlüssel. Ändern heißt neu eintragen, „Entfernen“ schaltet das Modul ab.
- **Prüfen beim Speichern:** Für Stripe ein lesender Aufruf (`GET /v1/balance`), dazu der Hinweis, ob es ein Test- oder Liveschlüssel ist. Ein voller Geheimschlüssel (`sk_…`) wird mit einer Warnung angenommen, Empfehlung ist der eingeschränkte. Für sevDesk `GET /SevClient`, die Seite zeigt den Firmennamen des Kontos, damit kein falscher Token hinterlegt wird.
- **Live- und Testmodus sichtbar:** Mit einem Testschlüssel zeigen Terminplaner und Anmeldeseite deutlich „Testmodus – es wird nichts abgebucht“.
- **Protokoll:** Wer wann einen Schlüssel geändert oder entfernt hat, steht im Fehler- bzw. Ereignisprotokoll, ohne den Schlüssel selbst.

**Optional per Umgebung** (`.env` bzw. `config.php`) für Installationen, die ihre Zugangsdaten lieber auf dem Server verwalten: `PB_STRIPE_SECRET_KEY`, `PB_STRIPE_WEBHOOK_SECRET`, `PB_SEVDESK_TOKEN`. Ist eine dieser Variablen gesetzt, **hat sie Vorrang**, und das Feld in der Oberfläche ist gesperrt („aus der Server-Konfiguration“). Anders als bei Firmenname oder Farbe gewinnt hier die Server-Seite, damit ein Administrator-Konto einen vom Betreiber festgelegten Schlüssel nicht überschreiben kann. Dazu kommen technische Werte ohne Oberfläche: `PB_SEVDESK_API_URL` (Standard `https://my.sevdesk.de/api/v1`, in Tests und auf Staging die Simulation) und `PB_STRIPE_API_URL` (für die Simulation in Tests).

Im Stripe-Dashboard:

- Webhook-Endpunkt `<base_url>/api/stripe-webhook.php` mit den Ereignissen `checkout.session.completed`, `checkout.session.expired`, `checkout.session.async_payment_succeeded`, `checkout.session.async_payment_failed`, `refund.created`.
- **Automatische Belege aus** (*Einstellungen → Geschäft → Kunden-E-Mails → Erfolgreiche Zahlungen*), sonst bekommt der Kunde zwei Belege. `receipt_email` nicht setzen und `invoice_creation` aus lassen (Standard).

Die Nutzerverwaltung zeigt unter *Systemstatus*, ob das Modul aktiv ist und ob die Verbindung zu Stripe und sevDesk klappt (nur lesende Aufrufe).

## 6. Datenmodell (Schema-Version 7)

- `bookings.status` bekommt die neuen Werte `pending_payment` und `expired`. Die Spalte gibt es schon, sie muss nur in der Logik ergänzt werden.
- Neue Tabelle `payments`, damit die Buchungstabelle schlank bleibt und das Modul abgrenzbar ist:
  - `booking_id` (eindeutig), `amount_cents`, `currency`, `status` (`open`, `paid`, `failed`, `expired`, `refunded`), `paid_at`
  - `stripe_session`, `stripe_payment_intent`
  - Rechnungsangaben: `company`, `vat_id`, `street`, `postal_code`, `city`, `country`
  - `sevdesk_contact`, `sevdesk_invoice`, `invoice_number`, `invoice_step`, `invoice_error`, `invoice_attempts`
- Neue Tabelle `stripe_events` (Ereignis-ID, Typ, Zeit) gegen doppelte Verarbeitung.

Die öffentliche Liste `api/events.php` bleibt bei `"version": 1`: `price_cents` und `seats_free` gibt es schon. `seats_free` zählt künftig auch reservierte Plätze mit.

## 7. Buchhaltung, Steuer, Recht – mit der Steuerberatung abstimmen

- **Stripe-Auszahlungen:** Stripe zahlt gesammelt und abzüglich Gebühren aufs Bankkonto. Offen ist, wie das Verrechnungskonto „Stripe“ samt Gebühren mit der Bank abgeglichen wird. Möglichkeiten:
  - von Hand in sevDesk, monatlich
  - MiracleSync, das Stripe-Zahlungen und -Gebühren als Buchungen importiert. Vorher prüfen, dass es keine doppelten Einnahmen erzeugt.
  - die Stripe-Berichte als CSV-Importkonto in sevDesk
- **Umsatzsteuer:** Angenommen sind 19 %. Ob für bestimmte Seminare eine Steuerbefreiung greift, klärt die Steuerberatung.
- **E-Rechnung:** Für Privatkunden ist keine nötig. Für Firmenkunden kann sevDesk eine E-Rechnung (ZUGFeRD) erzeugen (`propertyIsEInvoice`). Dafür braucht es zusätzliche Pflichtangaben, u. a. `buyerReference` am Kontakt. Ab wann die Ausstellung Pflicht ist, klärt die Steuerberatung.
- **Widerrufsrecht und Bedingungen:** Für Veranstaltungen an einem festen Termin gibt es eine Ausnahme vom Widerrufsrecht. Ob sie hier greift, außerdem Stornobedingungen, Zahlungshinweis auf der Anmeldeseite und Datenschutzerklärung (Stripe als Zahlungsdienstleister, sevDesk als Auftragsverarbeiter) vor dem Start rechtlich prüfen lassen.
- **Ein Konto je Installation:** Stripe- und sevDesk-Konto gehören derselben Firma. Mehrere Firmen in einer Installation sind nicht vorgesehen.

## 8. Tests, CI und Staging

- **Unit-Tests** (`tests/run.php`, ohne Netz):
  - Signaturprüfung mit selbst signierten Ereignissen, auch mit falscher Signatur, zu alter Zeit und doppeltem Ereignis
  - Platzzählung mit offenen Zahlungen
  - Ablauf der Reservierung
  - Aufbau der sevDesk-Rechnung (Positionen, Brutto, Steuersatz)
  - Wiederaufnahme nach einem Fehler in jedem Schritt
- **Simulationen statt echter Dienste:**
  - `tests/FakeStripe.php` und `tests/FakeSevdesk.php` als kleine lokale HTTP-Endpunkte, die die Antworten der echten APIs nachbilden (Muster: `FakeOnOffice.php` im Webseiten-Projekt).
  - Die Basis-URLs sind konfigurierbar (`stripe.api_url`, `sevdesk.api_url`), deshalb ändert sich am Produktivcode nichts.
- **Staging:**
  - Zahlung mit Stripe im **Testmodus**. Laut CI-Regeln ist das erlaubt. Der Testschlüssel kommt als Forgejo-Secret `STRIPE_TEST_SECRET_KEY` in die Staging-`config.php`. Fehlt er, bleibt das Modul auf Staging aus.
  - Stripe kann das interne Staging nicht per Webhook erreichen. Danke-Seite und Hintergrundabgleich verbuchen die Zahlung dort trotzdem (Abschnitt 1, Punkte 6 und 7).
  - Für Handtests mit Webhook leitet `stripe listen --events=checkout.session.completed,checkout.session.expired --forward-to …` die Testereignisse weiter.
  - sevDesk hat kein bekanntes Testkonto. Auf Staging läuft deshalb immer die Simulation, die Rechnungs-Mails gehen an das zentrale Mailpit.
- **CI:**
  - Die Pipeline prüft schon jetzt, dass `pdo_sqlite` im Test-Image vorhanden ist. Damit können die Datenbank-Szenarien nicht unbemerkt übersprungen werden.
  - Mit dem Modul kommt ein Staging-Durchlauf dazu: Anmeldung zu einer kostenpflichtigen Demo-Veranstaltung, simulierte Zahlung, Rechnung aus der Simulation als Mail im Mailpit.
- **Vor dem Start einmal echt:** mit Freigabe eine Testrechnung im echten sevDesk-Konto, danach storniert. Dazu eine echte Zahlung über einen kleinen Betrag, danach erstattet.

## 9. Vor der Umsetzung zu prüfen

Mit Stripe-Testschlüssel bzw. einmal im echten sevDesk-Konto:

Erledigt mit der Testrechnung vom 30.12.2026 (2,00 €, mit Gutschrift; Mail kam an, Belege danach von Hand entfernt):
- `sendViaEmail` vergibt die Nummer und setzt Status 200.
- `bookAmount` nimmt einen Unix-Zeitstempel und bucht auf dem Verrechnungskonto ohne Banktransaktion.
- `deliveryDate` darf nicht nach dem Rechnungsdatum liegen.
- Storno einer bezahlten Rechnung über Gutschrift mit negativer Rückbuchung, siehe Abschnitt 4.
- `GET /Invoice/{id}/getPdf` liefert entgegen der Spezifikation direkt das PDF, kein JSON.

Erledigt mit einer Testsitzung im Stripe-Testmodus (30.12.2026, danach mit `POST /v1/checkout/sessions/{id}/expire` beendet):
- Die Felder `line_items[0][price_data][currency]`, `[unit_amount]` (Cent), `[product_data][name]`, `line_items[0][quantity]`, `client_reference_id`, `metadata[…]`, `expires_at`, `locale=de` sowie `success_url` mit `{CHECKOUT_SESSION_ID}` werden angenommen. `amount_total` = Preis × Personen.
- `customer_details` enthält `email`, `name`, `individual_name`, `business_name`, `address`, `phone`, `tax_ids`. PlanBar nutzt davon nur die E-Mail zum Abgleich, die Rechnungsangaben erfasst es selbst.
- Bei Euro bietet Stripe die im Dashboard aktivierten Zahlarten an, die zur Währung passen. **BLIK und TWINT fallen weg.** Apple Pay und Google Pay laufen unter `card`.
- Das Ereignis `checkout.session.expired` kommt beim Ablauf. API-Version des Kontos: `2026-06-24.dahlia`. PlanBar schickt sie als Kopfzeile `Stripe-Version` mit, damit eine spätere Umstellung im Dashboard nichts ändert.
- Im **Test**modus ist PayPal nicht aktiv, im Livemodus laut Betreiber schon. Testmodus und Livemodus haben getrennte Zahlart-Einstellungen.

Noch offen:
1. Welche der aktivierten Zahlarten verzögert bestätigen (`payment_status=unpaid` bei `checkout.session.completed`), mit einer echten Testzahlung je Zahlart, sobald das Modul läuft
2. Mail der Gutschrift an den Kunden (`CreditNote/sendViaEmail`) einmal ansehen

## 10. Entscheidungen

Getroffen (30.12.2026), siehe oben unter *Ziel*: Zahlarten wie im Stripe-Dashboard aktiviert, Rechnung direkt nach der Zahlung aus sevDesk, kostenfreie Online-Absage bis zum Vortag mit voller Erstattung, keine Zahlung vor Ort.

Noch offen:
- Firmenkunden mit USt-IdNr. und E-Rechnung von Anfang an oder später? Mit Billie kommen Firmenkunden ohnehin vor.
- Steuersatz der Seminare (Steuerberatung)
- Abgleich der Stripe-Auszahlungen in der Buchhaltung (Abschnitt 7)

## Quellen

- Stripe:
  - Checkout Quickstart: https://docs.stripe.com/checkout/quickstart
  - Fulfillment: https://docs.stripe.com/checkout/fulfillment
  - Webhooks: https://docs.stripe.com/webhooks
  - Checkout-Sessions-API: https://docs.stripe.com/api/checkout/sessions/create
  - Belege: https://docs.stripe.com/receipts
  - Erstattungen: https://docs.stripe.com/refunds
  - Payment Links: https://docs.stripe.com/payments/payment-links
  - Tests: https://docs.stripe.com/testing
  - CLI: https://docs.stripe.com/cli/listen
- sevDesk:
  - OpenAPI-Spezifikation: https://api.sevdesk.de/openapi.yaml (Invoice: `saveInvoice`, `sendViaEmail`, `sendBy`, `bookAmount`, `getPdf`, `getXml`; CheckAccount: `Factory/clearingAccount`)
  - Integration Stripe by MiracleSync: https://sevdesk.de/integrationen/stripe-by-miraclesync/
