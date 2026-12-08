<?php
declare(strict_types=1);

/** Approve, suspend, approve again and delete against a fake wg-easy on loopback. */

$tempDir = sys_get_temp_dir() . '/hsvp-delete-test-' . bin2hex(random_bytes(6));
if (!mkdir($tempDir, 0700, true)) throw new RuntimeException('Cannot create temporary test directory');

// Fake wg-easy: records peer state, and fails creation while the "fail" file exists.
file_put_contents($tempDir . '/fake.php', <<<'FAKE'
<?php
$dir = __DIR__;
header('Content-Type: application/json');
$body = json_decode(file_get_contents('php://input') ?: '{}', true);
if ($_SERVER['REQUEST_METHOD'] === 'PATCH') {
    if (is_file("$dir/gone")) { http_response_code(404); echo '{"statusMessage":"Device peer not found"}'; return; }
    if (is_file("$dir/fail")) { http_response_code(503); echo '{"error":"boom"}'; return; }
    file_put_contents("$dir/enabled", $body['enabled'] ? '1' : '0');
    echo json_encode(['ok' => true]);
    return;
}
file_put_contents("$dir/enabled", '1');
if (is_file("$dir/createfail")) { http_response_code(503); echo '{"error":"boom"}'; return; }
echo json_encode(['client_id' => 7,
    'interface' => ['address' => '10.8.0.2/32', 'dns' => ['1.1.1.1']],
    'peer' => ['public_key' => 'k', 'preshared_key' => 'p', 'endpoint' => 'h:1',
        'allowed_ips' => ['10.8.0.0/24'], 'persistent_keepalive' => 25]]);
FAKE);

function api_request(string $base, string $method, string $path, ?array $payload = null, ?string $token = null): array {
    $headers = ['Accept: application/json'];
    if ($token !== null) $headers[] = 'Authorization: Bearer ' . $token;
    if ($payload !== null) $headers[] = 'Content-Type: application/json';
    $context = stream_context_create(['http' => [
        'method' => $method,
        'header' => implode("\r\n", $headers),
        'content' => $payload === null ? '' : json_encode($payload, JSON_THROW_ON_ERROR),
        'ignore_errors' => true,
        'timeout' => 3,
    ]]);
    $body = file_get_contents($base . $path, false, $context);
    $status = 0;
    foreach ($http_response_header ?? [] as $line) {
        if (preg_match('#^HTTP/\\S+\\s+(\\d{3})#', $line, $m)) $status = (int)$m[1];
    }
    $json = is_string($body) && $body !== '' ? json_decode($body, true) : [];
    if (!is_array($json)) throw new RuntimeException('API returned invalid JSON');
    return [$status, $json];
}

function start_server(string $router, int $port, array $env) {
    $server = proc_open([PHP_BINARY, '-S', '127.0.0.1:' . $port, $router],
        [0 => ['pipe', 'r'], 1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']],
        $pipes, null, array_merge(getenv(), $env));
    for ($i = 0; $i < 50; $i++) {
        $socket = @fsockopen('127.0.0.1', $port, $errno, $errstr, 0.1);
        if (is_resource($socket)) { fclose($socket); return $server; }
        usleep(100000);
    }
    throw new RuntimeException('Local PHP server did not start');
}
function expect(bool $ok, string $label): void {
    if (!$ok) throw new RuntimeException('FAILED: ' . $label);
}

$servers = [];
try {
    $port = random_int(20000, 45000);
    $fakePort = $port + 1;
    $admin = bin2hex(random_bytes(32));
    $servers[] = start_server($tempDir . '/fake.php', $fakePort, []);
    $servers[] = start_server(dirname(__DIR__) . '/public/index.php', $port, [
        'HSVP_DB_PATH' => $tempDir . '/devices.sqlite',
        'HSVP_ADMIN_TOKEN' => $admin,
        'HSVP_API_PREFIX' => '/api/v1',
        'HSVP_TEST_ALLOW_HTTP' => '1',
        'HSVP_ENROLL_LIMIT' => '100',
        'HSVP_WG_EASY_API_URL' => 'http://127.0.0.1:' . $fakePort,
        'HSVP_WG_EASY_API_TOKEN' => str_repeat('a', 64),
    ]);
    $base = 'http://127.0.0.1:' . $port . '/api/v1';
    $enroll = function () use ($base): array {
        return api_request($base, 'POST', '/device-enrollments',
            ['public_key' => base64_encode(random_bytes(32)), 'platform' => 'android'])[1];
    };
    $act = function (array $d, string $action) use ($base, $admin): array {
        return api_request($base, 'POST', "/admin/devices/{$d['device_id']}/$action", [], $admin);
    };
    $config = fn(array $d): int => api_request($base, 'GET', '/devices/me/config', null, $d['device_token'])[0];
    $enabled = fn(): string => file_get_contents($tempDir . '/enabled');

    $named = fn(string $owner, string $platform = 'android'): array => api_request($base, 'POST', '/device-enrollments',
        ['public_key' => base64_encode(random_bytes(32)), 'owner_name' => $owner, 'platform' => $platform]);
    expect($named('张三的手机')[0] === 201 && $named('办公室电脑', 'windows')[0] === 201, 'named enrollment');
    expect($named('x', 'macos')[0] === 201 && $named('x', 'linux')[0] === 201, 'desktop platforms are accepted');
    expect($named('x', 'ios')[0] === 422, 'unsupported platforms are rejected');
    expect($named(str_repeat('长', 21))[0] === 422 && $named("a\nb")[0] === 422, 'invalid owner names are rejected');
    [, $list] = api_request($base, 'GET', '/admin/devices?status=all', null, $admin);
    expect(in_array('张三的手机', array_column($list['devices'], 'owner_name'), true), 'owner name is listed');

    $pending = $enroll();
    expect($act($pending, 'delete')[0] === 200 && $config($pending) === 401, 'delete pending device');
    expect($act($pending, 'delete')[0] === 404, 'deleting twice is rejected');

    $d = $enroll();
    expect($act($d, 'approve')[0] === 200 && $config($d) === 200, 'approve');
    touch($tempDir . '/fail');
    expect($act($d, 'delete')[0] === 502, 'failed disable is reported');
    expect($config($d) === 200, 'record is kept when the peer cannot be disabled');
    unlink($tempDir . '/fail');
    expect($act($d, 'delete')[0] === 200 && $enabled() === '0' && $config($d) === 401, 'delete approved device');

    $s = $enroll();
    expect($act($s, 'approve')[0] === 200, 'approve before suspend');
    expect($act($s, 'suspend')[0] === 200 && $enabled() === '0' && $config($s) === 403, 'suspend');
    touch($tempDir . '/createfail');
    expect($act($s, 'approve')[0] === 502, 'failed re-approval is reported');
    expect($enabled() === '0' && $config($s) === 403, 'failed re-approval stays suspended');
    expect($act($s, 'suspend')[0] === 409, 'suspended device cannot be suspended again');
    unlink($tempDir . '/createfail');
    expect($act($s, 'approve')[0] === 200 && $enabled() === '1' && $config($s) === 200, 'approve again');
    expect($act($s, 'revoke')[0] === 404, 'revoke no longer exists');

    $removed = $enroll();
    expect($act($removed, 'approve')[0] === 200, 'approve second device');
    touch($tempDir . '/gone');
    expect($act($removed, 'delete')[0] === 200, 'delete when the wg-easy client is already gone');

    // A reinstalled app creates a new key; the same device hint links it to the old record.
    $hint = bin2hex(random_bytes(32));
    $withHint = fn(string $h): array => api_request($base, 'POST', '/device-enrollments',
        ['public_key' => base64_encode(random_bytes(32)), 'device_hint' => $h]);
    expect($withHint('not-a-hash')[0] === 422, 'invalid device hint is rejected');
    [, $old] = $withHint($hint);
    $stranger = $withHint(bin2hex(random_bytes(32)))[1];
    expect($act($old, 'approve')[0] === 200 && $config($old) === 200, 'approve the original install');
    [, $fresh] = $withHint($hint);
    expect($act($stranger, 'replace')[0] === 409, 'a phone with no earlier record cannot replace');
    expect($act($old, 'replace')[0] === 409, 'an approved device cannot replace');
    expect($act($fresh, 'replace')[0] === 200, 'replace the old install');
    expect($config($old) === 401 && $config($fresh) === 200 && $enabled() === '1', 'old install removed, new one works');
    expect($act($fresh, 'replace')[0] === 409, 'nothing left to replace');
    [, $a2] = $withHint($hint); [, $a3] = $withHint($hint);
    expect($act($a3, 'replace')[0] === 409, 'ambiguous matches are not replaced');

    echo "Approve, suspend and delete checks passed.\n";
} finally {
    foreach ($servers as $server) { proc_terminate($server); proc_close($server); }
    foreach (glob($tempDir . '/*') ?: [] as $file) unlink($file);
    rmdir($tempDir);
}
