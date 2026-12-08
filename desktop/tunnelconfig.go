package main

import (
	"encoding/base64"
	"encoding/hex"
	"errors"
	"fmt"
	"net"
	"net/netip"
	"regexp"
	"strconv"
	"strings"
)

var keyPattern = regexp.MustCompile(`^[A-Za-z0-9+/]{43}=$`)

type tunConfig struct {
	PrivateKey string
	Address    netip.Addr
	DNS        []netip.Addr
	PublicKey  string
	PSK        string // empty when unused
	Endpoint   string // host:port
	AllowedIPs []netip.Prefix
	Keepalive  int
}

// buildConfig checks everything the backend returned and combines it with this
// computer's private key. Nothing unchecked ever reaches a command line.
func buildConfig(privateKey string, p provisioning) (tunConfig, error) {
	var c tunConfig
	if !keyPattern.MatchString(privateKey) {
		return c, errors.New("设备密钥无效")
	}
	c.PrivateKey = privateKey

	addr, err := parseAddress(p.Interface.Address)
	if err != nil {
		return c, errors.New("无效的设备隧道地址：" + p.Interface.Address)
	}
	c.Address = addr

	for _, d := range p.Interface.DNS {
		a, err := netip.ParseAddr(strings.TrimSpace(d))
		if err != nil {
			return c, errors.New("DNS 格式无效")
		}
		c.DNS = append(c.DNS, a)
	}

	if !keyPattern.MatchString(p.Peer.PublicKey) {
		return c, errors.New("无效的服务器公钥")
	}
	c.PublicKey = p.Peer.PublicKey
	if p.Peer.PresharedKey != nil {
		if !keyPattern.MatchString(*p.Peer.PresharedKey) {
			return c, errors.New("无效的预共享密钥")
		}
		c.PSK = *p.Peer.PresharedKey
	}

	host, port, err := net.SplitHostPort(strings.TrimSpace(p.Peer.Endpoint))
	if n, perr := strconv.Atoi(port); err != nil || host == "" || perr != nil || n < 1 || n > 65535 ||
		strings.ContainsAny(host, " \t\r\n") {
		return c, errors.New("无效的服务器连接地址")
	}
	c.Endpoint = net.JoinHostPort(host, port)

	if len(p.Peer.AllowedIPs) == 0 {
		return c, errors.New("缺少管理员分配的访问网段")
	}
	for _, s := range p.Peer.AllowedIPs {
		pf, err := netip.ParsePrefix(strings.TrimSpace(s))
		if err != nil {
			return c, errors.New("访问网段格式无效")
		}
		c.AllowedIPs = append(c.AllowedIPs, pf.Masked())
	}
	if p.Peer.PersistentKeepalive < 0 || p.Peer.PersistentKeepalive > 65535 {
		return c, errors.New("Keepalive 参数无效")
	}
	c.Keepalive = p.Peer.PersistentKeepalive
	return c, nil
}

func hexKey(b64 string) (string, error) {
	raw, err := base64.StdEncoding.DecodeString(b64)
	if err != nil || len(raw) != 32 {
		return "", errors.New("密钥格式错误")
	}
	return hex.EncodeToString(raw), nil
}

// uapi renders the WireGuard userspace configuration; endpoint must already be an IP:port.
func (c tunConfig) uapi(endpoint netip.AddrPort) (string, error) {
	priv, err := hexKey(c.PrivateKey)
	if err != nil {
		return "", err
	}
	pub, err := hexKey(c.PublicKey)
	if err != nil {
		return "", err
	}
	var b strings.Builder
	fmt.Fprintf(&b, "private_key=%s\nreplace_peers=true\npublic_key=%s\n", priv, pub)
	if c.PSK != "" {
		psk, err := hexKey(c.PSK)
		if err != nil {
			return "", err
		}
		fmt.Fprintf(&b, "preshared_key=%s\n", psk)
	}
	fmt.Fprintf(&b, "endpoint=%s\npersistent_keepalive_interval=%d\nreplace_allowed_ips=true\n", endpoint, c.Keepalive)
	for _, p := range c.AllowedIPs {
		fmt.Fprintf(&b, "allowed_ip=%s\n", p)
	}
	return b.String(), nil
}

// routePrefixes splits a default route in two halves so that it wins over the
// existing default route without replacing it.
func routePrefixes(allowed []netip.Prefix) []netip.Prefix {
	var out []netip.Prefix
	for _, p := range allowed {
		if p.Bits() == 0 {
			if p.Addr().Is4() {
				out = append(out, netip.MustParsePrefix("0.0.0.0/1"), netip.MustParsePrefix("128.0.0.0/1"))
			} else {
				out = append(out, netip.MustParsePrefix("::/1"), netip.MustParsePrefix("8000::/1"))
			}
			continue
		}
		out = append(out, p)
	}
	return out
}

func fullTunnel(allowed []netip.Prefix) bool {
	for _, p := range allowed {
		if p.Bits() == 0 {
			return true
		}
	}
	return false
}

// parseAddress accepts "10.8.0.2", "10.8.0.2/24" or a comma separated list of
// them, and returns the first IPv4 address (or else the first address).
func parseAddress(raw string) (netip.Addr, error) {
	var first netip.Addr
	for _, part := range strings.Split(raw, ",") {
		part = strings.TrimSpace(part)
		if part == "" {
			continue
		}
		var a netip.Addr
		if pre, err := netip.ParsePrefix(part); err == nil {
			a = pre.Addr()
		} else if a, err = netip.ParseAddr(part); err != nil {
			return netip.Addr{}, err
		}
		if a.Is4() {
			return a, nil
		}
		if !first.IsValid() {
			first = a
		}
	}
	if !first.IsValid() {
		return netip.Addr{}, errors.New("empty")
	}
	return first, nil
}
