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

require_once dirname(__DIR__) . '/lib/wg_easy.php';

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
        wg_client_id INTEGER,
        created_at TEXT NOT NULL, updated_at TEXT NOT NULL
    )');
    $columns = $pdo->query('PRAGMA table_info(devices)')->fetchAll(PDO::FETCH_ASSOC);
    if (!in_array('wg_client_id', array_column($columns, 'name'), true)) {
        $pdo->exec('ALTER TABLE devices ADD COLUMN wg_client_id INTEGER');
    }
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
$prefix = rtrim((string)(getenv('HSVP_API_PREFIX') ?: '/api/v1'), '/');
if ($prefix === '' || $prefix[0] !== '/' || str_contains($prefix, '..') || str_contains($prefix, '?') || str_contains($prefix, '#')) {
    reply(500, ['error'=>'invalid_api_prefix']);
}
if (!str_starts_with($path, $prefix)) reply(404, ['error'=>'not_found']);
$route = substr($path, strlen($prefix));
$pdo = db();

if ($method === 'GET' && $route === '/health') reply(200, ['ok'=>true]);

if ($method === 'POST' && $route === '/device-enrollments') {
    $in = body();
    $publicKey = trim((string)($in['public_key'] ?? ''));
    $name = trim((string)($in['display_name'] ?? 'Android device'));
    $platform = (string)($in['platform'] ?? 'android');
    if (!wireguard_key($publicKey)
        || !one_line($name, 80) || !in_array($platform, ['android'], true)) {
        reply(422, ['error'=>'invalid_enrollment_data']);
    }
    $duplicate = $pdo->prepare('SELECT id FROM devices WHERE public_key = ? LIMIT 1');
    $duplicate->execute([$publicKey]);
    if ($duplicate->fetchColumn()) reply(409, ['error'=>'public_key_already_registered']);
    // Derive the displayed key fingerprint server-side; never trust a client label.
    $fingerprint = strtoupper(substr(hash('sha256', $publicKey), 0, 16));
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
    if (!in_array($status, ['pending','provisioning','approved','suspended','revoked','all'], true)) reply(422,['error'=>'invalid_status']);
    $sql = 'SELECT id,public_key,fingerprint,display_name,platform,status,created_at,updated_at FROM devices';
    $args = [];
    if ($status !== 'all') { $sql .= ' WHERE status = ?'; $args[] = $status; }
    $sql .= ' ORDER BY created_at DESC LIMIT 500';
    $q = $pdo->prepare($sql); $q->execute($args);
    reply(200, ['devices'=>$q->fetchAll(PDO::FETCH_ASSOC)]);
}

if ($method === 'POST' && preg_match('#^/admin/devices/([0-9a-f-]{36})/approve$#i', $route, $m)) {
    $deviceQuery = $pdo->prepare('SELECT * FROM devices WHERE id = ? AND status = "pending" LIMIT 1');
    $deviceQuery->execute([$m[1]]);
    $device = $deviceQuery->fetch(PDO::FETCH_ASSOC);
    if (!$device) reply(409, ['error'=>'device_not_pending']);

    // Atomically reserve this approval so concurrent admin requests cannot
    // disable a peer that another request has just approved.
    $reserve = $pdo->prepare('UPDATE devices SET status = "provisioning", updated_at = ? WHERE id = ? AND status = "pending"');
    $reserve->execute([gmdate('c'), $device['id']]);
    if ($reserve->rowCount() !== 1) reply(409, ['error'=>'device_approval_in_progress']);

    $provisioned = null;
    try {
        // wg-easy allocates addresses and PSK, persists the peer, and syncs
        // the active WireGuard interface before this API returns success.
        $provisioned = hsvp_create_device_peer(
            (string)$device['display_name'],
            (string)$device['public_key'],
            (string)$device['id']
        );
        $encoded = json_encode(
            $provisioned['config'],
            JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR
        );
        $update = $pdo->prepare('UPDATE devices
            SET status = "approved", config_json = ?, wg_client_id = ?, updated_at = ?
            WHERE id = ? AND status = "provisioning"');
        $update->execute([
            $encoded,
            $provisioned['wg_client_id'],
            gmdate('c'),
            $device['id'],
        ]);

        if ($update->rowCount() !== 1) {
            hsvp_set_device_peer_enabled($provisioned['wg_client_id'], false);
            reply(409, ['error'=>'device_approval_raced']);
        }
        reply(200, ['ok'=>true,'device_id'=>$device['id'],'status'=>'approved']);
    } catch (Throwable $e) {
        if (is_array($provisioned) && isset($provisioned['wg_client_id'])) {
            try {
                hsvp_set_device_peer_enabled((int)$provisioned['wg_client_id'], false);
            } catch (Throwable $rollbackError) {
                error_log('HSVP failed to disable an orphaned wg-easy peer after approval error: ' . $rollbackError->getMessage());
            }
        }
        $reset = $pdo->prepare('UPDATE devices SET status = "pending", updated_at = ? WHERE id = ? AND status = "provisioning"');
        $reset->execute([gmdate('c'), $device['id']]);
        error_log('HSVP device approval failed: ' . $e->getMessage());
        reply(502, ['error'=>'wireguard_provisioning_failed']);
    }
}

if ($method === 'POST' && preg_match('#^/admin/devices/([0-9a-f-]{36})/delete$#i', $route, $m)) {
    if (!hsvp_delete_device($pdo, $m[1])) reply(409, ['error'=>'device_not_deletable']);
    reply(200, ['ok'=>true,'device_id'=>$m[1],'deleted'=>true]);
}

if ($method === 'POST' && preg_match('#^/admin/devices/([0-9a-f-]{36})/restore$#i', $route, $m)) {
    $result = hsvp_restore_device($pdo, $m[1]);
    if ($result === 'not_suspended') reply(409, ['error'=>'device_not_suspended']);
    if ($result === 'raced') reply(409, ['error'=>'device_restore_raced']);
    if ($result === 'failed') reply(502, ['error'=>'wireguard_provisioning_failed']);
    reply(200, ['ok'=>true,'device_id'=>$m[1],'status'=>$result]);
}

if ($method === 'POST' && preg_match('#^/admin/devices/([0-9a-f-]{36})/(suspend|revoke)$#i', $route, $m)) {
    $deviceQuery = $pdo->prepare('SELECT id, status, wg_client_id FROM devices WHERE id = ? LIMIT 1');
    $deviceQuery->execute([$m[1]]);
    $device = $deviceQuery->fetch(PDO::FETCH_ASSOC);
    if (!$device) reply(404, ['error'=>'device_not_found']);
    // Revocation is final; suspending must not turn it back into a restorable state.
    if ($m[2] === 'suspend' && $device['status'] === 'revoked') reply(409, ['error'=>'device_revoked']);

    // Disable the real wg-easy peer first. If that fails, do not report a
    // successful revocation or change the local authorization state.
    if (!empty($device['wg_client_id'])) {
        try {
            hsvp_set_device_peer_enabled((int)$device['wg_client_id'], false);
        } catch (Throwable $e) {
            error_log('HSVP failed to disable wg-easy peer: ' . $e->getMessage());
            reply(502, ['error'=>'wireguard_peer_disable_failed']);
        }
    }

    $status = $m[2] === 'suspend' ? 'suspended' : 'revoked';
    $update = $pdo->prepare('UPDATE devices SET status = ?, config_json = NULL, updated_at = ? WHERE id = ?');
    $update->execute([$status, gmdate('c'), $m[1]]);
    if ($update->rowCount() !== 1) reply(404, ['error'=>'device_not_found']);
    reply(200, ['ok'=>true,'device_id'=>$m[1],'status'=>$status]);
}

reply(404, ['error'=>'not_found']);
