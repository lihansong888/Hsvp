# HS飞速 provisioning API

This service is for enrolling devices that are explicitly authorized to access an owner-managed private network.

## Requirements

- PHP 8.1+
- PDO SQLite extension
- HTTPS at the reverse proxy (the API intentionally does not implement TLS itself)

## Configure

Set these environment variables in the PHP-FPM pool or hosting environment:

- `HSVP_DB_PATH`: absolute SQLite path outside the public web root, e.g. `/www/server/hs-vpn-data/hsvp.sqlite`
- `HSVP_ADMIN_TOKEN`: a randomly generated secret of at least 32 bytes for API administration. Never put it in Android builds or public files.
- `HSVP_ADMIN_PASSWORD`: a separate strong password for the web admin page.

Point the web root at `backend/public`, or route `/api/v1/*` to `backend/public/index.php` with the hosting rewrite rules. The admin page is `https://your-host/admin.php`.

## API

Device endpoints:

- `POST /api/v1/device-enrollments`: register a device public key; returns a one-time displayed device bearer token and pending status.
- `GET /api/v1/device-enrollments/{device_id}`: poll approval state using the device bearer token.
- `GET /api/v1/devices/me/config`: return the approved device's server-side provisioning parameters.

Admin endpoints (send `Authorization: Bearer <HSVP_ADMIN_TOKEN>`):

- `GET /api/v1/admin/devices?status=pending`
- `POST /api/v1/admin/devices/{id}/approve`
- `POST /api/v1/admin/devices/{id}/suspend`
- `POST /api/v1/admin/devices/{id}/revoke`

Approval JSON:

```json
{
  "interface_address": "10.66.0.10/32",
  "dns_servers": [],
  "server_public_key": "SERVER_WIREGUARD_PUBLIC_KEY",
  "pre_shared_key": "OPTIONAL_44_CHARACTER_WIREGUARD_PSK",
  "endpoint": "your-owned-server.example:51820",
  "allowed_ips": ["10.66.0.0/24"],
  "persistent_keepalive": 25
}
```

`pre_shared_key` is optional. When supplied, it must be a standard 32-byte WireGuard PSK encoded as 44-character Base64. It is stored with the device provisioning data and returned only through that device's authenticated configuration endpoint. The Android app adds it to the peer configuration; the device private key remains local and is never uploaded.

The `allowed_ips` value must be limited to private-network ranges that the administrator explicitly intends to expose. Do not use this API to grant general internet routing.

## Important implementation boundary

This first API stores approval state and returns the admin-entered tunnel parameters. The minimal web admin page is included. It does **not** modify the running WireGuard server or create a peer. Before approving a device, its public key must be added to the owner-managed WireGuard server and its tunnel address reserved uniquely. Suspension/revocation blocks future API access; the server-side peer must also be disabled by the administrator.

Never upload a device private key. Keep the database and admin token outside the public web root. Back up the SQLite database securely.
