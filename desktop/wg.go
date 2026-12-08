package main

import (
	"errors"
	"fmt"
	"net"
	"net/netip"
	"os/exec"
	"strings"
	"sync"

	"golang.zx2c4.com/wireguard/conn"
	"golang.zx2c4.com/wireguard/device"
	"golang.zx2c4.com/wireguard/tun"
)

const (
	ifaceName = "hsvp"
	tunnelMTU = 1380
)

// embedded runs WireGuard inside this program (wireguard-go); the operating
// system only provides the virtual network adapter.
type embedded struct {
	mu      sync.Mutex
	dev     *device.Device
	cleanup []func()
}

func newTunnel(string) tunnel { return &embedded{} }

func (e *embedded) Ready() error { return platformReady() }

func (e *embedded) Running() bool {
	e.mu.Lock()
	defer e.mu.Unlock()
	return e.dev != nil
}

func resolveEndpoint(hostport string) (netip.AddrPort, error) {
	if ap, err := netip.ParseAddrPort(hostport); err == nil {
		return ap, nil
	}
	host, port, err := net.SplitHostPort(hostport)
	if err != nil {
		return netip.AddrPort{}, err
	}
	ips, err := net.LookupIP(host)
	if err != nil || len(ips) == 0 {
		return netip.AddrPort{}, fmt.Errorf("无法解析服务器地址 %s", host)
	}
	chosen := ips[0]
	for _, ip := range ips {
		if ip.To4() != nil {
			chosen = ip
			break
		}
	}
	addr, _ := netip.AddrFromSlice(chosen)
	p, err := net.LookupPort("udp", port)
	if err != nil {
		return netip.AddrPort{}, err
	}
	return netip.AddrPortFrom(addr.Unmap(), uint16(p)), nil
}

func (e *embedded) Up(c tunConfig) error {
	e.mu.Lock()
	defer e.mu.Unlock()
	if e.dev != nil {
		e.downLocked()
	}
	ep, err := resolveEndpoint(c.Endpoint)
	if err != nil {
		return err
	}
	conf, err := c.uapi(ep)
	if err != nil {
		return err
	}
	td, err := tun.CreateTUN(ifaceName, tunnelMTU)
	if err != nil {
		return fmt.Errorf("无法创建虚拟网卡：%v", err)
	}
	name, err := td.Name()
	if err != nil {
		_ = td.Close()
		return err
	}
	dev := device.NewDevice(td, conn.NewDefaultBind(), device.NewLogger(device.LogLevelError, "(hsvp) "))
	if err := dev.IpcSet(conf); err != nil {
		dev.Close()
		return fmt.Errorf("WireGuard 配置失败：%v", err)
	}
	if err := dev.Up(); err != nil {
		dev.Close()
		return fmt.Errorf("WireGuard 启动失败：%v", err)
	}
	cleanup, err := setupNetwork(name, c, ep.Addr())
	if err != nil {
		for i := len(cleanup) - 1; i >= 0; i-- {
			cleanup[i]()
		}
		dev.Close()
		return err
	}
	e.dev, e.cleanup = dev, cleanup
	return nil
}

func (e *embedded) Down() error {
	e.mu.Lock()
	defer e.mu.Unlock()
	e.downLocked()
	return nil
}

func (e *embedded) downLocked() {
	for i := len(e.cleanup) - 1; i >= 0; i-- {
		e.cleanup[i]()
	}
	e.cleanup = nil
	if e.dev != nil {
		e.dev.Close()
		e.dev = nil
	}
}

// run executes a system command and returns its combined output.
func run(name string, args ...string) (string, error) {
	cmd := exec.Command(name, args...)
	hideWindow(cmd)
	out, err := cmd.CombinedOutput()
	s := strings.TrimSpace(string(out))
	if err != nil {
		return s, fmt.Errorf("%s %s：%v %s", name, strings.Join(args, " "), err, s)
	}
	return s, nil
}

var errNoRoute = errors.New("找不到到服务器的原有线路")
