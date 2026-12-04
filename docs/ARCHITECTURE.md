# Hsvp architecture

## Purpose
Hsvp (HS飞速) is a client for the owner and explicitly authorized users to securely access the owner's private network and servers. It is not a public proxy service.

## Initial platforms
- Android: Kotlin, using the official WireGuard Tunnel Library.
- Windows: C#/.NET user interface with the official WireGuard for Windows embeddable tunnel service.
- Later: iOS/iPadOS, macOS, and Linux, subject to platform-specific implementation.

## Security model
- Each device has its own WireGuard key pair.
- Generate private keys on the device and keep private keys local.
- Register each device separately with the administrator.
- Support administrator revocation of an individual device.
- Do not change the existing VPS or WireGuard server configuration as part of the initial client scaffold.

## Shared client model
Keep platform-independent concepts consistent: device identity, authorization state, configuration version, connection state, and revocation state. Platform-specific tunnel operations remain in each native client.

## Development order
1. Establish the Android project and verify it builds.
2. Add authorized-device enrollment and configuration import.
3. Add connect, disconnect, and status handling.
4. Establish the Windows client using the official Windows tunnel service.
5. Add cross-platform administration and release automation.

## Current scope
The first milestone is Android and Windows client development for private-network access by the owner and explicitly authorized users. Existing server settings remain unchanged until separately reviewed and explicitly approved.
