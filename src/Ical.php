<?php
declare(strict_types=1);

final class Ical
{
    private const WINDOWS_ZONES = [
        'W. Europe Standard Time' => 'Europe/Berlin',
        'Central Europe Standard Time' => 'Europe/Budapest',
        'Romance Standard Time' => 'Europe/Paris',
        'Central European Standard Time' => 'Europe/Warsaw',
        'GMT Standard Time' => 'Europe/London',
        'UTC' => 'UTC',
    ];

    /** @return list<string> */
    public static function rows(string $ics): array
    {
        $ics = str_replace(["\r\n", "\r"], "\n", $ics);
        $ics = preg_replace("/\n[ \t]/", '', $ics);
        return array_values(array_filter(explode("\n", $ics), fn ($line) => $line !== ''));
    }

    /** @return array{0:string,1:array<string,string>,2:string}|null */
    public static function property(string $row): ?array
    {
        $parts = [];
        $current = '';
        $inQ = false;
        $value = null;
        $len = strlen($row);
        for ($i = 0; $i < $len; $i++) {
            $c = $row[$i];
            if ($c === '"') {
                $inQ = !$inQ;
            } elseif (!$inQ && $c === ';') {
                $parts[] = $current;
                $current = '';
                continue;
            } elseif (!$inQ && $c === ':') {
                $value = substr($row, $i + 1);
                break;
            }
            $current .= $c;
        }
        if ($value === null) {
            return null;
        }
        $parts[] = $current;
        $name = strtoupper(array_shift($parts));
        if (!preg_match('/^[A-Z0-9-]+$/', $name)) {
            return null;
        }
        $params = [];
        foreach ($parts as $p) {
            $pos = strpos($p, '=');
            if ($pos !== false) {
                $params[strtoupper(substr($p, 0, $pos))] = trim(substr($p, $pos + 1), '"');
            }
        }
        return [$name, $params, $value];
    }

    /** @return list<array{uid:string,start:int,end:int,all_day:bool,transparent:bool,cancelled:bool,title:string}> */
    public static function appointments(string $ics, DateTimeZone $defaults): array
    {
        $appointments = [];
        $stack = [];
        $ev = null;
        foreach (self::rows($ics) as $row) {
            $e = self::property($row);
            if ($e === null) {
                continue;
            }
            [$name, $params, $value] = $e;
            if ($name === 'BEGIN') {
                $stack[] = strtoupper(trim($value));
                if (end($stack) === 'VEVENT') {
                    $ev = [];
                }
                continue;
            }
            if ($name === 'END') {
                $component = array_pop($stack);
                if ($component === 'VEVENT' && $ev !== null) {
                    $t = self::parse_slot($ev, $defaults);
                    if ($t !== null) {
                        $appointments[] = $t;
                    }
                    $ev = null;
                }
                continue;
            }
            if ($ev !== null && end($stack) === 'VEVENT') {
                $ev[$name] = [$params, $value];
            }
        }
        return $appointments;
    }

    private static function parse_slot(array $ev, DateTimeZone $defaults): ?array
    {
        if (!isset($ev['DTSTART'])) {
            return null;
        }
        try {
            [$start, $allDay] = self::parseTime($ev['DTSTART'][1], $ev['DTSTART'][0], $defaults);
            if (isset($ev['DTEND'])) {
                [$end] = self::parseTime($ev['DTEND'][1], $ev['DTEND'][0], $defaults);
            } elseif (isset($ev['DURATION'])) {
                $end = $start + self::duration($ev['DURATION'][1]);
            } elseif ($allDay) {
                $end = (new DateTimeImmutable('@' . $start))->setTimezone($defaults)->modify('+1 day')->getTimestamp();
            } else {
                $end = $start;
            }
        } catch (Throwable) {
            return null;
        }
        return [
            'uid' => trim($ev['UID'][1] ?? ''),
            'start' => $start,
            'end' => max($end, $start),
            'all_day' => $allDay,
            'transparent' => strtoupper(trim($ev['TRANSP'][1] ?? '')) === 'TRANSPARENT',
            'cancelled' => strtoupper(trim($ev['STATUS'][1] ?? '')) === 'CANCELLED',
            'title' => self::read_text($ev['SUMMARY'][1] ?? ''),
        ];
    }

    /** @return array{0:int,1:bool} */
    public static function parseTime(string $value, array $params, DateTimeZone $defaults): array
    {
        $value = trim($value);
        if (strtoupper($params['VALUE'] ?? '') === 'DATE' || preg_match('/^\d{8}$/', $value)) {
            $d = DateTimeImmutable::createFromFormat('!Ymd', substr($value, 0, 8), $defaults);
            if (!$d) {
                throw new InvalidArgumentException("Ungültiges Datum: $value");
            }
            return [$d->getTimestamp(), true];
        }
        if (!preg_match('/^(\d{8}T\d{6})(Z?)$/i', $value, $m)) {
            throw new InvalidArgumentException("Ungültige Zeit: $value");
        }
        $zone = $m[2] !== '' ? new DateTimeZone('UTC') : (self::zone($params['TZID'] ?? '') ?? $defaults);
        $d = DateTimeImmutable::createFromFormat('!Ymd\THis', strtoupper($m[1]), $zone);
        if (!$d) {
            throw new InvalidArgumentException("Ungültige Zeit: $value");
        }
        return [$d->getTimestamp(), false];
    }

    public static function zone(string $tzid): ?DateTimeZone
    {
        $tzid = trim($tzid);
        if ($tzid === '') {
            return null;
        }
        if (isset(self::WINDOWS_ZONES[$tzid])) {
            $tzid = self::WINDOWS_ZONES[$tzid];
        } elseif (preg_match('~([A-Z][A-Za-z_]+/[A-Z][A-Za-z_+-]+(?:/[A-Za-z_]+)?)$~', $tzid, $m)) {
            $tzid = $m[1];
        }
        try {
            return new DateTimeZone($tzid);
        } catch (Throwable) {
            return null;
        }
    }

    public static function duration(string $value): int
    {
        if (!preg_match('/^([+-])?P(?:(\d+)W)?(?:(\d+)D)?(?:T(?:(\d+)H)?(?:(\d+)M)?(?:(\d+)S)?)?$/', trim($value), $m)) {
            throw new InvalidArgumentException("Ungültige Dauer: $value");
        }
        $s = ((int) ($m[2] ?? 0)) * 604800 + ((int) ($m[3] ?? 0)) * 86400 + ((int) ($m[4] ?? 0)) * 3600
            + ((int) ($m[5] ?? 0)) * 60 + ((int) ($m[6] ?? 0));
        return ($m[1] ?? '') === '-' ? -$s : $s;
    }

    public static function text(string $s): string
    {
        $s = str_replace(["\r\n", "\r"], "\n", $s);
        return str_replace(['\\', ';', ',', "\n"], ['\\\\', '\;', '\,', '\n'], $s);
    }

    public static function read_text(string $s): string
    {
        return strtr($s, ['\\n' => "\n", '\\N' => "\n", '\\,' => ',', '\\;' => ';', '\\\\' => '\\']);
    }

    public static function fold(string $row): string
    {
        if (strlen($row) <= 75) {
            return $row;
        }
        $parts = [];
        $current = '';
        $limit = 75;
        foreach (mb_str_split($row) as $chars) {
            if (strlen($current) + strlen($chars) > $limit) {
                $parts[] = $current;
                $current = '';
                $limit = 74;
            }
            $current .= $chars;
        }
        $parts[] = $current;
        return implode("\r\n ", $parts);
    }

    public static function utc(int $ts): string
    {
        return gmdate('Ymd\THis\Z', $ts);
    }

    /** @param array{uid:string,start:int,end:int,title:string,description?:string,location?:string,method?:string,status?:string,sequence?:int} $t */
    public static function calendar(array $t): string
    {
        $line = [
            'BEGIN:VCALENDAR',
            'VERSION:2.0',
            'PRODID:-//PlanBar//DE',
            'CALSCALE:GREGORIAN',
        ];
        if (!empty($t['method'])) {
            $line[] = 'METHOD:' . $t['method'];
        }
        $line[] = 'BEGIN:VEVENT';
        $line[] = 'UID:' . $t['uid'];
        $line[] = 'DTSTAMP:' . self::utc(time());
        $line[] = 'DTSTART:' . self::utc($t['start']);
        $line[] = 'DTEND:' . self::utc($t['end']);
        $line[] = 'SUMMARY:' . self::text($t['title']);
        if (($t['description'] ?? '') !== '') {
            $line[] = 'DESCRIPTION:' . self::text($t['description']);
        }
        if (($t['location'] ?? '') !== '') {
            $line[] = 'LOCATION:' . self::text($t['location']);
        }
        $line[] = 'STATUS:' . ($t['status'] ?? 'CONFIRMED');
        $line[] = 'SEQUENCE:' . (int) ($t['sequence'] ?? 0);
        $line[] = 'TRANSP:OPAQUE';
        $line[] = 'END:VEVENT';
        $line[] = 'END:VCALENDAR';
        return implode("\r\n", array_map([self::class, 'fold'], $line)) . "\r\n";
    }
}
