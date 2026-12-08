//go:build windows && amd64

package main

import (
	"os"
	"path/filepath"

	webview2 "github.com/jchv/go-webview2"
)

// runWindow opens the page in a native window (Microsoft Edge WebView2, which
// ships with Windows 10/11) and returns true once that window is closed.
func runWindow(link string) bool {
	data, _ := os.UserCacheDir()
	w := webview2.NewWithOptions(webview2.WebViewOptions{
		AutoFocus: true,
		DataPath:  filepath.Join(data, "HSVP", "webview"),
		WindowOptions: webview2.WindowOptions{
			Title:  "HS飞速",
			Width:  420,
			Height: 600,
			Center: true,
		},
	})
	if w == nil {
		return false // WebView2 missing: fall back to the browser
	}
	defer w.Destroy()
	w.Navigate(link)
	w.Run()
	return true
}
