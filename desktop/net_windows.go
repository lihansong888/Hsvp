//go:build windows && amd64

package main

import (
	"crypto/sha256"
	_ "embed"
	"errors"
	"fmt"
	"net/netip"
	"os"
	"os/exec"
	"path/filepath"
	"strings"
)

// wintun.dll is the virtual network adapter driver; the build downloads it
// next to this file before compiling.
//
//go:embed wintun.dll
var wintunDLL []byte

func platformReady() error {
	check := exec.Command("net", "session")
	hideWindow(check)
	if check.Run() != nil {
		return errors.New("需要管理员权限：请右键本程序，选择“以管理员身份运行”")
	}
	exe, err := os.Executable()
	if err != nil {
		return err
	}
	path := filepath.Join(filepath.Dir(exe), "wintun.dll")
	if old, err := os.ReadFile(path); err == nil && sha256.Sum256(old) == sha256.Sum256(wintunDLL) {
		return nil
	}
	if err := os.WriteFile(path, wintunDLL, 0o644); err != nil {
		return fmt.Errorf("无法释放网卡驱动文件：%v（请把程序放到可写的文件夹再运行）", err)
	}
	return nil
}

func ps(script string) (string, error) {
	return run("powershell", "-NoProfile", "-NonInteractive", "-ExecutionPolicy", "Bypass", "-Command",
		"$ErrorActionPreference='Stop'; "+script)
}

func setupNetwork(name string, c tunConfig, endpoint netip.Addr) ([]func(), error) {
	var undo []func()
	bits := 32
	if c.Address.Is6() {
		bits = 128
	}
	if _, err := ps(fmt.Sprintf("New-NetIPAddress -InterfaceAlias '%s' -IPAddress '%s' -PrefixLength %d | Out-Null; "+
		"Set-NetIPInterface -InterfaceAlias '%s' -AddressFamily %s -NlMtuBytes 1380 -ErrorAction SilentlyContinue",
		name, c.Address, bits, name, map[bool]string{true: "IPv4", false: "IPv6"}[c.Address.Is4()])); err != nil {
		return undo, err
	}

	// Keep the WireGuard packets on the old route.
	zero := "0.0.0.0/0"
	hostBits := 32
	if endpoint.Is6() {
		zero, hostBits = "::/0", 128
	}
	epPrefix := fmt.Sprintf("%s/%d", endpoint, hostBits)
	if _, err := ps(fmt.Sprintf("$r = Get-NetRoute -DestinationPrefix '%s' | Where-Object { $_.InterfaceAlias -ne '%s' } | "+
		"Sort-Object { $_.RouteMetric + $_.InterfaceMetric } | Select-Object -First 1; "+
		"if (-not $r) { throw 'no default route' }; "+
		"New-NetRoute -DestinationPrefix '%s' -InterfaceIndex $r.ifIndex -NextHop $r.NextHop | Out-Null",
		zero, name, epPrefix)); err != nil {
		return undo, errNoRoute
	}
	undo = append(undo, func() {
		_, _ = ps(fmt.Sprintf("Remove-NetRoute -DestinationPrefix '%s' -Confirm:$false -ErrorAction SilentlyContinue", epPrefix))
	})

	for _, p := range routePrefixes(c.AllowedIPs) {
		hop := "0.0.0.0"
		if p.Addr().Is6() {
			hop = "::"
		}
		if _, err := ps(fmt.Sprintf("New-NetRoute -DestinationPrefix '%s' -InterfaceAlias '%s' -NextHop '%s' | Out-Null",
			p, name, hop)); err != nil && p.Addr().Is4() {
			return undo, err
		}
	}

	if len(c.DNS) > 0 {
		var ds []string
		for _, d := range c.DNS {
			ds = append(ds, "'"+d.String()+"'")
		}
		_, _ = ps(fmt.Sprintf("Set-DnsClientServerAddress -InterfaceAlias '%s' -ServerAddresses %s", name, strings.Join(ds, ",")))
	}
	return undo, nil
}
