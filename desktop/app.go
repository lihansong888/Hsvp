package main

import (
	"errors"
	"sync"
	"time"
)

const (
	phasePending  = "pending"  // registered, waiting for the administrator
	phaseReady    = "ready"    // approved, tunnel off
	phaseOn       = "on"       // approved, tunnel on
	phaseBlocked  = "blocked"  // administrator stopped this device
	phaseRemoved  = "removed"  // administrator deleted this device
	phaseError    = "error"    // cannot reach the backend or the system
	phaseStarting = "starting" // first check not finished yet
)

type view struct {
	Phase       string `json:"phase"`
	Message     string `json:"message"`
	Fingerprint string `json:"fingerprint"`
	Name        string `json:"name"`
}

type app struct {
	mu     sync.Mutex
	st     *store
	api    *apiClient
	tun    tunnel
	name   string
	hint   string
	view   view
	wantUp bool // user asked for the tunnel; restore it after a check-up pause
	fails  int  // consecutive network failures
	status string
}

func newApp(st *store, api *apiClient, tun tunnel) *app {
	return &app{st: st, api: api, tun: tun, name: displayName(), hint: deviceHint(),
		view: view{Phase: phaseStarting, Message: "正在检查…", Name: displayName()}}
}

func (a *app) current() view {
	a.mu.Lock()
	defer a.mu.Unlock()
	return a.view
}

func (a *app) set(phase, msg string) {
	a.view.Phase, a.view.Message = phase, msg
}

// sync asks the backend where this device stands and makes the tunnel follow.
func (a *app) sync() {
	a.mu.Lock()
	defer a.mu.Unlock()

	id, err := a.st.identity()
	if err != nil {
		a.set(phaseError, err.Error())
		return
	}
	a.view.Fingerprint = fingerprint(id.Public)
	state, err := a.st.state()
	if err != nil {
		a.set(phaseError, "读取登记信息失败："+err.Error())
		return
	}
	if state.DeviceID == "" {
		en, err := a.api.enroll(id.Public, a.name, platformName(), a.hint)
		if err != nil {
			a.networkFailure(err)
			return
		}
		state = deviceState{DeviceID: en.DeviceID, Token: en.DeviceToken}
		if err := a.st.saveState(state); err != nil {
			a.set(phaseError, "保存登记信息失败："+err.Error())
			return
		}
	}

	status, err := a.api.status(state.DeviceID, state.Token)
	var ae *apiError
	if errors.As(err, &ae) && (ae.Code == 401 || ae.Code == 404) {
		a.fails = 0
		a.wantUp = false
		_ = a.tun.Down()
		a.set(phaseRemoved, "此设备已被管理员移除，可重新登记")
		return
	}
	if err != nil {
		a.networkFailure(err)
		return
	}
	a.fails = 0

	switch status {
	case "approved":
		if a.wantUp && !a.tun.Running() {
			a.connectLocked()
			return
		}
		if a.tun.Running() {
			a.set(phaseOn, "已连接")
		} else {
			a.set(phaseReady, "已批准，可以连接")
		}
	case "pending", "provisioning":
		a.set(phasePending, "已登记，等待管理员批准")
	default: // suspended, revoked, anything unknown: never keep the tunnel
		a.wantUp = false
		_ = a.tun.Down()
		a.set(phaseBlocked, "此设备已被管理员停用")
	}
}

// networkFailure: while connected, the tunnel may be what blocks the backend
// (after the peer was disabled). Drop it so the next check goes out directly.
func (a *app) networkFailure(err error) {
	a.fails++
	if a.fails >= 2 && a.tun.Running() {
		_ = a.tun.Down()
		a.set(phaseError, "连接中断，正在重新检查…")
		return
	}
	a.set(phaseError, "无法连接后台："+err.Error())
}

func (a *app) connectLocked() {
	if err := a.tun.Ready(); err != nil {
		a.set(phaseReady, err.Error())
		return
	}
	id, err := a.st.identity()
	state, err2 := a.st.state()
	if err != nil || err2 != nil || state.DeviceID == "" {
		a.set(phaseError, "设备尚未登记")
		return
	}
	p, err := a.api.config(state.Token)
	if err != nil {
		a.set(phaseError, "获取配置失败："+err.Error())
		return
	}
	conf, err := buildConfig(id.Private, p)
	if err != nil {
		a.set(phaseError, err.Error())
		return
	}
	if err := a.tun.Up(conf); err != nil {
		a.wantUp = false
		a.set(phaseReady, err.Error())
		return
	}
	a.wantUp = true
	a.set(phaseOn, "已连接")
}

func (a *app) connect() {
	a.mu.Lock()
	defer a.mu.Unlock()
	if a.view.Phase != phaseReady && a.view.Phase != phaseError {
		return
	}
	a.connectLocked()
}

func (a *app) disconnect() {
	a.mu.Lock()
	defer a.mu.Unlock()
	a.wantUp = false
	if err := a.tun.Down(); err != nil {
		a.set(phaseError, err.Error())
		return
	}
	a.set(phaseReady, "已断开")
}

func (a *app) reset() error {
	a.mu.Lock()
	defer a.mu.Unlock()
	a.wantUp = false
	_ = a.tun.Down()
	if err := a.st.reset(); err != nil {
		return err
	}
	a.view = view{Phase: phaseStarting, Message: "正在重新登记…", Name: a.name}
	return nil
}

// shutdown takes the tunnel down when the program ends.
func (a *app) shutdown() {
	a.mu.Lock()
	defer a.mu.Unlock()
	a.wantUp = false
	_ = a.tun.Down()
}

func (a *app) loop(stop <-chan struct{}) {
	a.sync()
	t := time.NewTicker(15 * time.Second)
	defer t.Stop()
	for {
		select {
		case <-stop:
			return
		case <-t.C:
			a.sync()
		}
	}
}
