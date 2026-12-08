//go:build windows

package main

import (
	"errors"
	"fmt"
	"os"
	"os/exec"
	"path/filepath"
	"strings"
)

const wgExe = `C:\Program Files\WireGuard\wireguard.exe`

type wgTunnel struct{ dir string }

func newTunnel(string) tunnel {
	return &wgTunnel{dir: filepath.Join(os.Getenv("ProgramData"), "HSVP")}
}

func (t *wgTunnel) conf() string { return filepath.Join(t.dir, "hsvp.conf") }

func (t *wgTunnel) Ready() error {
	if _, err := os.Stat(wgExe); err != nil {
		return errors.New("未找到 WireGuard，请先从 wireguard.com 安装")
	}
	if exec.Command("net", "session").Run() != nil {
		return errors.New("需要管理员权限：请右键本程序，选择“以管理员身份运行”")
	}
	return nil
}

func (t *wgTunnel) Up(conf string) error {
	if t.Running() {
		_ = t.Down()
	}
	if err := os.MkdirAll(t.dir, 0o700); err != nil {
		return err
	}
	// Only administrators and SYSTEM may read the file holding the private key.
	if out, err := exec.Command("icacls", t.dir, "/inheritance:r", "/grant:r",
		"*S-1-5-32-544:(OI)(CI)F", "*S-1-5-18:(OI)(CI)F").CombinedOutput(); err != nil {
		return fmt.Errorf("无法保护配置目录：%s", strings.TrimSpace(string(out)))
	}
	if err := os.WriteFile(t.conf(), []byte(conf), 0o600); err != nil {
		return err
	}
	if out, err := exec.Command(wgExe, "/installtunnelservice", t.conf()).CombinedOutput(); err != nil {
		return fmt.Errorf("连接失败：%s", strings.TrimSpace(string(out)))
	}
	return nil
}

func (t *wgTunnel) Down() error {
	defer os.Remove(t.conf())
	if out, err := exec.Command(wgExe, "/uninstalltunnelservice", "hsvp").CombinedOutput(); err != nil && t.Running() {
		return fmt.Errorf("断开失败：%s", strings.TrimSpace(string(out)))
	}
	return nil
}

func (t *wgTunnel) Running() bool {
	out, err := exec.Command("sc", "query", `WireGuardTunnel$hsvp`).Output()
	return err == nil && strings.Contains(string(out), "RUNNING")
}
