//go:build linux

package main

import (
	"os"
	"strings"
	"testing"
)

// Real adapter test; only runs as root with HSVP_REAL_TUNNEL=1 (CI).
func TestRealTunnel(t *testing.T) {
	if os.Getenv("HSVP_REAL_TUNNEL") != "1" {
		t.Skip("set HSVP_REAL_TUNNEL=1 and run as root")
	}
	priv, _, _ := newKeyPair()
	_, peerPub, _ := newKeyPair()
	p := sampleProv()
	p.Peer.PublicKey = peerPub
	p.Peer.Endpoint = "127.0.0.1:51999"
	p.Peer.AllowedIPs = []string{"10.77.0.0/24"}
	p.Interface.DNS = nil
	c, err := buildConfig(priv, p)
	if err != nil {
		t.Fatal(err)
	}
	tun := newTunnel("")
	if err := tun.Ready(); err != nil {
		t.Fatal(err)
	}
	if err := tun.Up(c); err != nil {
		t.Fatal(err)
	}
	defer tun.Down()
	if !tun.Running() {
		t.Fatal("not running")
	}
	if out, _ := run("ip", "addr", "show", "dev", "hsvp"); !strings.Contains(out, "10.8.0.2") {
		t.Fatalf("address missing: %s", out)
	}
	if out, _ := run("ip", "route", "show", "dev", "hsvp"); !strings.Contains(out, "10.77.0.0/24") {
		t.Fatalf("route missing: %s", out)
	}
	if out, _ := run("wg", "show", "hsvp"); out != "" && !strings.Contains(out, peerPub) {
		t.Fatalf("peer missing: %s", out)
	}
	if err := tun.Down(); err != nil {
		t.Fatal(err)
	}
	if out, err := run("ip", "link", "show", "hsvp"); err == nil {
		t.Fatalf("adapter still there: %s", out)
	}
}
