<?php
/*
 * Staubsauger-Push – Backend
 * Voraussetzungen: PHP 7.4+, Erweiterungen openssl + curl, HTTPS.
 * Keine Composer-Abhängigkeiten. Push wird ohne Payload gesendet
 * (nur VAPID-signiert); der Service Worker holt die Nachricht danach hier ab.
 */

// ---- Konfiguration ---------------------------------------------------------
// Datenverzeichnis – am besten AUSSERHALB des Webroots, z. B. '/var/lib/staubsauger'
const DATA_DIR = __DIR__ . '/data';
// Kontakt-Angabe für die Push-Dienste (Google/Mozilla/Apple), steht nur im signierten
// Push-Token. Standard: die eigene Website-URL – eine Mail-Adresse ist nicht nötig.
// Optional überschreiben, z. B. 'mailto:du@example.com' oder 'https://deine-domain.de'.
const VAPID_SUBJECT = '';
const MAX_TEXT = 200;
const MAX_FROM = 40;
const MAX_HISTORY = 50;
// ---------------------------------------------------------------------------

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

function fail(int $code, string $msg): void {
    http_response_code($code);
    echo json_encode(['error' => $msg]);
    exit;
}

function b64u(string $s): string { return rtrim(strtr(base64_encode($s), '+/', '-_'), '='); }

function initDataDir(): void {
    foreach ([DATA_DIR, DATA_DIR . '/devices', DATA_DIR . '/endpoints'] as $d) {
        if (!is_dir($d) && !mkdir($d, 0700, true)) fail(500, 'Datenverzeichnis nicht beschreibbar');
    }
    // Schutz für Apache, falls DATA_DIR im Webroot liegt
    if (!file_exists(DATA_DIR . '/.htaccess')) {
        file_put_contents(DATA_DIR . '/.htaccess', "Require all denied\nDeny from all\n");
    }
}

// ---- VAPID -----------------------------------------------------------------
function vapidKeys(): array {
    $f = DATA_DIR . '/vapid.json';
    if (file_exists($f)) return json_decode(file_get_contents($f), true);
    $key = openssl_pkey_new(['curve_name' => 'prime256v1', 'private_key_type' => OPENSSL_KEYTYPE_EC]);
    if (!$key) fail(500, 'Konnte VAPID-Schlüssel nicht erzeugen (openssl?)');
    openssl_pkey_export($key, $pem);
    $det = openssl_pkey_get_details($key);
    $pub = "\x04" . str_pad($det['ec']['x'], 32, "\0", STR_PAD_LEFT)
                  . str_pad($det['ec']['y'], 32, "\0", STR_PAD_LEFT);
    $v = ['pem' => $pem, 'pub' => b64u($pub)];
    file_put_contents($f, json_encode($v), LOCK_EX);
    chmod($f, 0600);
    return $v;
}

// openssl liefert ECDSA-Signaturen DER-kodiert, JWT (ES256) braucht r||s roh.
function derToRaw(string $der): string {
    $pos = 2;
    if (ord($der[1]) & 0x80) $pos += ord($der[1]) & 0x7f;
    $out = '';
    for ($i = 0; $i < 2; $i++) {
        if (ord($der[$pos]) !== 0x02) fail(500, 'Ungültige Signatur');
        $len = ord($der[$pos + 1]);
        $int = ltrim(substr($der, $pos + 2, $len), "\0");
        $out .= str_pad($int, 32, "\0", STR_PAD_LEFT);
        $pos += 2 + $len;
    }
    return $out;
}

function vapidJwt(string $endpoint): string {
    $v = vapidKeys();
    $u = parse_url($endpoint);
    $flags = JSON_UNESCAPED_SLASHES;
    $h = b64u(json_encode(['typ' => 'JWT', 'alg' => 'ES256'], $flags));
    $p = b64u(json_encode([
        'aud' => $u['scheme'] . '://' . $u['host'],
        'exp' => time() + 12 * 3600,
        'sub' => VAPID_SUBJECT !== '' ? VAPID_SUBJECT : 'https://' . preg_replace('/[^a-z0-9.\-:]/i', '', $_SERVER['HTTP_HOST'] ?? 'localhost'),
    ], $flags));
    openssl_sign("$h.$p", $sig, $v['pem'], OPENSSL_ALGO_SHA256);
    return "$h.$p." . b64u(derToRaw($sig));
}

function sendPush(string $endpoint): int {
    $v = vapidKeys();
    $ch = curl_init($endpoint);
    curl_setopt_array($ch, [
        CURLOPT_POST => true,
        CURLOPT_POSTFIELDS => '',
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT => 10,
        CURLOPT_HTTPHEADER => [
            'TTL: 86400',
            'Urgency: high',
            'Content-Length: 0',
            'Authorization: vapid t=' . vapidJwt($endpoint) . ', k=' . $v['pub'],
        ],
    ]);
    curl_exec($ch);
    $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);
    return $code;
}

// ---- Speicher --------------------------------------------------------------
function validId(?string $id): string {
    if (!is_string($id) || !preg_match('/^[a-f0-9]{32}$/', $id)) fail(400, 'Ungültige ID');
    return $id;
}

function devicePath(string $id): string { return DATA_DIR . "/devices/$id.json"; }

/** Gerät gesperrt laden, $fn darf es ändern; Rückgabe von $fn wird durchgereicht. */
function withDevice(string $id, callable $fn) {
    $path = devicePath($id);
    if (!file_exists($path)) fail(404, 'Unbekannter Staubsauger');
    $fh = fopen($path, 'c+');
    flock($fh, LOCK_EX);
    $dev = json_decode(stream_get_contents($fh), true);
    $result = $fn($dev);
    ftruncate($fh, 0);
    rewind($fh);
    fwrite($fh, json_encode($dev, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
    flock($fh, LOCK_UN);
    fclose($fh);
    return $result;
}

function readDevice(string $id): array {
    $path = devicePath($id);
    if (!file_exists($path)) fail(404, 'Unbekannter Staubsauger');
    return json_decode(file_get_contents($path), true);
}

function checkKey(array $dev, $key): void {
    if (!is_string($key) || !hash_equals($dev['key'], $key)) fail(403, 'Falscher Schlüssel');
}

function validSubscription($sub): array {
    if (!is_array($sub) || empty($sub['endpoint']) || !is_string($sub['endpoint'])
        || !preg_match('#^https://#', $sub['endpoint'])) fail(400, 'Ungültiges Push-Abo');
    return ['endpoint' => $sub['endpoint']];
}

function linkEndpoint(string $endpoint, string $id): void {
    file_put_contents(DATA_DIR . '/endpoints/' . hash('sha256', $endpoint), $id, LOCK_EX);
}

function cleanText($s, int $max): string {
    $s = trim(preg_replace('/\s+/u', ' ', (string)$s));
    return mb_substr($s, 0, $max);
}

// ---- Routing ---------------------------------------------------------------
initDataDir();
$action = $_GET['action'] ?? '';
$in = json_decode(file_get_contents('php://input') ?: '{}', true) ?: [];

switch ($action) {

case 'config':
    echo json_encode(['publicKey' => vapidKeys()['pub']]);
    break;

case 'register': {
    $name = cleanText($in['name'] ?? '', 60) ?: 'Staubsauger';
    $sub = validSubscription($in['subscription'] ?? null);
    $id = bin2hex(random_bytes(16));
    $key = bin2hex(random_bytes(16));
    $dev = ['id' => $id, 'key' => $key, 'name' => $name, 'created' => time(),
            'subscription' => $sub, 'messages' => []];
    file_put_contents(devicePath($id), json_encode($dev, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), LOCK_EX);
    linkEndpoint($sub['endpoint'], $id);
    echo json_encode(['id' => $id, 'key' => $key, 'name' => $name]);
    break;
}

case 'update': {   // Push-Abo erneuern / umbenennen (nur Besitzer)
    $id = validId($in['id'] ?? null);
    $out = withDevice($id, function (&$dev) use ($in) {
        checkKey($dev, $in['key'] ?? null);
        if (isset($in['name'])) $dev['name'] = cleanText($in['name'], 60) ?: $dev['name'];
        if (isset($in['subscription'])) {
            $dev['subscription'] = validSubscription($in['subscription']);
            linkEndpoint($dev['subscription']['endpoint'], $dev['id']);
        }
        return ['name' => $dev['name']];
    });
    echo json_encode($out);
    break;
}

case 'info': {     // für die Beauftragten: nur der Name
    $dev = readDevice(validId($_GET['id'] ?? null));
    echo json_encode(['name' => $dev['name']]);
    break;
}

case 'command': {
    $id = validId($in['id'] ?? null);
    $text = cleanText($in['text'] ?? '', MAX_TEXT);
    if ($text === '') fail(400, 'Kein Auftrag');
    $from = cleanText($in['from'] ?? '', MAX_FROM);
    $endpoint = withDevice($id, function (&$dev) use ($text, $from) {
        $dev['messages'][] = ['id' => bin2hex(random_bytes(6)), 'text' => $text, 'from' => $from,
                              'ts' => time(), 'delivered' => false];
        $dev['messages'] = array_slice($dev['messages'], -MAX_HISTORY);
        return $dev['subscription']['endpoint'] ?? null;
    });
    $status = $endpoint ? sendPush($endpoint) : 0;
    $ok = $status >= 200 && $status < 300;
    $resp = ['ok' => $ok, 'pushStatus' => $status];
    if (in_array($status, [404, 410], true)) $resp['hint'] = 'Push-Abo abgelaufen – der Staubsauger muss die Seite einmal öffnen.';
    echo json_encode($resp);
    break;
}

case 'pending': {  // vom Service Worker: neue Aufträge abholen
    $endpoint = $in['endpoint'] ?? '';
    if (!is_string($endpoint) || $endpoint === '') fail(400, 'Kein Endpoint');
    $f = DATA_DIR . '/endpoints/' . hash('sha256', $endpoint);
    if (!file_exists($f)) fail(404, 'Unbekanntes Abo');
    $id = validId(trim(file_get_contents($f)));
    $out = withDevice($id, function (&$dev) {
        $new = [];
        foreach ($dev['messages'] as &$m) {
            if (!$m['delivered']) { $new[] = $m; $m['delivered'] = true; }
        }
        return ['name' => $dev['name'], 'messages' => $new];
    });
    echo json_encode($out, JSON_UNESCAPED_UNICODE);
    break;
}

case 'history': {  // für den Staubsauger selbst
    $id = validId($in['id'] ?? null);
    $dev = readDevice($id);
    checkKey($dev, $in['key'] ?? null);
    echo json_encode(['name' => $dev['name'], 'messages' => array_reverse($dev['messages'])], JSON_UNESCAPED_UNICODE);
    break;
}

default:
    fail(400, 'Unbekannte Aktion');
}
