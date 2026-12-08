package main

import (
	"encoding/json"
	"fmt"
	"net/http"
	"os"
	"os/exec"
	"os/signal"
	"path/filepath"
	"runtime"
)

// defaultAPI can be replaced at build time with -ldflags "-X main.defaultAPI=...".
var defaultAPI = "https://vpn.lihansong.top/hsvp/api/v1"

func dataDir() string {
	if d := os.Getenv("HSVP_DATA"); d != "" {
		return d
	}
	base, err := os.UserConfigDir()
	if err != nil {
		base = "."
	}
	return filepath.Join(base, "HSVP")
}

func openBrowser(url string) {
	var c *exec.Cmd
	switch runtime.GOOS {
	case "darwin":
		c = exec.Command("open", url)
	case "windows":
		c = exec.Command("rundll32", "url.dll,FileProtocolHandler", url)
	default:
		c = exec.Command("xdg-open", url)
	}
	_ = c.Start()
}

func main() {
	apiURL := defaultAPI
	if v := os.Getenv("HSVP_API"); v != "" {
		apiURL = v
	}
	api, err := newAPIClient(apiURL)
	if err != nil {
		fmt.Fprintln(os.Stderr, err)
		os.Exit(1)
	}
	dir := dataDir()
	st, err := newStore(dir)
	if err != nil {
		fmt.Fprintln(os.Stderr, "无法创建数据目录：", err)
		os.Exit(1)
	}
	a := newApp(st, api, newTunnel(dir))

	// Hidden helper for tests and CI: run one check and print the result.
	if len(os.Args) > 1 && os.Args[1] == "sync" {
		a.sync()
		_ = json.NewEncoder(os.Stdout).Encode(a.current())
		return
	}

	stop := make(chan struct{})
	go a.loop(stop)

	ln, err := listenLocal()
	if err != nil {
		fmt.Fprintln(os.Stderr, err)
		os.Exit(1)
	}
	host := ln.Addr().String()
	token := randomToken()
	link := fmt.Sprintf("http://%s/?t=%s", host, token)
	srv := &http.Server{Handler: newHandler(a, token, host)}
	go func() { fmt.Fprintln(os.Stderr, srv.Serve(ln)) }()

	// Closing the program (window or Ctrl-C) always takes the tunnel down.
	if runWindow(link) {
		close(stop)
		a.shutdown()
		return
	}
	fmt.Println("HS飞速 已启动，请在浏览器打开：")
	fmt.Println(link)
	openBrowser(link)
	c := make(chan os.Signal, 1)
	signal.Notify(c, os.Interrupt)
	<-c
	close(stop)
	a.shutdown()
}
