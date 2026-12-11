<?php
declare(strict_types=1);

/** Berechnet buchbare Termine aus Zeitfenstern, belegten Kalenderzeiten und vorhandenen Buchungen. */
final class Slots
{
    /**
     * @param array $aktion     Zeile aus „aktionen“ (dauer, raster, puffer in Minuten; vorlauf in Stunden; plaetze)
     * @param list<array> $fenster  Zeilen aus „zeitfenster“ (date_from/bis Y-m-d, time_from/bis H:i, wochentage „12345“)
     * @param list<array{0:int,1:int}> $belegt   blockierende Zeiträume (Kalender), komplett gesperrt
     * @param list<array{0:int,1:int}> $gebucht  eigene Buchungen, zählen gegen „plaetze“
     * @return array<int, array{beginn:int,ende:int,frei:int}> nach Beginn sortiert, Schlüssel = Beginn
     */
    public static function calculate(array $eventType, array $window, array $busy, array $booked, int $now, DateTimeZone $tz): array
    {
        $duration = max(5, (int) $eventType['duration']) * 60;
        $interval = max(5, (int) $eventType['interval']) * 60;
        $buffer = max(0, (int) $eventType['buffer']) * 60;
        $earliest = $now + max(0, (int) $eventType['lead_time']) * 3600;
        $seats = max(1, (int) $eventType['seats']);

        $slots = [];
        foreach ($window as $f) {
            foreach (self::dayWindows($f, $tz) as [$a, $b]) {
                for ($t = $a; $t + $duration <= $b; $t += $interval) {
                    if ($t < $earliest || isset($slots[$t])) {
                        continue;
                    }
                    $lo = $t - $buffer;
                    $hi = $t + $duration + $buffer;
                    foreach ($busy as [$s, $e]) {
                        if ($s < $hi && $e > $lo) {
                            continue 2;
                        }
                    }
                    $count = 0;
                    foreach ($booked as [$s, $e]) {
                        if ($s < $hi && $e > $lo) {
                            $count++;
                        }
                    }
                    if ($count < $seats) {
                        $slots[$t] = ['start' => $t, 'end' => $t + $duration, 'free' => $seats - $count];
                    }
                }
            }
        }
        ksort($slots);
        return $slots;
    }

    /**
     * Ein Zeitfenster in konkrete Tageszeiträume zerlegen.
     * @return list<array{0:int,1:int}>
     */
    public static function dayWindows(array $f, DateTimeZone $tz): array
    {
        $day = DateTimeImmutable::createFromFormat('!Y-m-d', (string) $f['date_from'], $tz);
        $last = DateTimeImmutable::createFromFormat('!Y-m-d', (string) $f['date_to'], $tz);
        $from = self::timeOfDay((string) $f['time_from']);
        $until = self::timeOfDay((string) $f['time_to']);
        if (!$day || !$last || $from === null || $until === null) {
            return [];
        }
        $weekdays = (string) ($f['weekdays'] ?? '1234567');
        $list = [];
        $protection = 0;
        while ($day <= $last && $protection++ < 800) {
            if (str_contains($weekdays, $day->format('N'))) {
                $a = $day->setTime($from[0], $from[1])->getTimestamp();
                $b = ($until === [24, 0] ? $day->modify('+1 day') : $day->setTime($until[0], $until[1]))->getTimestamp();
                if ($b > $a) {
                    $list[] = [$a, $b];
                }
            }
            $day = $day->modify('+1 day');
        }
        return $list;
    }

    /** Gesamtzeitraum aller Fenster (für die Kalenderabfrage) oder null. */
    public static function period(array $window, DateTimeZone $tz): ?array
    {
        $min = null;
        $max = null;
        foreach ($window as $f) {
            foreach (self::dayWindows($f, $tz) as [$a, $b]) {
                $min = $min === null ? $a : min($min, $a);
                $max = $max === null ? $b : max($max, $b);
            }
        }
        return $min === null ? null : [$min, $max];
    }

    /** „8:00“, „08:00“, „17:30“, „24:00“ → [h, m] */
    public static function timeOfDay(string $s): ?array
    {
        if (!preg_match('/^(\d{1,2}):(\d{2})(?::\d{2})?$/', trim($s), $m)) {
            return null;
        }
        $h = (int) $m[1];
        $min = (int) $m[2];
        if ($h > 24 || $min > 59 || ($h === 24 && $min !== 0)) {
            return null;
        }
        return [$h, $min];
    }
}
