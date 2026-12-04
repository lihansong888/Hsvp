<?php
declare(strict_types=1);

/**
 * HS飞速 private-network device provisioning API.
 * PHP 8.1+ with PDO_SQLite. HTTPS must be enforced by the web server.
 *
 * Required environment:
 *   HSVP_DB_PATH=/absolute/path/outside-web-root/hsvp.sqlite
 *   HSVP_ADMIN_TOKEN=<long-random-secret>
 */

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
header('X-Content-Type-Options: nosniff');

function reply(int $status, array $body): never {
    http_response_code($status);
    echo json_encode($body, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}
function body(): array {
    $raw = file_get_contents('php://input');
    $data = json_decode($raw ?: '{}', true);
    if (!is_array($data)) reply(400, ['error' => 'invalid_json']);
    return $data;
}
function bearer(): string {
    $header = $_SERVER['HTTP_AUTHORIZATION'] ?? '';
    return preg_match('/^Bearer\s+(.+)$/i', $header, $m) ? trim($m[1]) : '';
}
function uuid(): string {
    $b = random_bytes(16);
    $b[6] = chr((ord($b[6]) & 0x0f) | 0x40);
    $b[8] = chr((ord($b[8]) & 0x3f) | 0x80);
    $h = bin2hex($b);
    return substr($h,0,8).'-'.substr($h,8,4).'-'.substr($h,12,4).'-'.substr($h,16,4).'-'.substr($h,20);
}
function db(): PDO {
    static $pdo = null;
    if ($pdo instanceof PDO) return $pdo;
    $path = getenv('HSVP_DB_PATH') ?: dirname(__DIR__) . '/data/hsvp.sqlite';
    $dir = dirname($path);
    if (!is_dir($dir) && !mkdir($dir, 0700, true)) reply(500, ['error'=>'storage_unavailable']);
    $pdo = new PDO('sqlite:' . $path, null, null, [PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);
    $pdo->exec('PRAGMA journal_mode=WAL');
    $pdo->exec('CREATE TABLE IF NOT EXISTS devices (
        id TEXT PRIMARY KEY, public_key TEXT NOT NULL, fingerprint TEXT NOT NULL,
        display_name TEXT NOT NULL, platform TEXT NOT NULL, token_hash TEXT NOT NULL,
        status TEXT NOT NULL DEFAULT "pending", config_json TEXT,
        created_at TEXT NOT NULL, updated_at TEXT NOT NULL
    )');
    $pdo->exec('CREATE UNIQUE INDEX IF NOT EXISTS idx_devices_public_key ON devices(public_key)');
    return $pdo;
}
function device(): array {
    $token = bearer();
    if ($token === '') reply(401, ['error'=>'device_token_required']);
    $q = db()->prepare('SELECT * FROM devices WHERE token_hash = ? LIMIT 1');
    $q->execute([hash('sha256', $token)]);
    $row = $q->fetch(PDO::FETCH_ASSOC);
    if (!$row) reply(401, ['error'=>'invalid_device_token']);
    return $row;
}
function admin(): void {
    $expected = getenv('HSVP_ADMIN_TOKEN') ?: '';
    if ($expected === '' || !hash_equals($expected, bearer())) reply(403, ['error'=>'admin_forbidden']);
}
function one_line(string $v, int $max=512): bool {
    return $v !== '' && strlen($v) <= $max && !str_contains($v, "\n") && !str_contains($v, "\r");
}
function wireguard_key(string $v): bool {
    if (!preg_match('/^[A-Za-z0-9+\\/]{43}=$/', $v)) return false;
    $decoded = base64_decode($v, true);
    return $decoded !== false && strlen($decoded) === 32 && $decoded !== str_repeat(chr(0), 32);
}

$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
$path = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH) ?: '/';
$prefix = '/api/v1';
if (!str_starts_with($path, $prefix)) reply(404, ['error'=>'not_found']);
$route = substr($path, strlen($prefix));
$pdo = db();

if ($method === 'GET' && $route === '/health') reply(200, ['ok'=>true]);

if ($method === 'POST' && $route === '/device-enrollments') {
    $in = body();
    $publicKey = trim((string)($in['public_key'] ?? ''));
    $fingerprint = strtoupper(trim((string)($in['device_fingerprint'] ?? '')));
    $name = trim((string)($in['display_name'] ?? 'Android device'));
    $platform = (string)($in['platform'] ?? 'android');
    if (!wireguard_key($publicKey) || !preg_match('/^[A-F0-9]{16}$/', $fingerprint)
        || !one_line($name, 80) || !in_array($platform, ['android'], true)) {
        reply(422, ['error'=>'invalid_enrollment_data']);
    }
    $duplicate = $pdo->prepare('SELECT id FROM devices WHERE public_key = ? LIMIT 1');
    $duplicate->execute([$publicKey]);
    if ($duplicate->fetchColumn()) reply(409, ['error'=>'public_key_already_registered']);
    $id = uuid();
    $token = rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');
    $now = gmdate('c');
    $stmt = $pdo->prepare('INSERT INTO devices
        (id,public_key,fingerprint,display_name,platform,token_hash,status,created_at,updated_at)
        VALUES (?,?,?,?,?,?, "pending", ?, ?)');
    try {
        $stmt->execute([$id,$publicKey,$fingerprint,$name,$platform,hash('sha256',$token),$now,$now]);
    } catch (Throwable $e) {
        reply(409, ['error'=>'device_already_registered_or_storage_error']);
    }
    reply(201, ['device_id'=>$id,'status'=>'pending','device_token'=>$token,
        'message'=>'设备登记成功，等待管理员批准']);
}

if ($method === 'GET' && preg_match('#^/device-enrollments/([0-9a-f-]{36})$#i', $route, $m)) {
    $d = device();
    if (!hash_equals($d['id'], $m[1])) reply(404, ['error'=>'not_found']);
    if (in_array($d['status'], ['suspended','revoked'], true)) {
        reply(200, ['device_id'=>$d['id'],'status'=>$d['status']]);
    }
    reply(200, ['device_id'=>$d['id'],'status'=>$d['status']]);
}

if ($method === 'GET' && $route === '/devices/me/config') {
    $d = device();
    if ($d['status'] !== 'approved' || !$d['config_json']) {
        reply($d['status'] === 'pending' ? 202 : 403, ['status'=>$d['status'],'error'=>'configuration_not_available']);
    }
    reply(200, json_decode($d['config_json'], true));
}

if (str_starts_with($route, '/admin/')) admin();

if ($method === 'GET' && $route === '/admin/devices') {
    $status = (string)($_GET['status'] ?? 'pending');
    if (!in_array($status, ['pending','approved','suspended','revoked','all'], true)) reply(422,['error'=>'invalid_status']);
    $sql = 'SELECT id,public_key,fingerprint,display_name,platform,status,created_at,updated_at FROM devices';
    $args = [];
    if ($status !== 'all') { $sql .= ' WHERE status = ?'; $args[] = $status; }
    $sql .= ' ORDER BY created_at DESC LIMIT 500';
    $q = $pdo->prepare($sql); $q->execute($args);
    reply(200, ['devices'=>$q->fetchAll(PDO::FETCH_ASSOC)]);
}

if ($method === 'POST' && preg_match('#^/admin/devices/([0-9a-f-]{36})/approve$#i', $route, $m)) {
    $in = body();
    $address = trim((string)($in['interface_address'] ?? ''));
    $serverKey = trim((string)($in['server_public_key'] ?? ''));
    $endpoint = trim((string)($in['endpoint'] ?? ''));
    $allowed = $in['allowed_ips'] ?? [];
    $dns = $in['dns_servers'] ?? [];
    $keepalive = (int)($in['persistent_keepalive'] ?? 25);
    $preSharedKey = trim((string)($in['pre_shared_key'] ?? ''));
    if (!one_line($address,128) || !wireguard_key($serverKey) || !one_line($endpoint,255)
        || !preg_match('/^[^\\s:]+:\\d{1,5}$/', $endpoint) || !is_array($allowed) || count($allowed)<1
        || !is_array($dns) || $keepalive<0 || $keepalive>65535
        || ($preSharedKey !== '' && !wireguard_key($preSharedKey))) {
        reply(422,['error'=>'invalid_provisioning_data']);
    }
    foreach (array_merge($allowed,$dns) as $v) if (!is_string($v) || !one_line($v,128)) reply(422,['error'=>'invalid_network_value']);
    $config = ['device_id'=>$m[1], 'config_version'=>1,
        'interface'=>['address'=>$address,'dns'=>array_values($dns)],
        'peer'=>['public_key'=>$serverKey,'preshared_key'=>$preSharedKey !== '' ? $preSharedKey : null,
            'endpoint'=>$endpoint,'allowed_ips'=>array_values($allowed),'persistent_keepalive'=>$keepalive]];
    $q = $pdo->prepare('UPDATE devices SET status="approved", config_json=?, updated_at=? WHERE id=? AND status="pending"');
    $q->execute([json_encode($config,JSON_UNESCAPED_SLASHES),gmdate('c'),$m[1]]);
    if ($q->rowCount() !== 1) reply(409,['error'=>'device_not_pending']);
    reply(200,['ok'=>true,'device_id'=>$m[1],'status'=>'approved']);
}

if ($method === 'POST' && preg_match('#^/admin/devices/([0-9a-f-]{36})/(suspend|revoke)$#i', $route, $m)) {
    $status = $m[2] === 'suspend' ? 'suspended' : 'revoked';
    $q = $pdo->prepare('UPDATE devices SET status=?, config_json=NULL, updated_at=? WHERE id=?');
    $q->execute([$status,gmdate('c'),$m[1]]);
    if ($q->rowCount() !== 1) reply(404,['error'=>'device_not_found']);
    reply(200,['ok'=>true,'device_id'=>$m[1],'status'=>$status]);
}

reply(404, ['error'=>'not_found']);
