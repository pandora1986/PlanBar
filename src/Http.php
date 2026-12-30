<?php
declare(strict_types=1);

/** Kleine HTTP-Schicht für Stripe und sevDesk. In Tests ersetzt Http::$transport den echten Aufruf. */
final class Http
{
    /** @var (callable(string, string, array<string,string>, ?string): array{0:int,1:string})|null */
    public static $transport = null;

    /**
     * @param array<string,string> $headers
     * @return array{0:int,1:string} [HTTP-Status, Antwort]
     */
    public static function request(string $method, string $url, array $headers = [], ?string $body = null, int $timeout = 30): array
    {
        if (self::$transport !== null) {
            return (self::$transport)($method, $url, $headers, $body);
        }
        $ch = curl_init($url);
        $lines = [];
        foreach ($headers as $k => $v) {
            $lines[] = "$k: $v";
        }
        curl_setopt_array($ch, [
            CURLOPT_CUSTOMREQUEST => $method,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_HTTPHEADER => $lines,
            CURLOPT_CONNECTTIMEOUT => 10,
            CURLOPT_TIMEOUT => $timeout,
            CURLOPT_USERAGENT => 'PlanBar/' . PB_VERSION,
        ]);
        if ($body !== null) {
            curl_setopt($ch, CURLOPT_POSTFIELDS, $body);
        }
        $response = curl_exec($ch);
        if ($response === false) {
            $error = curl_error($ch);
            throw new RuntimeException('Verbindung fehlgeschlagen: ' . $error);
        }
        return [(int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE), (string) $response];
    }
}
