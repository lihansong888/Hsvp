# wg-easy v15.5.0 device-held-key implementation map

Upstream pin:
- Tag: `v15.5.0`
- Annotated tag object: `d2f362ef02fc557bf7dd0e2316396c622680a1a6`
- Do not target `master` or silently upgrade the running service.

The repository now contains an experimental source patch and CI validation workflow. It is not yet production-deployable. No server has been changed.

## Confirmed source entry points

| Concern | v15.5.0 source |
|---|---|
| Client DB schema | `src/server/database/repositories/client/schema.ts` |
| Client creation/update schemas | `src/server/database/repositories/client/types.ts` |
| Standard client creation | `src/server/database/repositories/client/service.ts` (`create`) |
| Existing-key insert | same file (`createFromExisting`) |
| Standard create API | `src/server/api/client/index.post.ts` |
| Server config persistence and sync | `src/server/utils/WireGuard.ts` (`saveConfig`) |
| Server Peer rendering | `src/server/utils/wgHelper.ts` (`generateServerPeer`) |
| Client config rendering | same file (`generateClientConfig`) |
| Config download | `src/server/api/client/[clientId]/configuration.get.ts` |
| QR code | `src/server/api/client/[clientId]/qrcode.svg.get.ts` |
| One-time-link creation | `src/server/api/client/[clientId]/generateOneTimeLink.post.ts` |
| One-time-link download | `src/server/routes/cnf/[oneTimeLink].ts` |

## Confirmed behavior and constraints

1. The v15.5.0 client table declares `private_key` and `pre_shared_key` NOT NULL.
2. `ClientCreateSchema` accepts only `name` and `expiresAt`; standard `create()` generates both client private key and public key on the server.
3. `createFromExisting()` accepts an explicit public/private key pair and PSK, but does not allocate addresses. It reads user defaults and inserts a row; it does not call `WireGuard.saveConfig()`.
4. Standard `create()` allocates IPv4 and IPv6 addresses inside a database transaction, based on the interface CIDRs and existing clients. A device-held-key creation path must preserve collision-safe address allocation.
5. The API caller must persist/sync the interface after successful insertion. `WireGuard.saveConfig()` writes the database-derived config and runs `wg syncconf`, then rebuilds firewall rules.
6. `generateServerPeer()` always emits `PresharedKey`. A server-generated valid PSK is required unless the upstream schema and renderer are deliberately migrated together.
7. `generateClientConfig()` always emits `PrivateKey`. A device-held-key client must be rejected by the config and QR render paths; hiding UI controls is not sufficient.
8. The one-time-link download route calls `WireGuard.getClientConfiguration()` directly. It must reject device-held-key clients too. The generation route should also reject them to avoid issuing a useless link.
9. The config download and QR routes call the same configuration renderer and therefore need explicit, server-side protection or a shared guard.
10. The existing-key insert path is not sufficient by itself: IP allocation, sync failure handling, and rollback/cleanup must be implemented and tested.

## Required implementation design

- Add an explicit persisted client mode (for example, `deviceHeldKey`) rather than inferring it from an empty key.
- Make the schema migration reversible where practical and preserve all existing clients.
- Keep a non-empty, valid server-generated PSK for each device-held peer.
- Accept and validate a device-generated public key only through a narrowly scoped authenticated provisioning path; never accept a client private key.
- Allocate addresses with the same CIDR-aware collision checks as standard creation, within a transaction.
- After insert, call the existing WireGuard persistence/sync path. If sync fails, remove the newly inserted row and restore/sync the previous state before returning an error.
- Reject config download, QR generation, one-time-link creation, and one-time-link redemption for device-held-key clients at the server boundary.
- Ensure disable, revoke, expiry, and container restart all rebuild the peer set from persisted state.
- Never expose the wg-easy administrator credential or Docker socket to the Android app or PHP provisioning backend.

## Required test gates before deployment

1. Apply the patch to the exact `v15.5.0` tag in CI.
2. Run formatting, lint, type-check, and upstream test suites.
3. Migrate a disposable copy of a v15.5.0 database containing existing clients; verify existing clients remain usable.
4. Provision a device-generated public key and verify the server peer appears after config sync.
5. Verify the client private key never appears in server DB, logs, API responses, generated config, QR, or one-time-link response.
6. Verify config download, QR, one-time-link creation and redemption all reject device-held-key clients.
7. Verify duplicate keys and address collisions are rejected.
8. Verify disable/revoke and restart remove or restore peers correctly.
9. Run an end-to-end Android handshake test in an isolated environment before considering any production rollout.

**Status (2026-12-05):** the experimental v15.5.0 patch, PHP provisioning bridge, and Android client are committed. The patch passed source-contract checks, TypeScript typecheck, lint, formatting, production build, migration smoke test, and upstream test comparison (63 pass; the same 3 `trustedProxy` tests fail on pristine upstream and patched trees).

The isolated runtime CI run `47463314012` completed successfully on commit `cc7133039af7b1fb856e60262965295ea4f8c3bc`:
- Built the patched wg-easy v15.5.0 Docker image and booted it in a disposable CI container.
- Provisioned a real kernel WireGuard peer and verified the peer appeared on the live interface.
- Verified idempotent retry with the same device public key.
- Disabled and re-enabled the peer through the provisioning API and verified live peer removal/restoration.
- Ran the PHP backend against that disposable wg-easy instance: device enrollment, administrator approval, configuration delivery, suspend/config denial, and revoke were successful; disabled/revoked peers were absent from the live interface.
- Configured a temporary host-side WireGuard client using the exact network parameters returned by the PHP API and verified a real client/server handshake.
- Uploaded CI-only image artifact `15908043033` (`hsvp-wg-easy-v15.5.0-device-key-image`, 14-day retention). It is a test artifact, not a production deployment package.

The CI runner lacks the iptables kernel modules needed to test NAT/forwarding, so firewall commands are stubbed in this isolated test. The handshake proves peer keys, PSK, UDP endpoint and live WireGuard exchange; it does not prove internet routing or Android VPN-service behavior.

**Latest Android CI (2026-12-05):** run `47462659150` completed successfully on commit `e3a0df75a3136a8e447b25244b4bd7a993150e3e`. PHP syntax, approval-state tests, device enrollment API E2E, Android compile-check, and Android emulator instrumentation tests all passed. The instrumentation run covers Keystore-backed key/token persistence, WireGuard config construction, and app startup smoke coverage. The preceding run `47462606221` was cancelled by the branch concurrency rule when the newer commit superseded it; this is expected and the newer run passed.

The workflow intentionally builds and uploads an installable debug APK only for `workflow_dispatch`, after an HTTPS management API URL ending in `/api/v1` is supplied. The successful push CI run did not create an APK artifact. The workflow currently has no release signing or public release upload step; do not treat a CI test pass as an installable release.

**Still unverified:** Android real-device VPN permission and handshake/revocation tests, formal PHP API deployment, and production rollout. Do not deploy this build to the production VPS.Android persistence hardening: device identity and one-time provisioning token are synchronously committed before registration/approval continues. Android compile-check passed in run `47457435693`.
