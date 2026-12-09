//go:build windows && amd64

package main

import (
	"os"
	"path/filepath"
	"syscall"
	"unsafe"

	webview2 "github.com/jchv/go-webview2"
)

// dpiScale returns the display scaling in percent (100, 125, 150, 175, ...).
func dpiScale() int {
	proc := syscall.NewLazyDLL("user32.dll").NewProc("GetDpiForSystem")
	if proc.Find() != nil {
		return 100
	}
	dpi, _, _ := proc.Call()
	if dpi < 96 {
		return 100
	}
	return int(dpi) * 100 / 96
}

// setWindowIcon gives the window the icon embedded in the program file.
func setWindowIcon(hwnd unsafe.Pointer) {
	if hwnd == nil {
		return
	}
	user := syscall.NewLazyDLL("user32.dll")
	kernel := syscall.NewLazyDLL("kernel32.dll")
	inst, _, _ := kernel.NewProc("GetModuleHandleW").Call(0)
	loadIcon, sendMessage := user.NewProc("LoadIconW"), user.NewProc("SendMessageW")
	// The icon group's resource number depends on how the file was built; take the first that exists.
	for id := uintptr(1); id <= 32; id++ {
		icon, _, _ := loadIcon.Call(inst, id)
		if icon != 0 {
			sendMessage.Call(uintptr(hwnd), 0x0080, 0, icon) // WM_SETICON, small
			sendMessage.Call(uintptr(hwnd), 0x0080, 1, icon) // WM_SETICON, big
			return
		}
	}
}

// runWindow opens the page in a native window (Microsoft Edge WebView2, which
// ships with Windows 10/11) and returns true once that window is closed.
func runWindow(link string) bool {
	data, _ := os.UserCacheDir()
	scale := uint(dpiScale())
	w := webview2.NewWithOptions(webview2.WebViewOptions{
		AutoFocus: true,
		DataPath:  filepath.Join(data, "HSVP", "webview"),
		WindowOptions: webview2.WindowOptions{
			Title:  "HS飞速",
			Width:  460 * scale / 100,
			Height: 440 * scale / 100,
			Center: true,
		},
	})
	if w == nil {
		return false // WebView2 missing: fall back to the browser
	}
	defer w.Destroy()
	setWindowIcon(w.Window())
	w.Navigate(link)
	w.Run()
	return true
}
