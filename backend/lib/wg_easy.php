<?php
declare(strict_types=1);

/**
 * Private machine-to-machine bridge from the Hsvp PHP backend to the
 * owner's pinned wg-easy provisioning API. The token is never sent to Android.
 */

function hsvp_wg_easy_request(string $method, string $path, ?array $payload = null): array {
    $base = rtrim((string)(getenv('HSVP_WG_EASY_API_URL') ?: ''), '/');
    $token = trim((string)(getenv('HSVP_WG_EASY_API_TOKEN') ?: ''));

    $scheme = strtolower((string)parse_url($base, PHP_URL_SCHEME));
    $host = strtolower((string)parse_url($base, PHP_URL_HOST));
    // HTTP is permitted only for the isolated PHP built-in-server integration
    // test and only over loopback. PHP-FPM/production always requires HTTPS.
    $testLoopbackHttp = PHP_SAPI === 'cli-server'
        && getenv('HSVP_TEST_ALLOW_HTTP') === '1'
        && $scheme === 'http'
        && in_array($host, ['127.0.0.1', 'localhost', '::1'], true);

    if ($base === '' || $token === ''
        || (!str_starts_with($base, 'https://') && !$testLoopbackHttp)
        || !preg_match('#^/api/provisioning/[A-Za-z0-9/_-]+$#', $path)
        || !preg_match('/^[A-Za-z0-9._~-]{32,512}$/', $token)) {
        throw new RuntimeException('wg_easy_bridge_not_configured');
    }

    $body = $payload === null
        ? ''
        : json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);

    $headers = [
        'Accept: application/json',
        'Authorization: Bearer ' . $token,
        'Connection: close',
    ];
    if ($payload !== null) {
        $headers[] = 'Content-Type: application/json; charset=utf-8';
    }

    $context = stream_context_create([
        'http' => [
            'method' => strtoupper($method),
            'header' => implode("\r\n", $headers),
            'content' => $body,
            'ignore_errors' => true,
            'timeout' => 20,
            'protocol_version' => 1.1,
            'follow_location' => 0,
            'max_redirects' => 0,
        ],
        'ssl' => [
            'verify_peer' => true,
            'verify_peer_name' => true,
            'allow_self_signed' => false,
        ],
    ]);

    $response = @file_get_contents($base . $path, false, $context);
    $status = 0;
    foreach (($http_response_header ?? []) as $line) {
        if (preg_match('#^HTTP/\S+\s+(\d{3})#', $line, $matches)) {
            $status = (int)$matches[1];
        }
    }

    $decoded = is_string($response) ? json_decode($response, true) : null;
    if ($status < 200 || $status >= 300 || !is_array($decoded)) {
        $reason = is_array($decoded) ? (string)($decoded['statusMessage'] ?? $decoded['error'] ?? 'remote_error') : 'invalid_remote_response';
        throw new RuntimeException('wg_easy_api_failed_' . $status . '_' . preg_replace('/[^A-Za-z0-9_-]/', '_', $reason));
    }
    return $decoded;
}

/**
 * Creates a real wg-easy peer and converts its response to the Android API shape.
 * wg-easy allocates the tunnel addresses and PSK itself.
 *
 * @return array{wg_client_id:int, config:array}
 */
function hsvp_create_device_peer(string $name, string $publicKey, string $deviceId): array {
    $remote = hsvp_wg_easy_request('POST', '/api/provisioning/clients', [
        'name' => $name,
        'publicKey' => $publicKey,
    ]);

    $clientId = filter_var($remote['client_id'] ?? null, FILTER_VALIDATE_INT);
    $interface = $remote['interface'] ?? null;
    $peer = $remote['peer'] ?? null;

    if (!$clientId || !is_array($interface) || !is_array($peer)
        || !is_string($interface['address'] ?? null)
        || !is_array($interface['dns'] ?? null)
        || !is_string($peer['public_key'] ?? null)
        || !is_string($peer['preshared_key'] ?? null)
        || !is_string($peer['endpoint'] ?? null)
        || !is_array($peer['allowed_ips'] ?? null)
        || !is_int($peer['persistent_keepalive'] ?? null)) {
        throw new RuntimeException('invalid_wg_easy_provisioning_response');
    }

    $config = [
        'device_id' => $deviceId,
        'config_version' => 1,
        'interface' => [
            'address' => $interface['address'],
            'dns' => array_values($interface['dns']),
        ],
        'peer' => [
            'public_key' => $peer['public_key'],
            'preshared_key' => $peer['preshared_key'],
            'endpoint' => $peer['endpoint'],
            'allowed_ips' => array_values($peer['allowed_ips']),
            'persistent_keepalive' => $peer['persistent_keepalive'],
        ],
    ];

    return ['wg_client_id' => (int)$clientId, 'config' => $config];
}

function hsvp_set_device_peer_enabled(int $clientId, bool $enabled): void {
    if ($clientId < 1) {
        throw new RuntimeException('invalid_wg_client_id');
    }
    hsvp_wg_easy_request(
        'PATCH',
        '/api/provisioning/clients/' . $clientId,
        ['enabled' => $enabled]
    );
}

/**
 * Removes the record of a device that has no usable access. Approved and
 * suspended devices must be revoked first.
 */
function hsvp_delete_device(PDO $pdo, string $id): bool {
    $delete = $pdo->prepare('DELETE FROM devices WHERE id = ? AND status IN ("pending", "revoked")');
    $delete->execute([$id]);
    return $delete->rowCount() === 1;
}

/**
 * Restores a suspended device. A device that was never approved returns to the
 * pending queue. Otherwise wg-easy reuses (and re-enables) the peer that has the
 * same public key and returns a fresh copy of its configuration.
 *
 * @return string 'approved', 'pending', 'not_suspended', 'raced' or 'failed'
 */
function hsvp_restore_device(PDO $pdo, string $id): string {
    $find = $pdo->prepare('SELECT * FROM devices WHERE id = ? AND status = "suspended" LIMIT 1');
    $find->execute([$id]);
    $device = $find->fetch(PDO::FETCH_ASSOC);
    if (!$device) return 'not_suspended';

    $neverApproved = empty($device['wg_client_id']);
    $reserve = $pdo->prepare('UPDATE devices SET status = ?, updated_at = ? WHERE id = ? AND status = "suspended"');
    $reserve->execute([$neverApproved ? 'pending' : 'provisioning', gmdate('c'), $id]);
    if ($reserve->rowCount() !== 1) return 'not_suspended';
    if ($neverApproved) return 'pending';

    $clientId = (int)$device['wg_client_id'];
    try {
        $provisioned = hsvp_create_device_peer(
            (string)$device['display_name'],
            (string)$device['public_key'],
            (string)$device['id']
        );
        $clientId = $provisioned['wg_client_id'];
        $update = $pdo->prepare('UPDATE devices
            SET status = "approved", config_json = ?, wg_client_id = ?, updated_at = ?
            WHERE id = ? AND status = "provisioning"');
        $update->execute([
            json_encode($provisioned['config'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR),
            $clientId,
            gmdate('c'),
            $id,
        ]);
        if ($update->rowCount() === 1) return 'approved';
        // The administrator suspended or revoked the device in the meantime.
        hsvp_set_device_peer_enabled($clientId, false);
        return 'raced';
    } catch (Throwable $e) {
        error_log('HSVP device restore failed: ' . $e->getMessage());
        // The peer may already be enabled even though the response was lost.
        try {
            hsvp_set_device_peer_enabled($clientId, false);
        } catch (Throwable $rollbackError) {
            error_log('HSVP failed to disable peer after restore error: ' . $rollbackError->getMessage());
        }
        $reset = $pdo->prepare('UPDATE devices SET status = "suspended", updated_at = ? WHERE id = ? AND status = "provisioning"');
        $reset->execute([gmdate('c'), $id]);
        return 'failed';
    }
}
