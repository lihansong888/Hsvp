<?php
declare(strict_types=1);

/** Enrollment and admin login attempt limits. */

$tempDir = sys_get_temp_dir() . '/hsvp-limit-test-' . bin2hex(random_bytes(6));
if (!mkdir($tempDir, 0700, true)) throw new RuntimeException('Cannot create temporary test directory');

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
$servers = [];
try {
    $port = random_int(20000, 45000);
    $env = ['HSVP_DB_PATH' => $tempDir . '/devices.sqlite', 'HSVP_ADMIN_PASSWORD' => 'right-password',
        'HSVP_API_PREFIX' => '/api/v1'];
    $servers[] = start_server(dirname(__DIR__) . '/public/index.php', $port, $env);
    $servers[] = start_server(dirname(__DIR__) . '/public/admin.php', $port + 1, $env);

    $enroll = fn(): int => api_request('http://127.0.0.1:' . $port . '/api/v1', 'POST', '/device-enrollments',
        ['public_key' => base64_encode(random_bytes(32))])[0];
    for ($i = 0; $i < 10; $i++) expect($enroll() === 201, 'enrollment within the limit');
    expect($enroll() === 429, 'eleventh enrollment is refused');

    $login = function (string $password) use ($port): int {
        $context = stream_context_create(['http' => ['method' => 'POST', 'ignore_errors' => true,
            'follow_location' => 0, 'header' => "Content-Type: application/x-www-form-urlencoded\r\n",
            'content' => http_build_query(['password' => $password])]]);
        file_get_contents('http://127.0.0.1:' . ($port + 1) . '/admin.php', false, $context);
        return (int)explode(' ', $http_response_header[0])[1];
    };
    for ($i = 0; $i < 4; $i++) expect($login('wrong') === 200, 'wrong password');
    expect($login('right-password') === 302, 'correct password on the fifth try');
    for ($i = 0; $i < 5; $i++) expect($login('wrong') === 200, 'counter was reset');
    expect($login('right-password') === 429, 'locked after five failures');

    echo "Rate limit checks passed.\n";
} finally {
    foreach ($servers as $server) { proc_terminate($server); proc_close($server); }
    foreach (glob($tempDir . '/*') ?: [] as $file) unlink($file);
    rmdir($tempDir);
}
