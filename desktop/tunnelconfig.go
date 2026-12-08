package main

import (
	"errors"
	"fmt"
	"regexp"
	"strings"
)

var pskPattern = regexp.MustCompile(`^[A-Za-z0-9+/]{43}=$`)

func singleLine(v string) bool {
	return strings.TrimSpace(v) != "" && !strings.ContainsAny(v, "\r\n")
}

// buildConfig turns the backend's public parameters and this computer's private
// key into a WireGuard configuration. Every value is checked first so that a
// bad response can never inject extra configuration lines.
func buildConfig(privateKey string, p provisioning) (string, error) {
	if !singleLine(privateKey) {
		return "", errors.New("设备密钥无效")
	}
	if !singleLine(p.Interface.Address) {
		return "", errors.New("无效的设备隧道地址")
	}
	if !singleLine(p.Peer.PublicKey) {
		return "", errors.New("无效的服务器公钥")
	}
	if !singleLine(p.Peer.Endpoint) || !strings.Contains(p.Peer.Endpoint, ":") {
		return "", errors.New("无效的服务器连接地址")
	}
	if len(p.Peer.AllowedIPs) == 0 {
		return "", errors.New("缺少管理员分配的访问网段")
	}
	for _, v := range append(append([]string{}, p.Peer.AllowedIPs...), p.Interface.DNS...) {
		if !singleLine(v) {
			return "", errors.New("访问网段或 DNS 格式无效")
		}
	}
	if p.Peer.PersistentKeepalive < 0 || p.Peer.PersistentKeepalive > 65535 {
		return "", errors.New("Keepalive 参数无效")
	}
	if p.Peer.PresharedKey != nil && !pskPattern.MatchString(*p.Peer.PresharedKey) {
		return "", errors.New("无效的预共享密钥")
	}

	var b strings.Builder
	b.WriteString("[Interface]\n")
	fmt.Fprintf(&b, "PrivateKey = %s\n", privateKey)
	fmt.Fprintf(&b, "Address = %s\n", p.Interface.Address)
	if len(p.Interface.DNS) > 0 {
		fmt.Fprintf(&b, "DNS = %s\n", strings.Join(p.Interface.DNS, ", "))
	}
	b.WriteString("\n[Peer]\n")
	fmt.Fprintf(&b, "PublicKey = %s\n", p.Peer.PublicKey)
	if p.Peer.PresharedKey != nil {
		fmt.Fprintf(&b, "PresharedKey = %s\n", *p.Peer.PresharedKey)
	}
	fmt.Fprintf(&b, "Endpoint = %s\n", p.Peer.Endpoint)
	fmt.Fprintf(&b, "AllowedIPs = %s\n", strings.Join(p.Peer.AllowedIPs, ", "))
	if p.Peer.PersistentKeepalive > 0 {
		fmt.Fprintf(&b, "PersistentKeepalive = %d\n", p.Peer.PersistentKeepalive)
	}
	return b.String(), nil
}
