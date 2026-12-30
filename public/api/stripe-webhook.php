<?php
declare(strict_types=1);

/*
 * Webhook von Stripe: POST /api/stripe-webhook.php
 * Im Stripe-Dashboard (Entwickler → Webhooks) mit den Ereignissen checkout.session.completed, checkout.session.expired,
 * checkout.session.async_payment_succeeded, checkout.session.async_payment_failed und charge.refunded anlegen,
 * das Geheimnis (whsec_…) in der Nutzerverwaltung unter Einstellungen → Zahlung und Rechnung eintragen.
 */
require __DIR__ . '/../../src/bootstrap.php';

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    http_response_code(405);
    exit('{"error":"nur POST"}');
}
$secret = Payments::secret('stripe_webhook_secret');
if ($secret === '') {
    http_response_code(503);
    exit('{"error":"Webhook nicht eingerichtet"}');
}
$payload = (string) file_get_contents('php://input');
if (strlen($payload) > 512 * 1024 || !Stripe::verifySignature($payload, (string) ($_SERVER['HTTP_STRIPE_SIGNATURE'] ?? ''), $secret)) {
    http_response_code(400);
    exit('{"error":"Signatur ungültig"}');
}
$event = json_decode($payload, true);
if (!is_array($event)) {
    http_response_code(400);
    exit('{"error":"kein JSON"}');
}
try {
    $result = Payments::handleWebhook($event);
} catch (Throwable $e) {
    log_error('Stripe-Webhook ' . ($event['type'] ?? '?') . ': ' . $e->getMessage());
    http_response_code(500); // Stripe wiederholt das Ereignis
    exit('{"error":"Verarbeitung fehlgeschlagen"}');
}
echo json_encode(['ok' => true, 'result' => $result]);
