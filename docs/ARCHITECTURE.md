# Hsvp architecture and product experience

## Purpose and scope

Hsvp (HS飞速) is a simple client for the owner and explicitly authorized people to securely access the owner's private network and servers. It is not a public proxy service. All provisioning and administration must remain scoped to that private network and its authorized devices.

## User experience

The client is designed for non-technical users:
- Home screen: connection state, one prominent connect/disconnect button, device/configuration state, selected private-network node, and connection duration.
- No server address, port, key, or raw configuration details on the home screen.
- Device identity and any temporary/manual provisioning controls live under Settings.
- Once the management backend is available, ordinary users should not need to import configuration files or manually enter technical settings.

## Administration experience

A small administrator console owns the operational complexity:
1. Device management: review enrollment, approve, suspend, restore, and revoke an individual device.
2. Server management: register and monitor private-network nodes.
3. Connection records: basic device connection and disconnection events.
4. Announcements and maintenance notices.
5. System settings and administrator accounts.

The backend must issue a unique configuration for each approved device. Private keys are generated and retained on the device; the backend stores the public key and device authorization metadata.

## Deployment model

- Phase 1 uses one existing WireGuard server.
- The data model includes a node identifier from the beginning, so additional privately owned nodes can be added later without redesigning the client.
- Multiple nodes are separate WireGuard endpoints; bandwidth is not automatically aggregated.
- Do not alter the existing VPS or WireGuard server configuration during client development unless the owner explicitly approves a reviewed change.

## Platforms

- Android: Kotlin with the official WireGuard Tunnel Library.
- Windows: C#/.NET UI with the official WireGuard for Windows tunnel service.
- Later platforms can be evaluated after Android and Windows are stable.

## Security model

- Each device has a unique WireGuard key pair.
- Generate private keys locally; protect private keys using platform secure storage.
- Register each device independently with the administrator.
- Support individual device suspension and revocation.
- Never expose private keys to the backend, logs, support tickets, or source control.
- Authorization state, configuration version, node identifier, and revocation state must be represented consistently across platforms.

## Development order

1. Complete and test the simplified Android client.
2. Build the administrator backend for device enrollment, approval, suspension/revocation, and per-device configuration issuance.
3. Integrate automatic enrollment and configuration retrieval into Android.
4. Test reconnect behavior, network switching, and failure recovery.
5. Build the Windows client against the same device and authorization model.
6. Add multi-node administration when a second server is actually purchased and approved.
