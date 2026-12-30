<?php
declare(strict_types=1);

final class StripeError extends RuntimeException
{
}

/**
 * Stripe-API (Checkout Sessions, Erstattungen) ohne SDK. Formularkodierte Anfragen, feste API-Version,
 * damit eine Umstellung im Stripe-Dashboard das Verhalten nicht ändert.
 */
final class Stripe
{
    public const API_VERSION = '2026-06-24.dahlia';
    /** Zeitfenster für die Signatur eines Webhooks */
    public const TOLERANCE = 300;

    public function __construct(private string $key, private string $apiUrl = 'https://api.stripe.com/v1')
    {
        $this->apiUrl = rtrim($apiUrl, '/');
    }

    public static function isTestKey(string $key): bool
    {
        return (bool) preg_match('/^(sk|rk)_test_/', $key);
    }

    public static function isRestrictedKey(string $key): bool
    {
        return str_starts_with($key, 'rk_');
    }

    public static function looksValid(string $key): bool
    {
        return (bool) preg_match('/^(sk|rk)_(test|live)_[0-9A-Za-z]{20,}$/', $key);
    }

    /**
     * @param array<string,mixed> $params
     * @return array<string,mixed>
     */
    public function call(string $method, string $path, array $params = [], string $idempotencyKey = ''): array
    {
        $headers = [
            'Authorization' => 'Bearer ' . $this->key,
            'Stripe-Version' => self::API_VERSION,
        ];
        $url = $this->apiUrl . $path;
        $body = null;
        if ($method === 'GET') {
            $url .= $params ? '?' . http_build_query($params) : '';
        } else {
            $headers['Content-Type'] = 'application/x-www-form-urlencoded';
            $body = http_build_query($params);
            if ($idempotencyKey !== '') {
                $headers['Idempotency-Key'] = $idempotencyKey;
            }
        }
        [$status, $response] = Http::request($method, $url, $headers, $body);
        $data = json_decode($response, true);
        if (!is_array($data)) {
            throw new StripeError("Stripe: unerwartete Antwort (HTTP $status)");
        }
        if ($status >= 400) {
            $message = (string) ($data['error']['message'] ?? 'unbekannter Fehler');
            throw new StripeError("Stripe: $message (HTTP $status)");
        }
        return $data;
    }

    /**
     * Lesender Verbindungstest, den auch ein eingeschränkter Schlüssel mit dem Recht „Checkout Sessions“ darf
     * (GET /balance bräuchte zusätzlich das Recht „Balance“).
     */
    public function check(): void
    {
        $this->call('GET', '/checkout/sessions', ['limit' => 1]);
    }

    /**
     * Checkout-Sitzung für eine Anmeldung. Die Zahlarten kommen aus dem Stripe-Dashboard (keine feste Liste).
     * @return array<string,mixed>
     */
    public function createSession(array $p): array
    {
        return $this->call('POST', '/checkout/sessions', [
            'mode' => 'payment',
            'line_items' => [[
                'price_data' => [
                    'currency' => 'eur',
                    'unit_amount' => $p['unit_cents'],
                    'product_data' => ['name' => $p['name']],
                ],
                'quantity' => $p['quantity'],
            ]],
            'customer_email' => $p['email'],
            'client_reference_id' => (string) $p['booking_id'],
            'metadata' => ['booking' => (string) $p['booking_id'], 'event_type' => (string) $p['event_type_id'], 'planbar' => '1'],
            'payment_intent_data' => ['metadata' => ['booking' => (string) $p['booking_id']], 'description' => $p['name']],
            'expires_at' => $p['expires'],
            'locale' => 'de',
            'success_url' => $p['success_url'],
            'cancel_url' => $p['cancel_url'],
        ], 'planbar-session-' . $p['uid']);
    }

    /** @return array<string,mixed> */
    public function session(string $id): array
    {
        return $this->call('GET', '/checkout/sessions/' . rawurlencode($id));
    }

    /** @return array<string,mixed> */
    public function expire(string $id): array
    {
        return $this->call('POST', '/checkout/sessions/' . rawurlencode($id) . '/expire');
    }

    /** @return array<string,mixed> */
    public function refund(string $paymentIntent, int $cents, string $idempotencyKey): array
    {
        return $this->call('POST', '/refunds', ['payment_intent' => $paymentIntent, 'amount' => $cents, 'metadata' => ['planbar' => '1']], $idempotencyKey);
    }

    /**
     * Prüft die Kopfzeile Stripe-Signature (t=…,v1=…) eines Webhooks: HMAC-SHA256 über „t.Body“ mit dem whsec_-Geheimnis.
     */
    public static function verifySignature(string $payload, string $header, string $secret, ?int $now = null, int $tolerance = self::TOLERANCE): bool
    {
        if ($secret === '' || $header === '') {
            return false;
        }
        $t = null;
        $signatures = [];
        foreach (explode(',', $header) as $part) {
            [$k, $v] = array_pad(explode('=', trim($part), 2), 2, '');
            if ($k === 't' && ctype_digit($v)) {
                $t = (int) $v;
            } elseif ($k === 'v1') {
                $signatures[] = $v;
            }
        }
        if ($t === null || !$signatures || abs(($now ?? time()) - $t) > $tolerance) {
            return false;
        }
        $expected = hash_hmac('sha256', $t . '.' . $payload, $secret);
        foreach ($signatures as $sig) {
            if (hash_equals($expected, $sig)) {
                return true;
            }
        }
        return false;
    }

    /** Kopfzeile wie von Stripe, für Tests. */
    public static function signatureHeader(string $payload, string $secret, int $t): string
    {
        return 't=' . $t . ',v1=' . hash_hmac('sha256', $t . '.' . $payload, $secret);
    }
}
