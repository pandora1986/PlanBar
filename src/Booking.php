<?php
declare(strict_types=1);

final class SlotTaken extends RuntimeException
{
}

/** Freie Termine, Buchen, Stornieren, Kalender-Abgleich und Mails. */
final class Booking
{
    public static function eventType(int $id): ?array
    {
        return Db::one('SELECT * FROM event_types WHERE id = ?', [$id]);
    }

    public static function timeWindows(int $eventTypeId): array
    {
        return Db::all('SELECT * FROM time_windows WHERE event_type_id = ? ORDER BY date_from, time_from, id', [$eventTypeId]);
    }

    /** UID-Präfix der Kalendereinträge einer Aktion. */
    public static function uidPrefix(array $eventType): string
    {
        return 'pb-' . (int) $eventType['id'] . '-';
    }

    /** Stammt der Kalendereintrag von dieser Aktion? Einträge aus PlanBar 1 tragen noch das Präfix „tb-“. */
    public static function isOwnUid(string $uid, array $eventType): bool
    {
        return str_starts_with($uid, self::uidPrefix($eventType)) || str_starts_with($uid, 'tb-' . (int) $eventType['id'] . '-');
    }

    /** @return list<string> Zielkalender zuerst, dann weitere Konfliktkalender */
    public static function calendar(array $eventType): array
    {
        $urls = [];
        foreach (array_merge([(string) $eventType['calendar_url']], preg_split('/\R/', (string) $eventType['conflict_urls'])) as $u) {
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
    public static function freeSlots(array $eventType, ?array $only = null): array
    {
        $window = self::timeWindows((int) $eventType['id']);
        $range = Slots::period($window, tz());
        $now = time();
        if ($range === null || $range[1] <= $now) {
            return [];
        }
        $buffer = (int) $eventType['buffer'] * 60;
        [$from, $until] = $only ?? [max($range[0], $now), $range[1]];
        $from -= $buffer + 60;
        $until += $buffer + 60;

        $seats = (int) $eventType['seats'];
        $busy = [];
        foreach (self::calendar($eventType) as $url) {
            foreach (CalDav::forEventType($eventType, $url)->appointments($from, $until) as $t) {
                if ($t['transparent'] || $t['cancelled']) {
                    continue;
                }
                // Bei mehreren Plätzen je Termin zählt die eigene Datenbank, nicht der Kalendereintrag
                if ($seats > 1 && self::isOwnUid($t['uid'], $eventType)) {
                    continue;
                }
                $busy[] = [$t['start'], $t['end']];
            }
        }
        $booked = array_map(fn ($b) => [(int) $b['start'], (int) $b['end']], Db::all(
            'SELECT start, end FROM bookings WHERE event_type_id = ? AND status = ? AND end > ? AND start < ?',
            [(int) $eventType['id'], 'confirmed', $from, $until]
        ));
        // Buchungen anderer Aktionen derselben Person belegen die Zeit vollständig
        if (config()['block_other_event_types'] && (int) ($eventType['user_id'] ?? 0) > 0) {
            foreach (Db::all(
                'SELECT b.start, b.end FROM bookings b JOIN event_types a ON a.id = b.event_type_id
                 WHERE a.user_id = ? AND a.id <> ? AND b.status = ? AND b.end > ? AND b.start < ?',
                [(int) $eventType['user_id'], (int) $eventType['id'], 'confirmed', $from, $until]
            ) as $b) {
                $busy[] = [(int) $b['start'], (int) $b['end']];
            }
        }
        return Slots::calculate($eventType, $window, $busy, $booked, $now, tz());
    }

    /**
     * Bucht einen Termin. Die Verfügbarkeit wird unter Datenbanksperre erneut geprüft.
     * @param list<array{0:string,1:string}> $angaben
     */
    public static function book(array $eventType, int $start, string $name, string $email, array $answers): array
    {
        $pdo = Db::pdo();
        $end = $start + (int) $eventType['duration'] * 60;
        $pdo->exec('BEGIN IMMEDIATE');
        try {
            $free = self::freeSlots($eventType, [$start, $end]);
            if (!isset($free[$start])) {
                throw new SlotTaken('Dieser Termin ist leider nicht mehr frei.');
            }
            $id = Db::insert('bookings', [
                'event_type_id' => (int) $eventType['id'],
                'start' => $start,
                'end' => $end,
                'name' => $name,
                'email' => $email,
                'answers' => json_encode($answers, JSON_UNESCAPED_UNICODE),
                'uid' => self::uidPrefix($eventType) . bin2hex(random_bytes(10)) . '@planbar',
                'token' => random(24),
                'status' => 'confirmed',
                'calendar_status' => '',
                'created' => time(),
            ]);
            $pdo->exec('COMMIT');
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->exec('ROLLBACK');
            }
            throw $e;
        }
        $booking = Db::one('SELECT * FROM bookings WHERE id = ?', [$id]);
        self::toCalendar($booking, $eventType);
        self::sendMails($booking, $eventType, 'new');
        return Db::one('SELECT * FROM bookings WHERE id = ?', [$id]);
    }

    /** Termin in den CalDAV-Kalender schreiben; Ergebnis steht in calendar_status. */
    public static function toCalendar(array $booking, array $eventType): bool
    {
        $url = trim((string) $eventType['calendar_url']);
        if ($url === '') {
            Db::update('bookings', (int) $booking['id'], ['calendar_status' => 'off']);
            return true;
        }
        try {
            CalDav::forEventType($eventType, $url)->create($booking['uid'], Ical::calendar([
                'uid' => $booking['uid'],
                'start' => (int) $booking['start'],
                'end' => (int) $booking['end'],
                'title' => $eventType['title'] . ': ' . $booking['name'],
                'description' => self::answersText($booking) . "\n\nGebucht am " . date('d.m.Y H:i', (int) $booking['created']) . ' über die Online-Terminbuchung.',
                'location' => (string) $eventType['location'],
            ]));
            Db::update('bookings', (int) $booking['id'], ['calendar_status' => 'ok']);
            return true;
        } catch (Throwable $e) {
            Db::update('bookings', (int) $booking['id'], ['calendar_status' => 'error: ' . $e->getMessage()]);
            log_error('Kalender-Eintrag Buchung ' . $booking['id'] . ': ' . $e->getMessage());
            return false;
        }
    }

    public static function cancelPossible(array $booking, array $eventType): bool
    {
        return $booking['status'] === 'confirmed'
            && (int) $eventType['cancel_hours'] >= 0
            && (int) $booking['start'] - (int) $eventType['cancel_hours'] * 3600 > time();
    }

    public static function cancel(array $booking, array $eventType, bool $byAdmin, bool $notifyCustomer = true): void
    {
        Db::update('bookings', (int) $booking['id'], ['status' => 'cancelled', 'cancelled' => time()]);
        $url = trim((string) $eventType['calendar_url']);
        if ($url !== '' && $booking['calendar_status'] !== 'off') {
            try {
                CalDav::forEventType($eventType, $url)->delete($booking['uid']);
                Db::update('bookings', (int) $booking['id'], ['calendar_status' => 'removed']);
            } catch (Throwable $e) {
                Db::update('bookings', (int) $booking['id'], ['calendar_status' => 'remove_error: ' . $e->getMessage()]);
                log_error('Kalender-Löschung Buchung ' . $booking['id'] . ': ' . $e->getMessage());
            }
        }
        $booking = Db::one('SELECT * FROM bookings WHERE id = ?', [(int) $booking['id']]);
        self::sendMails($booking, $eventType, $byAdmin ? 'cancel_admin' : 'cancel', $notifyCustomer);
    }

    public static function cancelUrl(array $booking): string
    {
        return base_url() . '/storno.php?t=' . rawurlencode($booking['token']);
    }

    /** @return list<array{0:string,1:string}> */
    public static function answers(array $booking): array
    {
        $a = json_decode((string) $booking['answers'], true);
        return is_array($a) ? $a : [];
    }

    public static function answersText(array $booking): string
    {
        $rows = ['Name: ' . $booking['name'], 'E-Mail: ' . $booking['email']];
        foreach (self::answers($booking) as [$label, $value]) {
            $rows[] = $label . ': ' . (str_contains($value, "\n") ? "\n  " . str_replace("\n", "\n  ", $value) : $value);
        }
        return implode("\n", $rows);
    }

    /** iCalendar-Datei für die buchende Person (ohne interne Angaben). */
    public static function icsForCustomer(array $booking, array $eventType, bool $cancelled = false): string
    {
        return Ical::calendar([
            'uid' => $booking['uid'],
            'start' => (int) $booking['start'],
            'end' => (int) $booking['end'],
            'title' => $eventType['title'],
            'description' => trim(setting('company') . "\n" . ($cancelled ? 'Termin abgesagt.' : self::cancelNote($booking, $eventType))),
            'location' => (string) $eventType['location'],
            'method' => $cancelled ? 'CANCEL' : 'PUBLISH',
            'status' => $cancelled ? 'CANCELLED' : 'CONFIRMED',
            'sequence' => $cancelled ? 1 : 0,
        ]);
    }

    private static function cancelNote(array $booking, array $eventType): string
    {
        if ((int) $eventType['cancel_hours'] < 0) {
            return 'Falls Sie den Termin nicht wahrnehmen können, melden Sie sich bitte bei uns.';
        }
        $deadline = (int) $eventType['cancel_hours'] > 0 ? ' (bis ' . (int) $eventType['cancel_hours'] . ' Stunden vor Beginn)' : '';
        return "Termin absagen$deadline:\n" . self::cancelUrl($booking);
    }

    /**
     * Empfänger der internen Benachrichtigung (ohne .ics): immer der Mitarbeiter, dem die Aktion gehört
     * (E-Mail seines Kontos), dazu die Adressen aus dem Feld „Benachrichtigung“. Jede Adresse nur einmal.
     * @return list<string>
     */
    public static function notificationRecipients(array $eventType, string $userEmail): array
    {
        $to = [];
        foreach ([$userEmail, ...preg_split('/[\s,;]+/', (string) ($eventType['notification'] ?? ''))] as $address) {
            $address = trim($address);
            if (filter_var($address, FILTER_VALIDATE_EMAIL) && !isset($to[strtolower($address)])) {
                $to[strtolower($address)] = $address;
            }
        }
        return array_values($to);
    }

    /** @param 'new'|'cancel'|'cancel_admin' $kind */
    public static function sendMails(array $booking, array $eventType, string $kind, bool $notifyCustomer = true): void
    {
        $company = setting('company', 'Ihr Team');
        $appointment = slot_text((int) $booking['start'], (int) $booking['end']);
        $location = trim((string) $eventType['location']) !== '' ? "\nOrt: " . $eventType['location'] : '';
        $contact = trim(setting('contact_note'));
        $greeting = "\n\nMit freundlichen Grüßen\n$company" . ($contact !== '' ? "\n\n$contact" : '');
        $user = (int) ($eventType['user_id'] ?? 0) > 0 ? User::find((int) $eventType['user_id']) : null;
        $notification = self::notificationRecipients($eventType, $user ? (string) $user['email'] : '');

        $mails = [];
        if ($kind === 'new') {
            $extra = trim((string) $eventType['confirmation']);
            $mails[] = [$booking['email'], 'Terminbestätigung: ' . $eventType['title'],
                "Guten Tag {$booking['name']},\n\nvielen Dank für Ihre Buchung. Ihr Termin:\n\n{$eventType['title']}\n$appointment$location\n\n"
                . "Ihre Angaben:\n" . self::answersText($booking) . "\n\n"
                . ($extra !== '' ? $extra . "\n\n" : '')
                . self::cancelNote($booking, $eventType) . $greeting,
                [['name' => 'termin.ics', 'type' => 'text/calendar; charset=utf-8; method=PUBLISH', 'content' => self::icsForCustomer($booking, $eventType)]],
                null];
            foreach ($notification as $to) {
                $mails[] = [$to, 'Neue Buchung: ' . $appointment . ' – ' . $booking['name'],
                    "Neue Online-Buchung für „{$eventType['title']}“:\n\n$appointment$location\n\n" . self::answersText($booking)
                    . "\n\nKalender: " . self::calendarStatusText($booking['calendar_status']), [], $booking['email']];
            }
        } else {
            $by = $kind === 'cancel_admin' ? 'von uns' : 'auf Ihren Wunsch';
            if ($notifyCustomer) {
                $mails[] = [$booking['email'], 'Termin abgesagt: ' . $eventType['title'],
                    "Guten Tag {$booking['name']},\n\nIhr folgender Termin wurde $by abgesagt:\n\n{$eventType['title']}\n$appointment$location\n\n"
                    . 'Einen neuen Termin können Sie hier buchen: ' . event_type_url($eventType) . $greeting,
                    [['name' => 'absage.ics', 'type' => 'text/calendar; charset=utf-8; method=CANCEL', 'content' => self::icsForCustomer($booking, $eventType, true)]],
                    null];
            }
            if ($kind === 'cancel') {
                foreach ($notification as $to) {
                    $mails[] = [$to, 'Termin abgesagt: ' . $appointment . ' – ' . $booking['name'],
                        "{$booking['name']} hat den Termin für „{$eventType['title']}“ online abgesagt:\n\n$appointment\n\n" . self::answersText($booking)
                        . "\n\nKalender: " . self::calendarStatusText($booking['calendar_status']), [], $booking['email']];
                }
            }
        }
        foreach ($mails as [$to, $subject, $text, $attachments, $replyTo]) {
            try {
                Mailer::send($to, $subject, $text, $attachments, $replyTo);
            } catch (Throwable $e) {
                log_error("Mail an $to: " . $e->getMessage());
            }
        }
    }

    public static function calendarStatusText(string $status): string
    {
        return match (true) {
            $status === 'ok' => 'eingetragen',
            $status === 'off' => 'kein Kalender verbunden',
            $status === 'removed' => 'entfernt',
            $status === '' => 'ausstehend',
            str_starts_with($status, 'remove_error: ') => 'Fehler beim Entfernen: ' . substr($status, 14),
            str_starts_with($status, 'error: ') => 'Fehler: ' . substr($status, 7),
            default => $status,
        };
    }
}
