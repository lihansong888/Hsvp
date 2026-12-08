package main

import (
	"bytes"
	"encoding/json"
	"fmt"
	"io"
	"net/http"
	"net/url"
	"strings"
	"time"
)

type apiError struct {
	Code   int
	Reason string
}

func (e *apiError) Error() string { return fmt.Sprintf("后台返回 %d：%s", e.Code, e.Reason) }

type enrollment struct {
	DeviceID    string `json:"device_id"`
	Status      string `json:"status"`
	DeviceToken string `json:"device_token"`
}

type provisioning struct {
	Interface struct {
		Address string   `json:"address"`
		DNS     []string `json:"dns"`
	} `json:"interface"`
	Peer struct {
		PublicKey           string   `json:"public_key"`
		PresharedKey        *string  `json:"preshared_key"`
		Endpoint            string   `json:"endpoint"`
		AllowedIPs          []string `json:"allowed_ips"`
		PersistentKeepalive int      `json:"persistent_keepalive"`
	} `json:"peer"`
}

type apiClient struct {
	base string
	http *http.Client
}

// newAPIClient only accepts https, except for loopback addresses used in tests.
func newAPIClient(raw string) (*apiClient, error) {
	u, err := url.Parse(strings.TrimRight(raw, "/"))
	if err != nil || u.Host == "" {
		return nil, fmt.Errorf("后台地址无效：%q", raw)
	}
	loopback := u.Hostname() == "127.0.0.1" || u.Hostname() == "localhost" || u.Hostname() == "::1"
	if u.Scheme != "https" && !(u.Scheme == "http" && loopback) {
		return nil, fmt.Errorf("后台地址必须使用 https：%q", raw)
	}
	return &apiClient{
		base: u.String(),
		http: &http.Client{
			Timeout: 15 * time.Second,
			// Talk to the backend directly and never follow redirects, so the
			// device token is only sent to the configured address.
			Transport:     &http.Transport{Proxy: nil},
			CheckRedirect: func(*http.Request, []*http.Request) error { return http.ErrUseLastResponse },
		},
	}, nil
}

func (c *apiClient) do(method, path, token string, in, out any) error {
	var body io.Reader
	if in != nil {
		data, err := json.Marshal(in)
		if err != nil {
			return err
		}
		body = bytes.NewReader(data)
	}
	req, err := http.NewRequest(method, c.base+path, body)
	if err != nil {
		return err
	}
	req.Header.Set("Accept", "application/json")
	if in != nil {
		req.Header.Set("Content-Type", "application/json; charset=utf-8")
	}
	if token != "" {
		req.Header.Set("Authorization", "Bearer "+token)
	}
	resp, err := c.http.Do(req)
	if err != nil {
		return err
	}
	defer resp.Body.Close()
	data, err := io.ReadAll(io.LimitReader(resp.Body, 1<<20))
	if err != nil {
		return err
	}
	if resp.StatusCode < 200 || resp.StatusCode > 299 {
		var e struct {
			Error string `json:"error"`
		}
		_ = json.Unmarshal(data, &e)
		if e.Error == "" {
			e.Error = fmt.Sprintf("http_%d", resp.StatusCode)
		}
		return &apiError{Code: resp.StatusCode, Reason: e.Error}
	}
	if out == nil {
		return nil
	}
	return json.Unmarshal(data, out)
}

func (c *apiClient) enroll(publicKey, displayName, platform, deviceHint string) (enrollment, error) {
	var out enrollment
	err := c.do("POST", "/device-enrollments", "", map[string]string{
		"public_key":   publicKey,
		"display_name": displayName,
		"platform":     platform,
		"device_hint":  deviceHint,
	}, &out)
	return out, err
}

func (c *apiClient) status(deviceID, token string) (string, error) {
	var out struct {
		Status string `json:"status"`
	}
	err := c.do("GET", "/device-enrollments/"+url.PathEscape(deviceID), token, nil, &out)
	return out.Status, err
}

func (c *apiClient) config(token string) (provisioning, error) {
	var out provisioning
	err := c.do("GET", "/devices/me/config", token, nil, &out)
	return out, err
}
