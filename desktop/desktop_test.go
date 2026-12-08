package main

import (
	"encoding/base64"
	"encoding/json"
	"net/http"
	"net/http/httptest"
	"strings"
	"testing"
)

func TestFingerprintVector(t *testing.T) {
	if got := fingerprint("abcdefghijklmnopqrstuvwxyz0123456789ABCDEFG="); got != "604DE98BC8655E5B" {
		t.Fatalf("fingerprint = %s", got)
	}
}

func TestKeyPair(t *testing.T) {
	priv, pub, err := newKeyPair()
	if err != nil {
		t.Fatal(err)
	}
	for _, k := range []string{priv, pub} {
		raw, err := base64.StdEncoding.DecodeString(k)
		if err != nil || len(raw) != 32 || !pskPattern.MatchString(k) {
			t.Fatalf("bad key %q", k)
		}
	}
	if priv == pub {
		t.Fatal("same key")
	}
}

func sampleProv() provisioning {
	var p provisioning
	psk := strings.Repeat("A", 43) + "="
	p.Interface.Address = "10.8.0.2/32"
	p.Interface.DNS = []string{"1.1.1.1"}
	p.Peer.PublicKey = strings.Repeat("B", 43) + "="
	p.Peer.PresharedKey = &psk
	p.Peer.Endpoint = "vpn.example.com:51820"
	p.Peer.AllowedIPs = []string{"0.0.0.0/0"}
	p.Peer.PersistentKeepalive = 25
	return p
}

func TestBuildConfig(t *testing.T) {
	conf, err := buildConfig("PRIV", sampleProv())
	if err != nil || !strings.Contains(conf, "PrivateKey = PRIV\n") || !strings.Contains(conf, "Endpoint = vpn.example.com:51820\n") {
		t.Fatalf("conf=%q err=%v", conf, err)
	}
	bad := sampleProv()
	bad.Interface.DNS = []string{"1.1.1.1\n[Peer]"}
	if _, err := buildConfig("PRIV", bad); err == nil {
		t.Fatal("injection accepted")
	}
	bad = sampleProv()
	bad.Peer.AllowedIPs = nil
	if _, err := buildConfig("PRIV", bad); err == nil {
		t.Fatal("empty allowed ips accepted")
	}
}

func TestAPIClientRules(t *testing.T) {
	if _, err := newAPIClient("http://example.com/x"); err == nil {
		t.Fatal("plain http accepted")
	}
	if _, err := newAPIClient("http://127.0.0.1:1/x"); err != nil {
		t.Fatal(err)
	}
}

type fakeTunnel struct {
	up       bool
	ups      int
	readyErr error
}

func (f *fakeTunnel) Ready() error    { return f.readyErr }
func (f *fakeTunnel) Up(string) error { f.up = true; f.ups++; return nil }
func (f *fakeTunnel) Down() error     { f.up = false; return nil }
func (f *fakeTunnel) Running() bool   { return f.up }

func TestLifecycle(t *testing.T) {
	status := "pending"
	code := 200
	srv := httptest.NewServer(http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) {
		switch {
		case r.Method == "POST" && r.URL.Path == "/device-enrollments":
			var in map[string]string
			_ = json.NewDecoder(r.Body).Decode(&in)
			if in["platform"] == "" || len(in["public_key"]) != 44 {
				w.WriteHeader(422)
				return
			}
			w.WriteHeader(201)
			_, _ = w.Write([]byte(`{"device_id":"11111111-1111-1111-1111-111111111111","status":"pending","device_token":"tok"}`))
		case strings.HasPrefix(r.URL.Path, "/device-enrollments/"):
			if r.Header.Get("Authorization") != "Bearer tok" {
				w.WriteHeader(401)
				return
			}
			if code != 200 {
				w.WriteHeader(code)
				return
			}
			_, _ = w.Write([]byte(`{"status":"` + status + `"}`))
		case r.URL.Path == "/devices/me/config":
			p := sampleProv()
			_ = json.NewEncoder(w).Encode(p)
		}
	}))
	defer srv.Close()

	st, _ := newStore(t.TempDir())
	api, _ := newAPIClient(srv.URL)
	tun := &fakeTunnel{}
	a := newApp(st, api, tun)

	a.sync()
	if v := a.current(); v.Phase != phasePending || v.Fingerprint == "" {
		t.Fatalf("want pending, got %+v", v)
	}
	status = "approved"
	a.sync()
	if a.current().Phase != phaseReady {
		t.Fatalf("want ready, got %+v", a.current())
	}
	a.connect()
	if a.current().Phase != phaseOn || !tun.up {
		t.Fatalf("want on, got %+v", a.current())
	}
	// Two network failures while connected drop the tunnel, then it returns.
	code = 500
	a.sync()
	a.sync()
	a.sync()
	if tun.up {
		t.Fatal("tunnel should be down after failures")
	}
	code = 200
	a.sync()
	if !tun.up || a.current().Phase != phaseOn {
		t.Fatalf("tunnel should be restored: %+v", a.current())
	}
	status = "suspended"
	a.sync()
	if tun.up || a.current().Phase != phaseBlocked {
		t.Fatalf("suspend must drop tunnel: %+v", a.current())
	}
	status = "approved"
	a.sync()
	if tun.up || a.current().Phase != phaseReady {
		t.Fatalf("re-approved device must wait for the user: %+v", a.current())
	}
	code = 401
	a.sync()
	if a.current().Phase != phaseRemoved {
		t.Fatalf("want removed: %+v", a.current())
	}
	if err := a.reset(); err != nil {
		t.Fatal(err)
	}
	code = 200
	status = "pending"
	a.sync()
	if a.current().Phase != phasePending {
		t.Fatalf("re-register failed: %+v", a.current())
	}
}

func TestHandlerAuth(t *testing.T) {
	st, _ := newStore(t.TempDir())
	api, _ := newAPIClient("http://127.0.0.1:1")
	a := newApp(st, api, &fakeTunnel{})
	h := newHandler(a, "secret", "127.0.0.1:9")
	do := func(method, path, host string, hdr map[string]string, cookie bool) int {
		r := httptest.NewRequest(method, path, nil)
		r.Host = host
		for k, v := range hdr {
			r.Header.Set(k, v)
		}
		if cookie {
			r.AddCookie(&http.Cookie{Name: cookieName, Value: "secret"})
		}
		w := httptest.NewRecorder()
		h.ServeHTTP(w, r)
		return w.Code
	}
	if c := do("GET", "/api/state", "127.0.0.1:9", nil, false); c != 403 {
		t.Fatalf("no cookie: %d", c)
	}
	if c := do("GET", "/api/state", "evil.com", nil, true); c != 403 {
		t.Fatalf("bad host: %d", c)
	}
	if c := do("GET", "/api/state", "127.0.0.1:9", nil, true); c != 200 {
		t.Fatalf("ok: %d", c)
	}
	if c := do("POST", "/api/disconnect", "127.0.0.1:9", nil, true); c != 403 {
		t.Fatalf("missing header: %d", c)
	}
	if c := do("POST", "/api/disconnect", "127.0.0.1:9", map[string]string{"X-HSVP": "1"}, true); c != 200 {
		t.Fatalf("post ok: %d", c)
	}
	if c := do("GET", "/?t=secret", "127.0.0.1:9", nil, false); c != 303 {
		t.Fatalf("token handoff: %d", c)
	}
	if c := do("GET", "/?t=wrong", "127.0.0.1:9", nil, false); c != 403 {
		t.Fatalf("wrong token: %d", c)
	}
}
