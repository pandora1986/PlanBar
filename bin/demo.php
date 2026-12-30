<?php
declare(strict_types=1);

// Legt eine Beispiel-Aktion an (Staging/Test). Aufruf: php bin/demo.php [kalender-url]
// Zeitfenster: die nächsten drei Werktage ab übermorgen, 08:00–17:00 Uhr.

if (PHP_SAPI !== 'cli') {
    exit;
}
require __DIR__ . '/../src/bootstrap.php';

// Demo-Mitarbeiter (ohne Passwort – in der Nutzerverwaltung „Passwort zurücksetzen“, um sich anzumelden)
$user = User::byUsername('demo@example.invalid') ?? User::byUsername('demo');
$userId = $user ? (int) $user['id'] : Db::insert('users', [
    'username' => 'demo@example.invalid', 'name' => 'Demo Mitarbeiter', 'email' => 'demo@example.invalid',
    'password_hash' => '', 'must_change_password' => 1, 'active' => 1, 'created' => time(),
]);

// Kalender gehört ins Profil des Mitarbeiters
if (($argv[1] ?? '') !== '' && (string) Db::value('SELECT calendar_url FROM users WHERE id = ?', [$userId]) === '') {
    Db::update('users', $userId, ['calendar_url' => $argv[1]]);
}

if (Db::value('SELECT 1 FROM event_types WHERE slug = ?', ['demo'])) {
    Db::execute("UPDATE event_types SET user_id = ? WHERE slug = 'demo' AND user_id IS NULL", [$userId]);
    echo "Aktion „demo“ existiert bereits.\n";
    exit;
}

$day = (new DateTimeImmutable('today', tz()))->modify('+2 days');
$days = [];
while (count($days) < 3) {
    if ((int) $day->format('N') <= 5) {
        $days[] = $day->format('Y-m-d');
    }
    $day = $day->modify('+1 day');
}

Db::pdo()->beginTransaction();
$id = Db::insert('event_types', [
    'slug' => 'demo',
    'user_id' => $userId,
    'title' => 'Mietergespräch und Bestandsaufnahme',
    'intro' => "In der Wohnanlage Musterweg 1 führen wir Mietergespräche und eine Bestandsaufnahme der Wohnungen durch. "
        . "Das Gespräch dauert etwa 30 bis 45 Minuten und findet in Ihrer Wohnung statt.\n\nBitte wählen Sie einen passenden Termin.",
    'location' => 'In Ihrer Wohnung, Musterweg 1, 12345 Musterstadt',
    'duration' => 45,
    'interval' => 45,
    'buffer' => 0,
    'lead_time' => 12,
    'seats' => 1,
    'cancel_hours' => 24,
    'calendar_mode' => 'profile',
    'notification' => 'verwaltung@example.invalid',
    'confirmation' => 'Bitte halten Sie Ihren Mietvertrag bereit.',
    'active' => 1,
    'created' => time(),
]);
Db::insert('time_windows', ['event_type_id' => $id, 'date_from' => $days[0], 'date_to' => $days[2], 'time_from' => '08:00', 'time_to' => '17:00', 'weekdays' => '12345']);
$fields = [
    ['questions', 'options', 'Worum geht es bei Ihrem Termin?', "Mietergespräch und Bestandsaufnahme der Wohnung\nFolgetermin / Zweitgespräch", 1, ''],
    ['data', 'text', 'Wohnungsnummer bzw. Lage', '', 1, 'z. B. „3. OG links“ oder „Whg. 12“'],
    ['data', 'tel', 'Telefonnummer', '', 1, 'Für Rückfragen zum Termin.'],
    ['data', 'textarea', 'Anmerkungen', '', 0, ''],
];
foreach ($fields as $i => [$step, $type, $label, $opt, $required, $note]) {
    Db::insert('fields', ['event_type_id' => $id, 'sort_order' => ($i + 1) * 10, 'step' => $step, 'type' => $type,
        'label' => $label, 'options' => $opt, 'required' => $required, 'note' => $note]);
}
if (setting('company') === '') {
    set_setting('company', 'Muster Hausverwaltung GmbH');
    set_setting('contact_note', 'Telefonische Terminvereinbarung: 0123 456789 (Mo–Do 9–17 Uhr)');
}
Db::pdo()->commit();
echo "Aktion „demo“ angelegt: " . implode(', ', $days) . ", 08:00–17:00 Uhr\n";
