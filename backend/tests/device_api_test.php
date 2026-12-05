<?php
declare(strict_types=1);

/**
 * End-to-end smoke test for the public device enrollment API using PHP's
 * local development server and an isolated temporary SQLite database.
 */

$publicDir = dirname(__DIR__) . '/public';
$tempDir = sys_get_temp_dir() . '/hsvp-api-test-' . bin2hex(random_bytes(6));
if (!mkdir($tempDir, 0700, true)) {
    throw new RuntimeException('Cannot create temporary test directory');
}
$dbPath = $tempDir . '/devices.sqlite';
$adminToken = bin2hex(random_bytes(32));
$server = null;
$pipes = [];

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

try {
    $port = random_int(20000, 45000);
    // Use index.php as the built-in server router so nested API paths reach the front controller.
    $command = [PHP_BINARY, '-S', '127.0.0.1:' . $port, '-t', $publicDir, $publicDir . '/index.php'];
    $environment = array_merge(getenv(), [
        'HSVP_DB_PATH' => $dbPath,
        'HSVP_ADMIN_TOKEN' => $adminToken,
        // Exercise the production URL path on the existing vpn.lihansong.top host.
        'HSVP_API_PREFIX' => '/hsvp/api/v1',
        // Force the bridge to be unavailable so approval must fail closed.
        'HSVP_WG_EASY_API_URL' => '',
        'HSVP_WG_EASY_API_TOKEN' => '',
    ]);
    $server = proc_open($command, [
        0 => ['pipe', 'r'],
        1 => ['pipe', 'w'],
        2 => ['pipe', 'w'],
    ], $pipes, dirname(__DIR__, 2), $environment);
    if (!is_resource($server)) throw new RuntimeException('Cannot start local PHP server');
    fclose($pipes[0]);

    $base = 'http://127.0.0.1:' . $port;
    $ready = false;
    for ($i = 0; $i < 50; $i++) {
        $socket = @fsockopen('127.0.0.1', $port, $errno, $errstr, 0.1);
        if (is_resource($socket)) {
            fclose($socket);
            $ready = true;
            break;
        }
        usleep(100000);
    }
    if (!$ready) throw new RuntimeException('Local PHP API server did not start');

    [$healthStatus, $health] = api_request($base, 'GET', '/hsvp/api/v1/health');
    if ($healthStatus !== 200 || ($health['ok'] ?? false) !== true) {
        throw new RuntimeException('Configured /hsvp API prefix did not serve the health endpoint');
    }
    [$legacyStatus] = api_request($base, 'GET', '/api/v1/health');
    if ($legacyStatus !== 404) {
        throw new RuntimeException('Default API prefix unexpectedly remained exposed when a custom prefix was configured');
    }

    $publicKey = base64_encode(random_bytes(32));
    [$status, $enrollment] = api_request($base, 'POST', '/hsvp/api/v1/device-enrollments', [
        'public_key' => $publicKey,
        'device_fingerprint' => 'untrusted-client-value',
        'display_name' => 'CI Android device',
        'platform' => 'android',
    ]);
    if ($status !== 201 || empty($enrollment['device_id']) || empty($enrollment['device_token'])
        || $enrollment['status'] !== 'pending') {
        throw new RuntimeException('Device enrollment did not return a pending device and token');
    }

    [$status, $state] = api_request(
        $base,
        'GET',
        '/hsvp/api/v1/device-enrollments/' . $enrollment['device_id'],
        null,
        $enrollment['device_token']
    );
    if ($status !== 200 || ($state['status'] ?? '') !== 'pending') {
        throw new RuntimeException('New device status was not pending');
    }

    [$status] = api_request(
        $base,
        'GET',
        '/hsvp/api/v1/device-enrollments/' . $enrollment['device_id'],
        null,
        'invalid-token'
    );
    if ($status !== 401) throw new RuntimeException('Invalid device token was not rejected');

    [$status, $configError] = api_request(
        $base,
        'GET',
        '/hsvp/api/v1/devices/me/config',
        null,
        $enrollment['device_token']
    );
    if ($status !== 202 || ($configError['error'] ?? '') !== 'configuration_not_available') {
        throw new RuntimeException('Unapproved device unexpectedly received configuration');
    }

    // Approval must never be reported unless a real wg-easy peer was created.
    // The bridge is deliberately unconfigured in this isolated test process.
    [$status, $approvalError] = api_request(
        $base,
        'POST',
        '/hsvp/api/v1/admin/devices/' . $enrollment['device_id'] . '/approve',
        [],
        $adminToken
    );
    if ($status !== 502 || ($approvalError['error'] ?? '') !== 'wireguard_provisioning_failed') {
        throw new RuntimeException('Approval did not fail closed when wg-easy provisioning was unavailable');
    }
    [$status, $afterFailedApproval] = api_request(
        $base,
        'GET',
        '/hsvp/api/v1/device-enrollments/' . $enrollment['device_id'],
        null,
        $enrollment['device_token']
    );
    if ($status !== 200 || ($afterFailedApproval['status'] ?? '') !== 'pending') {
        throw new RuntimeException('Failed provisioning did not restore the device to pending');
    }

    // Admin suspension must be reflected by the device status endpoint and
    // must permanently deny configuration delivery while suspended.
    [$status, $suspendResult] = api_request(
        $base,
        'POST',
        '/hsvp/api/v1/admin/devices/' . $enrollment['device_id'] . '/suspend',
        [],
        $adminToken
    );
    if ($status !== 200 || ($suspendResult['status'] ?? '') !== 'suspended') {
        throw new RuntimeException('Admin could not suspend the enrolled device');
    }
    [$status, $suspendedState] = api_request(
        $base,
        'GET',
        '/hsvp/api/v1/device-enrollments/' . $enrollment['device_id'],
        null,
        $enrollment['device_token']
    );
    if ($status !== 200 || ($suspendedState['status'] ?? '') !== 'suspended') {
        throw new RuntimeException('Suspended device status was not reported');
    }
    [$status] = api_request(
        $base,
        'GET',
        '/hsvp/api/v1/devices/me/config',
        null,
        $enrollment['device_token']
    );
    if ($status !== 403) throw new RuntimeException('Suspended device still received configuration');

    // Revocation follows the same fail-closed path and is independently checked.
    $secondPublicKey = base64_encode(random_bytes(32));
    [$status, $secondEnrollment] = api_request($base, 'POST', '/hsvp/api/v1/device-enrollments', [
        'public_key' => $secondPublicKey,
        'display_name' => 'CI revoked device',
        'platform' => 'android',
    ]);
    if ($status !== 201 || empty($secondEnrollment['device_id'])) {
        throw new RuntimeException('Could not enroll second device for revocation test');
    }
    [$status, $revokeResult] = api_request(
        $base,
        'POST',
        '/hsvp/api/v1/admin/devices/' . $secondEnrollment['device_id'] . '/revoke',
        [],
        $adminToken
    );
    if ($status !== 200 || ($revokeResult['status'] ?? '') !== 'revoked') {
        throw new RuntimeException('Admin could not revoke the enrolled device');
    }
    [$status, $revokedState] = api_request(
        $base,
        'GET',
        '/hsvp/api/v1/device-enrollments/' . $secondEnrollment['device_id'],
        null,
        $secondEnrollment['device_token']
    );
    if ($status !== 200 || ($revokedState['status'] ?? '') !== 'revoked') {
        throw new RuntimeException('Revoked device status was not reported');
    }
    [$status] = api_request(
        $base,
        'GET',
        '/hsvp/api/v1/devices/me/config',
        null,
        $secondEnrollment['device_token']
    );
    if ($status !== 403) throw new RuntimeException('Revoked device still received configuration');

    echo "Enrollment, authentication, pending denial, admin suspension/revocation, and post-revocation config denial passed.\\n";
} finally {
    if (is_resource($server)) {
        proc_terminate($server);
        proc_close($server);
    }
    foreach ([$dbPath, $dbPath . '-wal', $dbPath . '-shm'] as $file) {
        if (is_file($file)) unlink($file);
    }
    if (is_dir($tempDir)) rmdir($tempDir);
}
