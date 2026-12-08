//go:build !windows

package main

import (
	"errors"
	"fmt"
	"os"
	"os/exec"
	"path/filepath"
	"runtime"
	"strings"
)

type wgTunnel struct{ dir string }

func newTunnel(dataDir string) tunnel { return &wgTunnel{dir: filepath.Join(dataDir, "run")} }

func (t *wgTunnel) conf() string { return filepath.Join(t.dir, "hsvp.conf") }

func (t *wgTunnel) cmd(name string, args ...string) *exec.Cmd {
	c := exec.Command(name, args...)
	// Homebrew installs wireguard-tools outside the default PATH.
	c.Env = append(os.Environ(), "PATH="+os.Getenv("PATH")+":/opt/homebrew/bin:/usr/local/bin:/usr/sbin:/sbin")
	return c
}

func (t *wgTunnel) Ready() error {
	if os.Geteuid() != 0 {
		return errors.New("需要管理员权限：请用 sudo 运行本程序")
	}
	c := t.cmd("wg-quick", "--help")
	if _, err := exec.LookPath("wg-quick"); err != nil {
		// LookPath uses our PATH; retry with the extended one.
		if err2 := c.Run(); err2 == nil {
			return nil
		}
		if runtime.GOOS == "darwin" {
			return errors.New("未找到 WireGuard，请先运行：brew install wireguard-tools")
		}
		return errors.New("未找到 WireGuard，请先安装 wireguard-tools")
	}
	return nil
}

func (t *wgTunnel) Up(conf string) error {
	if err := os.MkdirAll(t.dir, 0o700); err != nil {
		return err
	}
	if t.Running() {
		_ = t.Down()
	}
	if err := os.WriteFile(t.conf(), []byte(conf), 0o600); err != nil {
		return err
	}
	_ = os.Chmod(t.conf(), 0o600)
	if out, err := t.cmd("wg-quick", "up", t.conf()).CombinedOutput(); err != nil {
		return fmt.Errorf("连接失败：%s", strings.TrimSpace(string(out)))
	}
	return nil
}

func (t *wgTunnel) Down() error {
	defer os.Remove(t.conf())
	if _, err := os.Stat(t.conf()); err != nil {
		return nil
	}
	if out, err := t.cmd("wg-quick", "down", t.conf()).CombinedOutput(); err != nil && t.Running() {
		return fmt.Errorf("断开失败：%s", strings.TrimSpace(string(out)))
	}
	return nil
}

func (t *wgTunnel) Running() bool {
	if runtime.GOOS == "darwin" {
		_, err := os.Stat("/var/run/wireguard/hsvp.name")
		return err == nil
	}
	out, err := t.cmd("wg", "show", "interfaces").Output()
	if err != nil {
		return false
	}
	for _, f := range strings.Fields(string(out)) {
		if f == "hsvp" {
			return true
		}
	}
	return false
}
