package main

import (
	"crypto/sha256"
	"encoding/hex"
	"errors"
	"os"
	"os/exec"
	"regexp"
	"runtime"
	"strings"
	"unicode"
)

func platformName() string {
	switch runtime.GOOS {
	case "darwin":
		return "macos"
	case "windows":
		return "windows"
	default:
		return "linux"
	}
}

// machineID returns an identifier that survives reinstalling this program.
func machineID() (string, error) {
	switch runtime.GOOS {
	case "linux":
		for _, p := range []string{"/etc/machine-id", "/var/lib/dbus/machine-id"} {
			if b, err := os.ReadFile(p); err == nil && strings.TrimSpace(string(b)) != "" {
				return strings.TrimSpace(string(b)), nil
			}
		}
	case "darwin":
		out, err := exec.Command("ioreg", "-rd1", "-c", "IOPlatformExpertDevice").Output()
		if err == nil {
			if m := regexp.MustCompile(`"IOPlatformUUID" = "([^"]+)"`).FindSubmatch(out); m != nil {
				return string(m[1]), nil
			}
		}
	case "windows":
		cmd := exec.Command("reg", "query", `HKLM\SOFTWARE\Microsoft\Cryptography`, "/v", "MachineGuid")
		hideWindow(cmd)
		out, err := cmd.Output()
		if err == nil {
			if m := regexp.MustCompile(`MachineGuid\s+REG_SZ\s+(\S+)`).FindSubmatch(out); m != nil {
				return string(m[1]), nil
			}
		}
	}
	return "", errors.New("无法读取设备标识")
}

// deviceHint is SHA-256("hsvp:" + machine id) in hex, or "" when unavailable.
func deviceHint() string {
	id, err := machineID()
	if err != nil {
		return ""
	}
	sum := sha256.Sum256([]byte("hsvp:" + id))
	return hex.EncodeToString(sum[:])
}

func osLabel() string {
	switch runtime.GOOS {
	case "darwin":
		return "macOS"
	case "windows":
		return "Windows"
	default:
		return "Linux"
	}
}

// displayName is "<host name> (<OS>)", printable and at most 60 characters.
func displayName() string {
	host, _ := os.Hostname()
	var b []rune
	for _, r := range host {
		if unicode.IsPrint(r) && r != '\n' {
			b = append(b, r)
		}
	}
	h := strings.TrimSpace(string(b))
	if h == "" {
		h = "电脑"
	}
	suffix := " (" + osLabel() + ")"
	r := []rune(h)
	if max := 60 - len([]rune(suffix)); len(r) > max {
		r = r[:max]
	}
	return string(r) + suffix
}
