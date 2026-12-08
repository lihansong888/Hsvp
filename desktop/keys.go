package main

import (
	"crypto/ecdh"
	"crypto/rand"
	"crypto/sha256"
	"encoding/base64"
	"fmt"
)

// newKeyPair creates a WireGuard (Curve25519) key pair, both base64 encoded.
func newKeyPair() (private, public string, err error) {
	raw := make([]byte, 32)
	if _, err = rand.Read(raw); err != nil {
		return "", "", err
	}
	// Clamp as `wg genkey` does.
	raw[0] &= 248
	raw[31] = (raw[31] & 127) | 64
	key, err := ecdh.X25519().NewPrivateKey(raw)
	if err != nil {
		return "", "", err
	}
	return base64.StdEncoding.EncodeToString(raw),
		base64.StdEncoding.EncodeToString(key.PublicKey().Bytes()), nil
}

// fingerprint matches the one the Android app and the admin console show:
// the first 8 bytes of SHA-256 over the base64 public key text, upper-case hex.
func fingerprint(publicKey string) string {
	sum := sha256.Sum256([]byte(publicKey))
	return fmt.Sprintf("%X", sum[:8])
}
