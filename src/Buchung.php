<?php
declare(strict_types=1);

final class TerminVergeben extends RuntimeException
{
}

/** Freie Termine, Buchen, Stornieren, Kalender-Abgleich und Mails. */
final class Buchung
{
    public static function aktion(int $id): ?array
    {
        return Db::eine('SELECT * FROM aktionen WHERE id = ?', [$id]);
    }

    public static function zeitfenster(int $aktionId): array
    {
        return Db::alle('SELECT * FROM zeitfenster WHERE aktion_id = ? ORDER BY datum_von, zeit_von, id', [$aktionId]);
    }

    /** UID-Präfix der Kalendereinträge einer Aktion. */
    public static function uidPraefix(array $aktion): string
    {
        return 'tb-' . (int) $aktion['id'] . '-';
    }

    /** @return list<string> Zielkalender zuerst, dann weitere Konfliktkalender */
    public static function kalender(array $aktion): array
    {
        $urls = [];
        foreach (array_merge([(string) $aktion['kalender_url']], preg_split('/\R/', (string) $aktion['konflikt_urls'])) as $u) {
            $u = trim($u);
            if ($u !== '' && !in_array($u, $urls, true)) {
                $urls[] = $u;
            }
        }
        return $urls;
    }

    /**
     * Freie Termine einer Aktion. Wirft RuntimeException, wenn ein Kalender nicht erreichbar ist
     * (dann lieber nichts anbieten als doppelt vergeben).
     * @param array{0:int,1:int}|null $nur  Kalender nur in diesem Zeitraum abfragen (beim Buchen)
     * @return array<int, array{beginn:int,ende:int,frei:int}>
     */
    public static function freieTermine(array $aktion, ?array $nur = null): array
    {
        $fenster = self::zeitfenster((int) $aktion['id']);
        $raum = Slots::zeitraum($fenster, tz());
        $jetzt = time();
        if ($raum === null || $raum[1] <= $jetzt) {
            return [];
        }
        $puffer = (int) $aktion['puffer'] * 60;
        [$von, $bis] = $nur ?? [max($raum[0], $jetzt), $raum[1]];
        $von -= $puffer + 60;
        $bis += $puffer + 60;

        $plaetze = (int) $aktion['plaetze'];
        $praefix = self::uidPraefix($aktion);
        $belegt = [];
        foreach (self::kalender($aktion) as $url) {
            foreach (CalDav::fuerAktion($aktion, $url)->termine($von, $bis) as $t) {
                if ($t['transparent'] || $t['abgesagt']) {
                    continue;
                }
                // Bei mehreren Plätzen je Termin zählt die eigene Datenbank, nicht der Kalendereintrag
                if ($plaetze > 1 && str_starts_with($t['uid'], $praefix)) {
                    continue;
                }
                $belegt[] = [$t['beginn'], $t['ende']];
            }
        }
        $gebucht = array_map(fn ($b) => [(int) $b['beginn'], (int) $b['ende']], Db::alle(
            'SELECT beginn, ende FROM buchungen WHERE aktion_id = ? AND status = ? AND ende > ? AND beginn < ?',
            [(int) $aktion['id'], 'bestaetigt', $von, $bis]
        ));
        // Buchungen anderer Aktionen derselben Person belegen die Zeit vollständig
        if (config()['andere_aktionen_sperren'] && (int) ($aktion['nutzer_id'] ?? 0) > 0) {
            foreach (Db::alle(
                'SELECT b.beginn, b.ende FROM buchungen b JOIN aktionen a ON a.id = b.aktion_id
                 WHERE a.nutzer_id = ? AND a.id <> ? AND b.status = ? AND b.ende > ? AND b.beginn < ?',
                [(int) $aktion['nutzer_id'], (int) $aktion['id'], 'bestaetigt', $von, $bis]
            ) as $b) {
                $belegt[] = [(int) $b['beginn'], (int) $b['ende']];
            }
        }
        return Slots::berechnen($aktion, $fenster, $belegt, $gebucht, $jetzt, tz());
    }

    /**
     * Bucht einen Termin. Die Verfügbarkeit wird unter Datenbanksperre erneut geprüft.
     * @param list<array{0:string,1:string}> $angaben
     */
    public static function buchen(array $aktion, int $beginn, string $name, string $email, array $angaben): array
    {
        $pdo = Db::pdo();
        $ende = $beginn + (int) $aktion['dauer'] * 60;
        $pdo->exec('BEGIN IMMEDIATE');
        try {
            $frei = self::freieTermine($aktion, [$beginn, $ende]);
            if (!isset($frei[$beginn])) {
                throw new TerminVergeben('Dieser Termin ist leider nicht mehr frei.');
            }
            $id = Db::einfuegen('buchungen', [
                'aktion_id' => (int) $aktion['id'],
                'beginn' => $beginn,
                'ende' => $ende,
                'name' => $name,
                'email' => $email,
                'angaben' => json_encode($angaben, JSON_UNESCAPED_UNICODE),
                'uid' => self::uidPraefix($aktion) . bin2hex(random_bytes(10)) . '@planbar',
                'token' => zufall(24),
                'status' => 'bestaetigt',
                'kalender_status' => '',
                'erstellt' => time(),
            ]);
            $pdo->exec('COMMIT');
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->exec('ROLLBACK');
            }
            throw $e;
        }
        $buchung = Db::eine('SELECT * FROM buchungen WHERE id = ?', [$id]);
        self::insKalender($buchung, $aktion);
        self::mailsVersenden($buchung, $aktion, 'neu');
        return Db::eine('SELECT * FROM buchungen WHERE id = ?', [$id]);
    }

    /** Termin in den Nextcloud-Kalender schreiben; Ergebnis steht in kalender_status. */
    public static function insKalender(array $buchung, array $aktion): bool
    {
        $url = trim((string) $aktion['kalender_url']);
        if ($url === '') {
            Db::aendern('buchungen', (int) $buchung['id'], ['kalender_status' => 'aus']);
            return true;
        }
        try {
            CalDav::fuerAktion($aktion, $url)->anlegen($buchung['uid'], Ical::kalender([
                'uid' => $buchung['uid'],
                'beginn' => (int) $buchung['beginn'],
                'ende' => (int) $buchung['ende'],
                'titel' => $aktion['titel'] . ': ' . $buchung['name'],
                'beschreibung' => self::angabenText($buchung) . "\n\nGebucht am " . date('d.m.Y H:i', (int) $buchung['erstellt']) . ' über die Online-Terminbuchung.',
                'ort' => (string) $aktion['ort'],
            ]));
            Db::aendern('buchungen', (int) $buchung['id'], ['kalender_status' => 'ok']);
            return true;
        } catch (Throwable $e) {
            Db::aendern('buchungen', (int) $buchung['id'], ['kalender_status' => 'fehler: ' . $e->getMessage()]);
            protokoll('Kalender-Eintrag Buchung ' . $buchung['id'] . ': ' . $e->getMessage());
            return false;
        }
    }

    public static function stornoMoeglich(array $buchung, array $aktion): bool
    {
        return $buchung['status'] === 'bestaetigt'
            && (int) $aktion['storno_bis'] >= 0
            && (int) $buchung['beginn'] - (int) $aktion['storno_bis'] * 3600 > time();
    }

    public static function stornieren(array $buchung, array $aktion, bool $durchAdmin, bool $kundeInformieren = true): void
    {
        Db::aendern('buchungen', (int) $buchung['id'], ['status' => 'storniert', 'storniert' => time()]);
        $url = trim((string) $aktion['kalender_url']);
        if ($url !== '' && $buchung['kalender_status'] !== 'aus') {
            try {
                CalDav::fuerAktion($aktion, $url)->loeschen($buchung['uid']);
                Db::aendern('buchungen', (int) $buchung['id'], ['kalender_status' => 'entfernt']);
            } catch (Throwable $e) {
                Db::aendern('buchungen', (int) $buchung['id'], ['kalender_status' => 'fehler beim Entfernen: ' . $e->getMessage()]);
                protokoll('Kalender-Löschung Buchung ' . $buchung['id'] . ': ' . $e->getMessage());
            }
        }
        $buchung = Db::eine('SELECT * FROM buchungen WHERE id = ?', [(int) $buchung['id']]);
        self::mailsVersenden($buchung, $aktion, $durchAdmin ? 'storno-admin' : 'storno', $kundeInformieren);
    }

    public static function stornoUrl(array $buchung): string
    {
        return basis_url() . '/storno.php?t=' . rawurlencode($buchung['token']);
    }

    /** @return list<array{0:string,1:string}> */
    public static function angaben(array $buchung): array
    {
        $a = json_decode((string) $buchung['angaben'], true);
        return is_array($a) ? $a : [];
    }

    public static function angabenText(array $buchung): string
    {
        $zeilen = ['Name: ' . $buchung['name'], 'E-Mail: ' . $buchung['email']];
        foreach (self::angaben($buchung) as [$bez, $wert]) {
            $zeilen[] = $bez . ': ' . (str_contains($wert, "\n") ? "\n  " . str_replace("\n", "\n  ", $wert) : $wert);
        }
        return implode("\n", $zeilen);
    }

    /** iCalendar-Datei für die buchende Person (ohne interne Angaben). */
    public static function icsFuerKunde(array $buchung, array $aktion, bool $abgesagt = false): string
    {
        return Ical::kalender([
            'uid' => $buchung['uid'],
            'beginn' => (int) $buchung['beginn'],
            'ende' => (int) $buchung['ende'],
            'titel' => $aktion['titel'],
            'beschreibung' => trim(einstellung('firma') . "\n" . ($abgesagt ? 'Termin abgesagt.' : self::stornoHinweis($buchung, $aktion))),
            'ort' => (string) $aktion['ort'],
            'methode' => $abgesagt ? 'CANCEL' : 'PUBLISH',
            'status' => $abgesagt ? 'CANCELLED' : 'CONFIRMED',
            'sequenz' => $abgesagt ? 1 : 0,
        ]);
    }

    private static function stornoHinweis(array $buchung, array $aktion): string
    {
        if ((int) $aktion['storno_bis'] < 0) {
            return 'Falls Sie den Termin nicht wahrnehmen können, melden Sie sich bitte bei uns.';
        }
        $frist = (int) $aktion['storno_bis'] > 0 ? ' (bis ' . (int) $aktion['storno_bis'] . ' Stunden vor Beginn)' : '';
        return "Termin absagen$frist:\n" . self::stornoUrl($buchung);
    }

    /**
     * Empfänger der internen Benachrichtigung (ohne .ics): immer der Mitarbeiter, dem die Aktion gehört
     * (E-Mail seines Kontos), dazu die Adressen aus dem Feld „Benachrichtigung“. Jede Adresse nur einmal.
     * @return list<string>
     */
    public static function benachrichtigungAn(array $aktion, string $nutzerEmail): array
    {
        $an = [];
        foreach ([$nutzerEmail, ...preg_split('/[\s,;]+/', (string) ($aktion['benachrichtigung'] ?? ''))] as $adresse) {
            $adresse = trim($adresse);
            if (filter_var($adresse, FILTER_VALIDATE_EMAIL) && !isset($an[strtolower($adresse)])) {
                $an[strtolower($adresse)] = $adresse;
            }
        }
        return array_values($an);
    }

    /** @param 'neu'|'storno'|'storno-admin' $art */
    public static function mailsVersenden(array $buchung, array $aktion, string $art, bool $kundeInformieren = true): void
    {
        $firma = einstellung('firma', 'Ihr Team');
        $termin = termin_text((int) $buchung['beginn'], (int) $buchung['ende']);
        $ort = trim((string) $aktion['ort']) !== '' ? "\nOrt: " . $aktion['ort'] : '';
        $kontakt = trim(einstellung('kontakt_hinweis'));
        $gruss = "\n\nMit freundlichen Grüßen\n$firma" . ($kontakt !== '' ? "\n\n$kontakt" : '');
        $nutzer = (int) ($aktion['nutzer_id'] ?? 0) > 0 ? Nutzer::finden((int) $aktion['nutzer_id']) : null;
        $benachrichtigung = self::benachrichtigungAn($aktion, $nutzer ? (string) $nutzer['email'] : '');

        $mails = [];
        if ($art === 'neu') {
            $zusatz = trim((string) $aktion['bestaetigung']);
            $mails[] = [$buchung['email'], 'Terminbestätigung: ' . $aktion['titel'],
                "Guten Tag {$buchung['name']},\n\nvielen Dank für Ihre Buchung. Ihr Termin:\n\n{$aktion['titel']}\n$termin$ort\n\n"
                . "Ihre Angaben:\n" . self::angabenText($buchung) . "\n\n"
                . ($zusatz !== '' ? $zusatz . "\n\n" : '')
                . self::stornoHinweis($buchung, $aktion) . $gruss,
                [['name' => 'termin.ics', 'typ' => 'text/calendar; charset=utf-8; method=PUBLISH', 'inhalt' => self::icsFuerKunde($buchung, $aktion)]],
                null];
            foreach ($benachrichtigung as $an) {
                $mails[] = [$an, 'Neue Buchung: ' . $termin . ' – ' . $buchung['name'],
                    "Neue Online-Buchung für „{$aktion['titel']}“:\n\n$termin$ort\n\n" . self::angabenText($buchung)
                    . "\n\nKalender: " . self::kalenderStatusText($buchung['kalender_status']), [], $buchung['email']];
            }
        } else {
            $durch = $art === 'storno-admin' ? 'von uns' : 'auf Ihren Wunsch';
            if ($kundeInformieren) {
                $mails[] = [$buchung['email'], 'Termin abgesagt: ' . $aktion['titel'],
                    "Guten Tag {$buchung['name']},\n\nIhr folgender Termin wurde $durch abgesagt:\n\n{$aktion['titel']}\n$termin$ort\n\n"
                    . 'Einen neuen Termin können Sie hier buchen: ' . aktion_url($aktion) . $gruss,
                    [['name' => 'absage.ics', 'typ' => 'text/calendar; charset=utf-8; method=CANCEL', 'inhalt' => self::icsFuerKunde($buchung, $aktion, true)]],
                    null];
            }
            if ($art === 'storno') {
                foreach ($benachrichtigung as $an) {
                    $mails[] = [$an, 'Termin abgesagt: ' . $termin . ' – ' . $buchung['name'],
                        "{$buchung['name']} hat den Termin für „{$aktion['titel']}“ online abgesagt:\n\n$termin\n\n" . self::angabenText($buchung)
                        . "\n\nKalender: " . self::kalenderStatusText($buchung['kalender_status']), [], $buchung['email']];
                }
            }
        }
        foreach ($mails as [$an, $betreff, $text, $anhaenge, $antwortAn]) {
            try {
                Mailer::senden($an, $betreff, $text, $anhaenge, $antwortAn);
            } catch (Throwable $e) {
                protokoll("Mail an $an: " . $e->getMessage());
            }
        }
    }

    public static function kalenderStatusText(string $status): string
    {
        return match (true) {
            $status === 'ok' => 'eingetragen',
            $status === 'aus' => 'kein Kalender verbunden',
            $status === 'entfernt' => 'entfernt',
            $status === '' => 'ausstehend',
            default => $status,
        };
    }
}
