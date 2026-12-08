//go:build !(windows && amd64)

package main

// runWindow shows the page in the program's own window where supported.
// It returns false when there is no window, and the page opens in the browser.
func runWindow(string) bool { return false }
