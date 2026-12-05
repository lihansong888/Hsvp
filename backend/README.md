# HS飞速 provisioning API

HS飞速 registers Android devices and controls access to an owner-managed private WireGuard network. Android generates its own WireGuard private key; only the public key is sent to this backend.

## Requirements

- PHP 8.1+
- PDO SQLite
- HTTPS for both this API and the wg-easy management endpoint
- A wg-easy v15.5.0 image built from the pinned upstream tag with the patch in `patches/wg-easy-v15.5.0/`

## PHP-FPM environment

Set these values in the PHP-FPM pool or hosting environment, never in public files:

- `HSVP_API_PREFIX`: set to `/hsvp/api/v1` when using the existing `vpn.lihansong.top` host and `/hsvp/` path (the default remains `/api/v1` for a dedicated hostname).
- `HSVP_DB_PATH`: absolute SQLite path outside the public web root, for example `/www/server/hs-vpn-data/hsvp.sqlite`
- `HSVP_ADMIN_TOKEN`: random secret of at least 32 bytes for direct API administration
- `HSVP_ADMIN_PASSWORD`: separate strong password for the browser admin page
- `HSVP_WG_EASY_API_URL`: HTTPS root URL of the patched wg-easy instance, for example `https://vpn.example.com`
- `HSVP_WG_EASY_API_TOKEN`: random hex secret shared with wg-easy's `HSVP_PROVISIONING_TOKEN`

Generate a token with `openssl rand -hex 32`. Set the same value as `HSVP_WG_EASY_API_TOKEN` in PHP-FPM and `HSVP_PROVISIONING_TOKEN` in the patched wg-easy container. This is a dedicated machine-to-machine token, not the wg-easy administrator password. Do not put it into Android, JavaScript, the admin HTML, or the Git repository.

For this deployment, keep the existing wg-easy site on `https://vpn.lihansong.top` and mount the PHP app under `/hsvp/` on that same host. Set `HSVP_API_PREFIX=/hsvp/api/v1`; route `/hsvp/api/v1/*` to `backend/public/index.php` while preserving the original request URI, and route `/hsvp/admin.php` to `backend/public/admin.php`. The Android API base URL will be `https://vpn.lihansong.top/hsvp/api/v1`, and the admin page will be `https://vpn.lihansong.top/hsvp/admin.php`. Do not proxy `/hsvp/` to the wg-easy container. Keep the SQLite database outside the public web root. A merge-ready Nginx location template is provided at `backend/deploy/nginx-vpn-lihansong-top.conf.example`; replace its PHP-FPM socket and absolute filesystem path placeholders, then merge its locations into the existing HTTPS server block without replacing the current wg-easy proxy.

## Device API

- `POST /api/v1/device-enrollments`: register a device public key; returns a device bearer token once and sets the device to pending.
- `GET /api/v1/device-enrollments/{device_id}`: read the device's current state using its bearer token.
- `GET /api/v1/devices/me/config`: return only the configuration associated with the authenticated device token, after successful approval.

## Administrator API

Send `Authorization: Bearer <HSVP_ADMIN_TOKEN>`:

- `GET /api/v1/admin/devices?status=pending`
- `POST /api/v1/admin/devices/{id}/approve`
- `POST /api/v1/admin/devices/{id}/suspend`
- `POST /api/v1/admin/devices/{id}/restore` (suspended devices only; revocation is final)
- `POST /api/v1/admin/devices/{id}/delete` (pending or revoked records only; remove the disabled client in wg-easy separately)
- `POST /api/v1/admin/devices/{id}/revoke`

Approval no longer accepts manually typed IP addresses, PSKs, or endpoints. It calls the patched wg-easy provisioning API. wg-easy validates the device public key, allocates unique IPv4/IPv6 addresses from its configured CIDRs, generates a PSK on the server, persists the peer, and synchronizes WireGuard. Only after that succeeds does the PHP backend mark the device approved and store the returned device configuration.

Suspending or revoking a device first disables its wg-easy peer. If the wg-easy request fails, the PHP backend returns an error and does not claim that the device was disabled. Revocation disables the peer and retains the wg-easy record for audit; it does not silently delete historical peer data.

## WireGuard backport

The source patch targets **only** upstream `wg-easy/wg-easy v15.5.0`. The CI workflow checks out that exact tag, applies the patch, adds the migration snapshot and journal entry, then runs source-contract checks, typecheck, lint, formatting, build, and unit tests.

The PHP bridge uses two paths on the patched wg-easy instance:

- `POST /api/provisioning/clients`: create and synchronize a device-held-key peer, then return the server-side network parameters.
- `PATCH /api/provisioning/clients/{client_id}`: enable or disable that device peer.

The device private key is never sent to wg-easy or PHP. The patch blocks server-generated configuration downloads and one-time configuration links for device-held-key clients. It also leaves the existing wg-easy administrator authentication and Docker permissions out of the PHP integration.

**Do not point PHP at an unpatched stock v15.5.0 container.** The dedicated provisioning endpoints do not exist in stock v15.5.0. Do not replace or upgrade a running server until the patched image has passed CI and has been validated in an isolated test environment with a disposable database.

Back up the SQLite database before any later deployment. This repository's CI validation does not deploy to a VPS and does not modify a running WireGuard server.
