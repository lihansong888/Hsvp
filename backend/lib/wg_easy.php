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
 * Disconnects a device and removes its record. The record is kept if the peer
 * could not be disabled, so a still-connected device never disappears.
 *
 * @return string 'deleted', 'not_found' or 'failed'
 */
function hsvp_delete_device(PDO $pdo, string $id): string {
    $find = $pdo->prepare('SELECT wg_client_id FROM devices WHERE id = ? LIMIT 1');
    $find->execute([$id]);
    $device = $find->fetch(PDO::FETCH_ASSOC);
    if (!$device) return 'not_found';

    if (!empty($device['wg_client_id'])) {
        try {
            hsvp_set_device_peer_enabled((int)$device['wg_client_id'], false);
        } catch (Throwable $e) {
            // A client already removed in wg-easy has nothing left to disable.
            if (!str_contains($e->getMessage(), '404_Device_peer_not_found')) {
                error_log('HSVP failed to disable peer before deletion: ' . $e->getMessage());
                return 'failed';
            }
        }
    }
    $pdo->prepare('DELETE FROM devices WHERE id = ?')->execute([$id]);
    return 'deleted';
}

/**
 * Approves a pending device, or enables a suspended one again. wg-easy reuses
 * the peer that has the same public key, so both cases share one path.
 *
 * @return string 'approved', 'not_approvable', 'raced' or 'failed'
 */
function hsvp_approve_device(PDO $pdo, string $id): string {
    $find = $pdo->prepare('SELECT * FROM devices WHERE id = ? AND status IN ("pending", "suspended") LIMIT 1');
    $find->execute([$id]);
    $device = $find->fetch(PDO::FETCH_ASSOC);
    if (!$device) return 'not_approvable';
    $previous = (string)$device['status'];

    // Atomically reserve this approval so concurrent admin requests cannot
    // disable a peer that another request has just approved.
    $reserve = $pdo->prepare('UPDATE devices SET status = "provisioning", updated_at = ? WHERE id = ? AND status = ?');
    $reserve->execute([gmdate('c'), $id, $previous]);
    if ($reserve->rowCount() !== 1) return 'not_approvable';

    $clientId = (int)($device['wg_client_id'] ?? 0);
    try {
        // Success is reported only after wg-easy has synced the real peer.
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
        // The device was deleted in the meantime.
        hsvp_set_device_peer_enabled($clientId, false);
        return 'raced';
    } catch (Throwable $e) {
        error_log('HSVP device approval failed: ' . $e->getMessage());
        // The peer may be enabled even if the response was lost.
        if ($clientId > 0) {
            try {
                hsvp_set_device_peer_enabled($clientId, false);
            } catch (Throwable $rollbackError) {
                error_log('HSVP failed to disable peer after approval error: ' . $rollbackError->getMessage());
            }
        }
        $reset = $pdo->prepare('UPDATE devices SET status = ?, updated_at = ? WHERE id = ? AND status = "provisioning"');
        $reset->execute([$previous, gmdate('c'), $id]);
        return 'failed';
    }
}

/**
 * Sliding-window limit per client address. Records the attempt and returns true
 * if it is allowed. Refused attempts are not recorded, so a lock always expires.
 */
function hsvp_take_attempt(PDO $pdo, string $bucket, int $max, int $window): bool {
    $ip = (string)($_SERVER['REMOTE_ADDR'] ?? 'unknown');
    $pdo->exec('PRAGMA busy_timeout = 5000');
    $pdo->exec('CREATE TABLE IF NOT EXISTS attempts (bucket TEXT NOT NULL, ip TEXT NOT NULL, at INTEGER NOT NULL)');
    // Take the write lock first so parallel requests cannot all pass the count.
    $pdo->exec('BEGIN IMMEDIATE');
    $pdo->prepare('DELETE FROM attempts WHERE bucket = ? AND at <= ?')->execute([$bucket, time() - $window]);
    $count = $pdo->prepare('SELECT COUNT(*) FROM attempts WHERE bucket = ? AND ip = ?');
    $count->execute([$bucket, $ip]);
    $allowed = (int)$count->fetchColumn() < $max;
    if ($allowed) {
        $pdo->prepare('INSERT INTO attempts (bucket, ip, at) VALUES (?, ?, ?)')->execute([$bucket, $ip, time()]);
    }
    $pdo->exec('COMMIT');
    return $allowed;
}

function hsvp_clear_attempts(PDO $pdo, string $bucket): void {
    $pdo->prepare('DELETE FROM attempts WHERE bucket = ? AND ip = ?')
        ->execute([$bucket, (string)($_SERVER['REMOTE_ADDR'] ?? 'unknown')]);
}

/**
 * Other records that come from the same phone (same device hint), oldest first.
 * Used to recognise a reinstalled app, which creates a new key and a new record.
 */
function hsvp_matching_devices(PDO $pdo, string $id): array {
    $q = $pdo->prepare('SELECT o.id, o.fingerprint, o.display_name, o.owner_name, o.note, o.status, o.created_at
        FROM devices o JOIN devices n ON n.device_hint = o.device_hint
        WHERE n.id = ? AND n.device_hint <> "" AND o.id <> n.id
        ORDER BY o.created_at');
    $q->execute([$id]);
    return $q->fetchAll(PDO::FETCH_ASSOC);
}

/**
 * Approves a pending device and removes the one earlier record from the same phone.
 * The new device is approved first, so the user is never left without access.
 *
 * @return string 'replaced', 'not_replaceable', 'raced', 'failed' or 'old_kept'
 */
function hsvp_replace_device(PDO $pdo, string $id): string {
    $status = $pdo->prepare('SELECT status FROM devices WHERE id = ?');
    $status->execute([$id]);
    $matches = hsvp_matching_devices($pdo, $id);
    if ($status->fetchColumn() !== 'pending' || count($matches) !== 1) return 'not_replaceable';

    $result = hsvp_approve_device($pdo, $id);
    if ($result === 'not_approvable') return 'not_replaceable';
    if ($result !== 'approved') return $result;
    return hsvp_delete_device($pdo, (string)$matches[0]['id']) === 'deleted' ? 'replaced' : 'old_kept';
}
