<?php
declare(strict_types=1);

final class RegistrationNotPossible extends RuntimeException
{
}

/**
 * Veranstaltungen: Aktionen der Art „event“ mit festem Termin, Platzkontingent und Inhalten
 * (Bild, Ablauf, Referenten, Ort, Preis). Eine Anmeldung ist eine Buchung mit „persons“ ≥ 1.
 * Kalender (CalDAV) werden für Veranstaltungen nicht abgefragt und nicht beschrieben. Veröffentlichte
 * Veranstaltungen belegen aber die Zeit in den Terminaktionen derselben Person (wie Buchungen, siehe
 * Booking::freeSlots und block_other_event_types).
 */
final class Event
{
    public const STATUS = ['draft' => 'Entwurf', 'published' => 'Veröffentlicht', 'cancelled' => 'Abgesagt'];
    public const CATEGORIES = ['Seminar', 'Infoabend', 'Workshop', 'Vortrag', 'Führung', 'Sonstiges'];
    /** Bildupload: höchstens so groß wie upload_max_filesize in deploy/php.ini */
    public const MAX_IMAGE = 4 * 1024 * 1024;
    /** Version der öffentlichen Liste (api/events.php); bei inkompatiblen Änderungen erhöhen */
    public const API_VERSION = 1;
    private const IMAGE_TYPES = [IMAGETYPE_JPEG => 'jpg', IMAGETYPE_PNG => 'png', IMAGETYPE_WEBP => 'webp'];
    private const IMAGE_PATTERN = '/^ev-\d+-[a-f0-9]{12}\.(jpg|png|webp)$/';

    public static function load(int $eventTypeId): ?array
    {
        return Db::one('SELECT * FROM events WHERE event_type_id = ?', [$eventTypeId]);
    }

    /** Diese Anmeldungen belegen Plätze: bestätigte und solche, deren Online-Zahlung noch läuft. */
    public const SEAT_STATUSES = "('confirmed', 'pending_payment')";

    /** Belegte Plätze = Personen aller bestätigten oder in Zahlung befindlichen Anmeldungen. */
    public static function taken(int $eventTypeId): int
    {
        return (int) Db::value('SELECT COALESCE(SUM(persons), 0) FROM bookings WHERE event_type_id = ? AND status IN ' . self::SEAT_STATUSES, [$eventTypeId]);
    }

    public static function free(array $event, int $taken): int
    {
        return max(0, (int) $event['capacity'] - $taken);
    }

    /** Ende der Anmeldefrist: Anmeldeschluss, sonst Beginn. */
    public static function deadline(array $event): int
    {
        return (int) ($event['registration_deadline'] ?: $event['start']);
    }

    public static function registrationOpen(array $event, int $now): bool
    {
        return $event['status'] === 'published' && $now < self::deadline($event);
    }

    public static function venueText(array $event): string
    {
        $line2 = trim($event['postal_code'] . ' ' . $event['city']);
        return implode(', ', array_filter([trim((string) $event['venue']), trim((string) $event['street']), $line2], fn ($t) => $t !== ''));
    }

    /**
     * „19:00 Begrüßung“ je Zeile → [['time' => '19:00', 'title' => 'Begrüßung'], …]. Zeilen ohne Uhrzeit bekommen time = ''.
     * @return list<array{time:string,title:string}>
     */
    public static function agenda(string $text): array
    {
        $list = [];
        foreach (preg_split('/\R/', $text) as $row) {
            $row = trim($row);
            if ($row === '') {
                continue;
            }
            if (preg_match('/^(\d{1,2})[:.](\d{2})(?:\s*Uhr)?\s*[-–:]?\s*(.*)$/u', $row, $m) && (int) $m[1] < 24) {
                $list[] = ['time' => sprintf('%02d:%s', (int) $m[1], $m[2]), 'title' => trim($m[3])];
            } else {
                $list[] = ['time' => '', 'title' => $row];
            }
        }
        return $list;
    }

    /**
     * „Name | Rolle“ je Zeile.
     * @return list<array{name:string,role:string}>
     */
    public static function speakers(string $text): array
    {
        $list = [];
        foreach (preg_split('/\R/', $text) as $row) {
            [$name, $role] = array_map('trim', explode('|', $row, 2)) + [1 => ''];
            if ($name !== '') {
                $list[] = ['name' => $name, 'role' => $role];
            }
        }
        return $list;
    }

    /** „25“, „24,50“, „1.234,50 €“ → Cent; leer = 0; ungültig = null */
    public static function centsFrom(string $input): ?int
    {
        $s = trim(str_replace(['€', ' ', "\u{00A0}"], '', $input));
        if ($s === '') {
            return 0;
        }
        if (!preg_match('/^\d{1,3}(?:\.\d{3})*(?:,\d{1,2})?$|^\d+(?:[,.]\d{1,2})?$/', $s)) {
            return null;
        }
        if (str_contains($s, ',')) {
            $s = str_replace('.', '', $s);
        } elseif (preg_match('/\.\d{3}$/', $s)) {
            $s = str_replace('.', '', $s); // „1.234“ = Tausenderpunkt
        }
        return (int) round((float) str_replace(',', '.', $s) * 100);
    }

    /** 2500 → „25 €“, 2450 → „24,50 €“, 0 → „kostenfrei“ */
    public static function priceText(int $cents): string
    {
        if ($cents <= 0) {
            return 'kostenfrei';
        }
        return number_format($cents / 100, $cents % 100 ? 2 : 0, ',', '.') . ' €';
    }

    /** Eingabe in der Bearbeitung: 2450 → „24,50“, 2500 → „25“ */
    public static function priceInput(int $cents): string
    {
        return $cents % 100 ? number_format($cents / 100, 2, ',', '') : (string) intdiv($cents, 100);
    }

    public static function imageUrl(array $event): string
    {
        return $event['image'] !== '' ? base_url() . '/image.php?n=' . rawurlencode($event['image']) : '';
    }

    /**
     * Eintrag für die öffentliche Liste (api/events.php). Enthält keine personenbezogenen Daten.
     * @param array $eventType Zeile aus „event_types“ (id, slug, title, intro)
     */
    public static function forApi(array $eventType, array $event, int $taken, int $now): array
    {
        $iso = fn (?int $ts) => $ts ? local($ts)->format('c') : null;
        $image = self::imageUrl($event);
        $free = self::free($event, $taken);
        return [
            'id' => (int) $eventType['id'],
            'slug' => $eventType['slug'],
            'title' => $eventType['title'],
            'subtitle' => $event['subtitle'],
            'category' => $event['category'],
            'summary' => $event['summary'],
            'description' => $eventType['intro'],
            'audience' => $event['audience'],
            'start' => $iso((int) $event['start']),
            'end' => $iso((int) $event['end']),
            'doors_open' => $iso($event['doors_open'] !== null ? (int) $event['doors_open'] : null),
            'registration_deadline' => $iso(self::deadline($event)),
            'venue' => ['name' => $event['venue'], 'street' => $event['street'], 'postal_code' => $event['postal_code'], 'city' => $event['city'], 'note' => $event['venue_note']],
            'image' => $image !== '' ? $image : null,
            'agenda' => self::agenda((string) $event['agenda']),
            'speakers' => self::speakers((string) $event['speakers']),
            'price_cents' => (int) $event['price_cents'],
            'price_note' => $event['price_note'],
            'capacity' => (int) $event['capacity'],
            'seats_free' => $free,
            'max_persons' => (int) $event['max_persons'],
            'status' => $event['status'],
            'registration_open' => self::registrationOpen($event, $now) && $free > 0,
            'url' => event_type_url($eventType),
            'updated' => $iso((int) $event['updated'] ?: null),
        ];
    }

    /** Veröffentlichte und abgesagte Veranstaltungen, die noch nicht vorbei sind, nach Beginn sortiert. */
    public static function publicList(int $now): array
    {
        $rows = Db::all("SELECT e.*, a.id, a.slug, a.title, a.intro,
                (SELECT COALESCE(SUM(b.persons), 0) FROM bookings b WHERE b.event_type_id = a.id AND b.status IN ('confirmed', 'pending_payment')) AS taken
            FROM events e JOIN event_types a ON a.id = e.event_type_id
            WHERE a.kind = 'event' AND e.status IN ('published', 'cancelled') AND e.end > ?
            ORDER BY e.start, a.id", [$now]);
        return array_map(fn ($item) => self::forApi($item, $item, (int) $item['taken'], $now), $rows);
    }

    /**
     * Zeiträume veröffentlichter Veranstaltungen einer Person (für die Doppelbuchungssperre ihrer Terminaktionen).
     * @return list<array{0:int,1:int}>
     */
    public static function busyTimes(int $userId, int $from, int $until): array
    {
        return array_map(fn ($item) => [(int) $item['start'], (int) $item['end']], Db::all(
            "SELECT e.start, e.end FROM events e JOIN event_types a ON a.id = e.event_type_id
             WHERE a.user_id = ? AND a.kind = 'event' AND e.status = 'published' AND e.end > ? AND e.start < ?",
            [$userId, $from, $until]
        ));
    }

    /**
     * Meldet an. Frist und freie Plätze werden unter Datenbanksperre geprüft, damit nicht überbucht wird.
     * @param list<array{0:string,1:string}> $answers
     * @throws RegistrationNotPossible
     */
    public static function register(array $eventType, string $name, string $email, int $persons, array $answers, bool $withPayment = false): array
    {
        $pdo = Db::pdo();
        // inTransaction() erkennt ein per exec() gestartetes BEGIN nicht (PHP 8.3), daher eigener Merker
        $pdo->exec('BEGIN IMMEDIATE');
        $open = true;
        try {
            $event = self::load((int) $eventType['id']);
            if (!$event || !self::registrationOpen($event, time())) {
                throw new RegistrationNotPossible('Die Anmeldung zu dieser Veranstaltung ist geschlossen.');
            }
            if ($persons < 1 || $persons > (int) $event['max_persons']) {
                throw new RegistrationNotPossible('Bitte wählen Sie eine gültige Personenzahl.');
            }
            $free = self::free($event, self::taken((int) $eventType['id']));
            if ($persons > $free) {
                throw new RegistrationNotPossible($free > 0
                    ? 'Es ' . ($free === 1 ? 'ist nur noch 1 Platz' : "sind nur noch $free Plätze") . ' frei.'
                    : 'Die Veranstaltung ist leider ausgebucht.');
            }
            $id = Db::insert('bookings', [
                'event_type_id' => (int) $eventType['id'],
                'start' => (int) $event['start'],
                'end' => (int) $event['end'],
                'name' => $name,
                'email' => $email,
                'answers' => json_encode($answers, JSON_UNESCAPED_UNICODE),
                'uid' => Booking::uidPrefix($eventType) . bin2hex(random_bytes(10)) . '@planbar',
                'token' => random(24),
                // Mit Online-Zahlung: Platz reserviert, bestätigt wird erst nach der Zahlung (Payments)
                'status' => $withPayment ? 'pending_payment' : 'confirmed',
                'calendar_status' => 'off',
                'persons' => $persons,
                'created' => time(),
            ]);
            $pdo->exec('COMMIT');
            $open = false;
        } catch (Throwable $e) {
            if ($open) {
                $pdo->exec('ROLLBACK');
            }
            throw $e;
        }
        $booking = Db::one('SELECT * FROM bookings WHERE id = ?', [$id]);
        if (!$withPayment) {
            Booking::sendMails($booking, $eventType, 'new');
        }
        return $booking;
    }

    /** Sagt die Veranstaltung ab und storniert alle Anmeldungen mit Mail an die Teilnehmer. @return int Anzahl informierter Anmeldungen */
    public static function cancelEvent(array $eventType): int
    {
        Db::execute("UPDATE events SET status = 'cancelled', updated = ? WHERE event_type_id = ?", [time(), (int) $eventType['id']]);
        foreach (Db::all("SELECT * FROM bookings WHERE event_type_id = ? AND status = 'pending_payment'", [(int) $eventType['id']]) as $b) {
            Payments::onCancel($b, true); // laufende Zahlung beenden
        }
        $list = Db::all("SELECT * FROM bookings WHERE event_type_id = ? AND status = 'confirmed'", [(int) $eventType['id']]);
        foreach ($list as $b) {
            Booking::cancel($b, $eventType, true, true, 'event_cancelled', true);
        }
        return count($list);
    }

    /**
     * Speichert ein hochgeladenes Bild ($_FILES-Eintrag) unter <data_dir>/images/ und liefert den Dateinamen.
     * @throws RuntimeException mit verständlicher Meldung
     */
    public static function saveImage(array $file, int $eventTypeId): string
    {
        $error = (int) ($file['error'] ?? UPLOAD_ERR_NO_FILE);
        if ($error === UPLOAD_ERR_INI_SIZE || $error === UPLOAD_ERR_FORM_SIZE || (int) ($file['size'] ?? 0) > self::MAX_IMAGE) {
            throw new RuntimeException('Das Bild ist zu groß (höchstens ' . (self::MAX_IMAGE / 1024 / 1024) . ' MB).');
        }
        if ($error !== UPLOAD_ERR_OK || !is_uploaded_file((string) $file['tmp_name'])) {
            throw new RuntimeException('Das Bild konnte nicht hochgeladen werden.');
        }
        $info = @getimagesize((string) $file['tmp_name']);
        if (!$info || !isset(self::IMAGE_TYPES[$info[2]])) {
            throw new RuntimeException('Bitte ein Bild im Format JPEG, PNG oder WebP hochladen.');
        }
        $dir = config()['data_dir'] . '/images';
        if (!is_dir($dir) && !mkdir($dir, 0770, true) && !is_dir($dir)) {
            throw new RuntimeException('Der Bildordner lässt sich nicht anlegen.');
        }
        $name = 'ev-' . $eventTypeId . '-' . bin2hex(random_bytes(6)) . '.' . self::IMAGE_TYPES[$info[2]];
        if (!move_uploaded_file((string) $file['tmp_name'], $dir . '/' . $name)) {
            throw new RuntimeException('Das Bild konnte nicht gespeichert werden.');
        }
        return $name;
    }

    /** Pfad eines gespeicherten Bildes oder null (nur Namen aus saveImage() sind gültig). */
    public static function imagePath(string $name): ?string
    {
        if (!preg_match(self::IMAGE_PATTERN, $name)) {
            return null;
        }
        $path = config()['data_dir'] . '/images/' . $name;
        return is_file($path) ? $path : null;
    }

    public static function deleteImage(string $name): void
    {
        if (($path = self::imagePath($name)) !== null) {
            @unlink($path);
        }
    }

    /** Bild für eine Kopie duplizieren, damit das Löschen der einen Veranstaltung das Bild der anderen nicht entfernt. */
    public static function copyImage(string $name, int $newId): string
    {
        $path = self::imagePath($name);
        if ($path === null) {
            return '';
        }
        $new = 'ev-' . $newId . '-' . bin2hex(random_bytes(6)) . '.' . pathinfo($path, PATHINFO_EXTENSION);
        return copy($path, dirname($path) . '/' . $new) ? $new : '';
    }
}
