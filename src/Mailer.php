<?php
declare(strict_types=1);

/**
 * Mailversand ohne Abhängigkeiten.
 * - testmodus = true: Mail wird nur als .eml unter var/mails/ abgelegt (Staging, Tests).
 * - smtp_host gesetzt: Versand per SMTP (STARTTLS oder SSL, AUTH LOGIN).
 * - sonst: PHP mail() (funktioniert auf Hetzner-Webhosting).
 */
final class Mailer
{
    /**
     * @param list<array{name:string,typ:string,inhalt:string}> $anhaenge
     */
    public static function send(string $to, string $subject, string $text, array $attachments = [], ?string $replyTo = null): void
    {
        $m = config()['mail'];
        if (!filter_var($to, FILTER_VALIDATE_EMAIL)) {
            throw new InvalidArgumentException("Ungültige Empfängeradresse: $to");
        }
        $sender = (string) $m['sender'];
        $senderName = setting('company', (string) $m['sender_name']);
        $domain = substr(strrchr($sender, '@') ?: '@localhost', 1);

        $header = [
            'Date' => date(DATE_RFC2822),
            'From' => self::address($sender, $senderName),
            'To' => $to,
            'Subject' => self::encode($subject),
            'Message-ID' => '<' . bin2hex(random_bytes(12)) . '@' . $domain . '>',
            'MIME-Version' => '1.0',
            'Auto-Submitted' => 'auto-generated',
        ];
        if ($replyTo && filter_var($replyTo, FILTER_VALIDATE_EMAIL)) {
            $header['Reply-To'] = $replyTo;
        }

        $textPart = "Content-Type: text/plain; charset=UTF-8\r\nContent-Transfer-Encoding: quoted-printable\r\n\r\n"
            . quoted_printable_encode(str_replace(["\r\n", "\n"], ["\n", "\r\n"], $text));
        if ($attachments) {
            $limit = 'tb-' . bin2hex(random_bytes(8));
            $header['Content-Type'] = 'multipart/mixed; boundary="' . $limit . '"';
            $body = "--$limit\r\n$textPart\r\n";
            foreach ($attachments as $a) {
                $body .= "--$limit\r\nContent-Type: {$a['type']}; name=\"{$a['name']}\"\r\n"
                    . "Content-Disposition: attachment; filename=\"{$a['name']}\"\r\nContent-Transfer-Encoding: base64\r\n\r\n"
                    . chunk_split(base64_encode($a['content'])) . "\r\n";
            }
            $body .= "--$limit--\r\n";
        } else {
            [$k, $body] = explode("\r\n\r\n", $textPart, 2);
            foreach (explode("\r\n", $k) as $row) {
                [$n, $v] = explode(': ', $row, 2);
                $header[$n] = $v;
            }
        }

        if (!empty($m['test_mode'])) {
            self::store($header, $body);
            return;
        }
        if (trim((string) $m['smtp_host']) !== '') {
            self::smtp($m, $sender, $to, $header, $body);
            return;
        }
        $extra = $header;
        unset($extra['To'], $extra['Subject']);
        $headerText = implode("\r\n", array_map(fn ($n, $v) => "$n: $v", array_keys($extra), $extra));
        if (!mail($to, $header['Subject'], $body, $headerText, '-f' . $sender)) {
            throw new RuntimeException('mail() ist fehlgeschlagen.');
        }
    }

    private static function address(string $mail, string $name): string
    {
        return $name !== '' ? self::encode($name) . ' <' . $mail . '>' : $mail;
    }

    private static function encode(string $s): string
    {
        $s = str_replace(["\r", "\n"], ' ', $s);
        return preg_match('/[^\x20-\x7e]/', $s) ? mb_encode_mimeheader($s, 'UTF-8', 'B', "\r\n") : $s;
    }

    private static function store(array $header, string $body): void
    {
        $dir = config()['data_dir'] . '/mails';
        if (!is_dir($dir)) {
            mkdir($dir, 0770, true);
        }
        $content = implode("\r\n", array_map(fn ($n, $v) => "$n: $v", array_keys($header), $header)) . "\r\n\r\n" . $body;
        file_put_contents($dir . '/' . date('Ymd-His') . '-' . bin2hex(random_bytes(3)) . '.eml', $content);
        // höchstens 200 Mails aufbewahren
        $files = glob($dir . '/*.eml') ?: [];
        sort($files);
        foreach (array_slice($files, 0, max(0, count($files) - 200)) as $old) {
            @unlink($old);
        }
    }

    private static function smtp(array $m, string $from, string $to, array $header, string $body): void
    {
        $security = strtolower((string) $m['smtp_security']);
        $host = (string) $m['smtp_host'];
        $port = (int) $m['smtp_port'];
        $target = ($security === 'ssl' ? 'ssl://' : 'tcp://') . $host . ':' . $port;
        $context = stream_context_create(['ssl' => ['peer_name' => $host, 'verify_peer' => true]]);
        $s = @stream_socket_client($target, $errno, $errstr, 10, STREAM_CLIENT_CONNECT, $context);
        if (!$s) {
            throw new RuntimeException("SMTP-Verbindung zu $host:$port fehlgeschlagen: $errstr");
        }
        stream_set_timeout($s, 20);
        $command = function (?string $row, array $expected) use ($s): string {
            if ($row !== null) {
                fwrite($s, $row . "\r\n");
            }
            $reply = '';
            while (($l = fgets($s, 1024)) !== false) {
                $reply .= $l;
                if (strlen($l) < 4 || $l[3] !== '-') {
                    break;
                }
            }
            $code = (int) substr($reply, 0, 3);
            if (!in_array($code, $expected, true)) {
                $commandText = $row !== null && str_starts_with($row, 'AUTH') ? 'AUTH' : (string) $row;
                throw new RuntimeException('SMTP-Fehler bei „' . substr($commandText, 0, 20) . '“: ' . trim($reply));
            }
            return $reply;
        };
        try {
            $me = gethostname() ?: 'localhost';
            $command(null, [220]);
            $ehlo = $command('EHLO ' . $me, [250]);
            if ($security === 'tls') {
                $command('STARTTLS', [220]);
                if (!stream_socket_enable_crypto($s, true, STREAM_CRYPTO_METHOD_TLSv1_2_CLIENT | STREAM_CRYPTO_METHOD_TLSv1_3_CLIENT)) {
                    throw new RuntimeException('STARTTLS fehlgeschlagen.');
                }
                $ehlo = $command('EHLO ' . $me, [250]);
            }
            if ((string) $m['smtp_user'] !== '') {
                $command('AUTH LOGIN', [334]);
                $command(base64_encode((string) $m['smtp_user']), [334]);
                $command(base64_encode((string) $m['smtp_password']), [235]);
            }
            $command('MAIL FROM:<' . $from . '>', [250]);
            $command('RCPT TO:<' . $to . '>', [250, 251]);
            $command('DATA', [354]);
            $data = implode("\r\n", array_map(fn ($n, $v) => "$n: $v", array_keys($header), $header)) . "\r\n\r\n" . $body;
            $data = preg_replace('/^\./m', '..', str_replace(["\r\n", "\n"], ["\n", "\r\n"], $data));
            $command($data . "\r\n.", [250]);
            $command('QUIT', [221]);
        } finally {
            fclose($s);
        }
    }
}
