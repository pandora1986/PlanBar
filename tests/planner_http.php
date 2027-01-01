<?php
declare(strict_types=1);

// Terminplaner im Browser-Ablauf: anmelden, Veranstaltung öffnen, Design-Vorlage wählen, das Formular mit genau den
// Feldnamen aus dem HTML abschicken, danach die öffentliche Seite prüfen.

$tmp = sys_get_temp_dir() . '/pb-http-' . bin2hex(random_bytes(4));
mkdir($tmp);
$socket = stream_socket_server('tcp://127.0.0.1:0');
$port = (int) substr(strrchr(stream_socket_get_name($socket, false), ':'), 1);
fclose($socket);
$base = "http://127.0.0.1:$port";
file_put_contents("$tmp/config.php", '<?php return ' . var_export(['secret_key' => 'x', 'data_dir' => $tmp, 'base_url' => $base], true) . ';');
putenv("PB_CONFIG=$tmp/config.php");
require __DIR__ . '/../src/bootstrap.php';

$errors = 0;
function check(string $name, mixed $actual, mixed $expected): void
{
    global $errors;
    if ($actual !== $expected) {
        $errors++;
        echo "✗ Terminplaner: $name\n  erwartet: " . var_export($expected, true) . "\n  erhalten: " . var_export($actual, true) . "\n";
    }
}

$user = Db::insert('users', ['username' => 'p@example.invalid', 'name' => 'Planerin', 'email' => 'p@example.invalid',
    'password_hash' => password_hash('geheim-123', PASSWORD_DEFAULT), 'must_change_password' => 0, 'created' => time()]);
[$design] = Templates::normalize(['name' => 'Hausdesign', 'logo_url' => 'https://example.invalid/hauslogo.png']);
$template = Db::insert('templates', ['name' => 'Hausdesign', 'data' => json_encode($design), 'created' => time()]);
$start = time() + 7 * 86400;
$day = local($start)->setTime(19, 0)->getTimestamp();
$event = Db::insert('event_types', ['slug' => 'seminar-test', 'title' => 'Seminar Test', 'duration' => 120, 'interval' => 120, 'seats' => 5,
    'active' => 1, 'kind' => 'event', 'user_id' => $user, 'created' => time()]);
Db::insert('events', ['event_type_id' => $event, 'status' => 'published', 'category' => 'Seminar', 'start' => $day, 'end' => $day + 7200,
    'capacity' => 5, 'max_persons' => 3, 'price_cents' => 0, 'updated' => time()]);

$server = proc_open([PHP_BINARY, '-S', "127.0.0.1:$port", '-t', __DIR__ . '/../public'], [1 => ['file', "$tmp/server.log", 'a'], 2 => ['file', "$tmp/server.log", 'a']], $pipes);
register_shutdown_function(function () use ($tmp, $server) {
    proc_terminate($server);
    exec('rm -rf ' . escapeshellarg($tmp));
});
for ($i = 0; $i < 50 && !($c = @fsockopen('127.0.0.1', $port)); $i++) {
    usleep(100000);
}

$curl = curl_init();
curl_setopt_array($curl, [CURLOPT_RETURNTRANSFER => true, CURLOPT_FOLLOWLOCATION => true, CURLOPT_COOKIEFILE => '', CURLOPT_TIMEOUT => 10]);
$request = function (string $path, ?array $data = null) use ($curl, $base): DOMXPath {
    curl_setopt($curl, CURLOPT_URL, $base . $path);
    $data === null ? curl_setopt($curl, CURLOPT_HTTPGET, true) : curl_setopt($curl, CURLOPT_POSTFIELDS, http_build_query($data));
    $dom = new DOMDocument();
    @$dom->loadHTML('<?xml encoding="utf-8"?>' . curl_exec($curl));
    return new DOMXPath($dom);
};
$formData = function (DOMXPath $page, string $marker): array {
    $form = $page->query("//form[.//*[$marker]]")->item(0);
    $pairs = [];
    foreach ($form ? $page->query('.//input[@name]|.//textarea[@name]|.//select[@name]', $form) : [] as $f) {
        $type = $f->getAttribute('type');
        if (in_array($type, ['submit', 'file'], true) || $f->hasAttribute('disabled') || (in_array($type, ['checkbox', 'radio'], true) && !$f->hasAttribute('checked'))) {
            continue;
        }
        $value = $f->nodeName === 'textarea' ? $f->textContent : $f->getAttribute('value');
        if ($f->nodeName === 'select') {
            $option = $page->query('.//option[@selected]', $f)->item(0) ?? $page->query('.//option', $f)->item(0);
            $value = $option ? $option->getAttribute('value') : '';
        }
        $pairs[] = [$f->getAttribute('name'), $value];
    }
    parse_str(implode('&', array_map(fn ($p) => urlencode($p[0]) . '=' . urlencode($p[1]), $pairs)), $data);
    return $data;
};

$login = $formData($request('/planer/'), "@name='password'");
$request('/planer/?s=login', ['user' => 'p@example.invalid', 'password' => 'geheim-123'] + $login);

$url = "/planer/?s=event&id=$event";
$page = $request($url);
$select = $page->query("//select[@id='template_id']")->item(0);
check('Auswahl „Design der Buchungsseite“ vorhanden', $select !== null, true);
if ($select) {
    $page->query(".//option[@value='$template']", $select)->item(0)?->setAttribute('selected', 'selected');
    $page->query(".//option[@value='']", $select)->item(0)?->removeAttribute('selected');
    $saved = $request($url, $formData($page, "@id='template_id'") + ['save' => '1']);
    check('Vorlage gespeichert', (int) Db::value('SELECT template_id FROM event_types WHERE id = ?', [$event]), $template);
    check('Vorlage nach dem Speichern ausgewählt', $saved->query("//select[@id='template_id']/option[@selected]")->item(0)?->getAttribute('value'), (string) $template);
    check('öffentliche Seite zeigt das Logo der Vorlage', $request('/index.php?a=seminar-test')->query("//img[@class='logo']")->item(0)?->getAttribute('src'), 'https://example.invalid/hauslogo.png');
    $request($url, $formData($request($url), "@id='template_id'") + ['save' => '1']);
    check('Vorlage bleibt beim nächsten Speichern erhalten', (int) Db::value('SELECT template_id FROM event_types WHERE id = ?', [$event]), $template);
}
exit($errors ? 1 : 0);
