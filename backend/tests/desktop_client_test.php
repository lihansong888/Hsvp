<?php
declare(strict_types=1);

/**
 * Runs the real desktop client binary (`hsvp sync`) against the real backend and a
 * fake wg-easy: enroll, wait, approve, suspend, re-approve, delete.
 * Usage: HSVP_DESKTOP_BIN=/path/to/hsvp php desktop_client_test.php
 */

$bin = getenv('HSVP_DESKTOP_BIN') ?: '';
if ($bin === '' || !is_executable($bin)) { fwrite(STDERR, "Set HSVP_DESKTOP_BIN\n"); exit(2); }

$tempDir = sys_get_temp_dir() . '/hsvp-desktop-test-' . bin2hex(random_bytes(6));
mkdir($tempDir . '/data', 0700, true);

file_put_contents($tempDir . '/fake.php', <<<'FAKE'
<?php
header('Content-Type: application/json');
if ($_SERVER['REQUEST_METHOD'] === 'PATCH') { echo '{"ok":true}'; return; }
echo json_encode(['client_id' => 7,
    'interface' => ['address' => '10.8.0.2/32', 'dns' => ['1.1.1.1']],
    'peer' => ['public_key' => str_repeat('B', 43) . '=', 'preshared_key' => str_repeat('A', 43) . '=',
        'endpoint' => 'h.example.com:51820', 'allowed_ips' => ['10.8.0.0/24'], 'persistent_keepalive' => 25]]);
FAKE);

function req(string $base, string $method, string $path, ?string $token = null): array {
    $ctx = stream_context_create(['http' => ['method' => $method, 'ignore_errors' => true, 'timeout' => 3,
        'header' => $token ? "Authorization: Bearer $token\r\nContent-Type: application/json" : '',
        'content' => $method === 'POST' ? '{}' : '']]);
    $body = file_get_contents($base . $path, false, $ctx);
    $status = 0;
    foreach ($http_response_header ?? [] as $l) if (preg_match('#^HTTP/\S+\s+(\d{3})#', $l, $m)) $status = (int)$m[1];
    return [$status, json_decode((string)$body, true) ?: []];
}
function start(string $router, int $port, array $env) {
    $p = proc_open([PHP_BINARY, '-S', "127.0.0.1:$port", $router],
        [0 => ['pipe', 'r'], 1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']], $pipes, null, array_merge(getenv(), $env));
    for ($i = 0; $i < 50; $i++) {
        $s = @fsockopen('127.0.0.1', $port, $e, $es, 0.1);
        if (is_resource($s)) { fclose($s); return $p; }
        usleep(100000);
    }
    throw new RuntimeException('server did not start');
}
function expect(bool $ok, string $label): void { if (!$ok) throw new RuntimeException("FAILED: $label"); echo "  ok: $label\n"; }

$servers = [];
try {
    $port = random_int(20000, 45000);
    $admin = bin2hex(random_bytes(32));
    $servers[] = start($tempDir . '/fake.php', $port + 1, []);
    $servers[] = start(dirname(__DIR__) . '/public/index.php', $port, [
        'HSVP_DB_PATH' => $tempDir . '/devices.sqlite', 'HSVP_ADMIN_TOKEN' => $admin,
        'HSVP_API_PREFIX' => '/api/v1', 'HSVP_TEST_ALLOW_HTTP' => '1',
        'HSVP_WG_EASY_API_URL' => 'http://127.0.0.1:' . ($port + 1), 'HSVP_WG_EASY_API_TOKEN' => str_repeat('a', 64)]);
    $base = "http://127.0.0.1:$port/api/v1";
    $sync = function () use ($bin, $base, $tempDir): array {
        $out = shell_exec(sprintf('HSVP_API=%s HSVP_DATA=%s %s sync 2>&1', escapeshellarg($base), escapeshellarg($tempDir . '/data'), escapeshellarg($bin)));
        $j = json_decode((string)$out, true);
        if (!is_array($j)) throw new RuntimeException("bad output: $out");
        return $j;
    };

    $v = $sync();
    expect($v['phase'] === 'pending' && strlen($v['fingerprint']) === 16, 'first run enrolls and waits');
    [, $list] = req($base, 'GET', '/admin/devices?status=pending', $admin);
    expect(count($list['devices']) === 1, 'device shows up as pending');
    $d = $list['devices'][0];
    expect(in_array($d['platform'], ['linux', 'macos', 'windows'], true), 'platform recorded: ' . $d['platform']);
    expect(strlen($d['device_hint'] ?? '') === 64 || ($d['device_hint'] ?? '') === '', 'device hint is a hash');
    expect($d['fingerprint'] === $v['fingerprint'], 'fingerprint matches the backend');
    expect($sync()['phase'] === 'pending', 'second run does not enroll again');
    [, $list] = req($base, 'GET', '/admin/devices?status=all', $admin);
    expect(count($list['devices']) === 1, 'still one device');

    expect(req($base, 'POST', "/admin/devices/{$d['id']}/approve", $admin)[0] === 200, 'admin approves');
    expect($sync()['phase'] === 'ready' || $sync()['phase'] === 'on', 'client sees approval');
    expect(req($base, 'POST', "/admin/devices/{$d['id']}/suspend", $admin)[0] === 200, 'admin suspends');
    expect($sync()['phase'] === 'blocked', 'client sees suspension');
    expect(req($base, 'POST', "/admin/devices/{$d['id']}/approve", $admin)[0] === 200, 'admin approves again');
    expect(in_array($sync()['phase'], ['ready', 'on'], true), 'client sees re-approval');
    expect(req($base, 'POST', "/admin/devices/{$d['id']}/delete", $admin)[0] === 200, 'admin deletes');
    expect($sync()['phase'] === 'removed', 'client sees removal');
    echo "ok=1\n";
} catch (Throwable $e) {
    fwrite(STDERR, $e->getMessage() . "\n");
    $fail = true;
} finally {
    foreach ($servers as $s) { proc_terminate($s); proc_close($s); }
    shell_exec('rm -rf ' . escapeshellarg($tempDir));
}
exit(empty($fail) ? 0 : 1);
