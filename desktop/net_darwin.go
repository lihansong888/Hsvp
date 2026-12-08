//go:build darwin

package main

import (
	"errors"
	"net/netip"
	"os"
	"strings"
)

func platformReady() error {
	if os.Geteuid() != 0 {
		return errors.New("需要管理员权限：请用 sudo 运行本程序")
	}
	return nil
}

func inet(a netip.Addr) string {
	if a.Is4() {
		return "-inet"
	}
	return "-inet6"
}

func setupNetwork(name string, c tunConfig, endpoint netip.Addr) ([]func(), error) {
	var undo []func()
	if c.Address.Is4() {
		if _, err := run("ifconfig", name, "inet", c.Address.String(), c.Address.String(), "netmask", "255.255.255.255", "mtu", "1380", "up"); err != nil {
			return undo, err
		}
	} else if _, err := run("ifconfig", name, "inet6", c.Address.String(), "prefixlen", "128", "mtu", "1380", "up"); err != nil {
		return undo, err
	}

	// Keep the WireGuard packets on the old route.
	if out, err := run("route", "-n", "get", inet(endpoint), endpoint.String()); err == nil {
		var gw, ifc string
		for _, line := range strings.Split(out, "\n") {
			line = strings.TrimSpace(line)
			if v, ok := strings.CutPrefix(line, "gateway:"); ok {
				gw = strings.TrimSpace(v)
			}
			if v, ok := strings.CutPrefix(line, "interface:"); ok {
				ifc = strings.TrimSpace(v)
			}
		}
		if ifc != "" && ifc != name && ifc != "lo0" {
			args := []string{"-q", "-n", "add", inet(endpoint), "-host", endpoint.String()}
			if _, err := netip.ParseAddr(gw); err == nil {
				args = append(args, gw)
			} else {
				args = append(args, "-interface", ifc)
			}
			if _, err := run("route", args...); err != nil {
				return undo, err
			}
			undo = append(undo, func() {
				_, _ = run("route", "-q", "-n", "delete", inet(endpoint), "-host", endpoint.String())
			})
		}
	}

	for _, p := range routePrefixes(c.AllowedIPs) {
		if _, err := run("route", "-q", "-n", "add", inet(p.Addr()), p.String(), "-interface", name); err != nil && p.Addr().Is4() {
			return undo, err
		}
	}

	if len(c.DNS) > 0 {
		undo = append(undo, setDarwinDNS(c.DNS)...)
	}
	return undo, nil
}

// setDarwinDNS sets the DNS servers on every network service and remembers the old ones.
func setDarwinDNS(dns []netip.Addr) []func() {
	var undo []func()
	list, err := run("networksetup", "-listallnetworkservices")
	if err != nil {
		return nil
	}
	var servers []string
	for _, d := range dns {
		servers = append(servers, d.String())
	}
	for i, svc := range strings.Split(list, "\n") {
		svc = strings.TrimSpace(svc)
		if i == 0 || svc == "" || strings.HasPrefix(svc, "*") {
			continue
		}
		prev, _ := run("networksetup", "-getdnsservers", svc)
		var old []string
		if !strings.Contains(prev, "aren't any") {
			old = strings.Fields(prev)
		}
		if _, err := run("networksetup", append([]string{"-setdnsservers", svc}, servers...)...); err != nil {
			continue
		}
		svc := svc
		undo = append(undo, func() {
			if len(old) == 0 {
				old = []string{"Empty"}
			}
			_, _ = run("networksetup", append([]string{"-setdnsservers", svc}, old...)...)
		})
	}
	return undo
}
