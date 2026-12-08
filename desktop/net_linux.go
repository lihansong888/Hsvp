//go:build linux

package main

import (
	"errors"
	"net/netip"
	"os"
	"os/exec"
	"strings"
)

func platformReady() error {
	if os.Geteuid() != 0 {
		return errors.New("需要管理员权限：请用 sudo 运行本程序")
	}
	if _, err := exec.LookPath("ip"); err != nil {
		return errors.New("缺少 ip 命令（iproute2）")
	}
	if _, err := os.Stat("/dev/net/tun"); err != nil {
		return errors.New("系统不支持虚拟网卡（缺少 /dev/net/tun）")
	}
	return nil
}

func fam(a netip.Addr) string {
	if a.Is4() {
		return "-4"
	}
	return "-6"
}

// setupNetwork gives the adapter its address, routes and DNS. The returned
// functions undo it in reverse order and are also returned on error.
func setupNetwork(name string, c tunConfig, endpoint netip.Addr) ([]func(), error) {
	var undo []func()
	bits := "/32"
	if c.Address.Is6() {
		bits = "/128"
	}
	if _, err := run("ip", "addr", "add", c.Address.String()+bits, "dev", name); err != nil {
		return undo, err
	}
	if _, err := run("ip", "link", "set", "mtu", "1380", "up", "dev", name); err != nil {
		return undo, err
	}

	// Keep the WireGuard packets themselves on the old route, or they would loop.
	if out, err := run("ip", fam(endpoint), "route", "get", endpoint.String()); err == nil {
		f := strings.Fields(out)
		args := []string{fam(endpoint), "route", "replace", endpoint.String() + map[bool]string{true: "/32", false: "/128"}[endpoint.Is4()]}
		dev := ""
		for i := 0; i+1 < len(f); i++ {
			switch f[i] {
			case "via":
				args = append(args, "via", f[i+1])
			case "dev":
				dev = f[i+1]
			}
		}
		if dev != "" && dev != "lo" {
			args = append(args, "dev", dev)
			if _, err := run("ip", args...); err != nil {
				return undo, err
			}
			target := args[3]
			undo = append(undo, func() { _, _ = run("ip", fam(endpoint), "route", "del", target) })
		}
	}

	for _, p := range routePrefixes(c.AllowedIPs) {
		if _, err := run("ip", fam(p.Addr()), "route", "add", p.String(), "dev", name); err != nil && p.Addr().Is4() {
			return undo, err
		}
	}

	if len(c.DNS) > 0 {
		if _, err := exec.LookPath("resolvectl"); err == nil {
			args := []string{"dns", name}
			for _, d := range c.DNS {
				args = append(args, d.String())
			}
			if _, err := run("resolvectl", args...); err == nil {
				if fullTunnel(c.AllowedIPs) {
					_, _ = run("resolvectl", "domain", name, "~.")
				}
				undo = append(undo, func() { _, _ = run("resolvectl", "revert", name) })
			}
		}
	}
	return undo, nil
}
