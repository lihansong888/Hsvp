package main

import (
	"encoding/json"
	"errors"
	"os"
	"path/filepath"
)

type identity struct {
	Private string `json:"private"`
	Public  string `json:"public"`
}

type deviceState struct {
	DeviceID string `json:"device_id"`
	Token    string `json:"token"`
}

// store keeps the device key and the registration in a private directory.
type store struct{ dir string }

func newStore(dir string) (*store, error) {
	if err := os.MkdirAll(dir, 0o700); err != nil {
		return nil, err
	}
	return &store{dir: dir}, nil
}

func (s *store) write(name string, v any) error {
	data, err := json.Marshal(v)
	if err != nil {
		return err
	}
	tmp, err := os.CreateTemp(s.dir, name+".tmp*")
	if err != nil {
		return err
	}
	defer os.Remove(tmp.Name())
	if err := tmp.Chmod(0o600); err != nil && !errors.Is(err, os.ErrPermission) {
		tmp.Close()
		return err
	}
	if _, err := tmp.Write(data); err != nil {
		tmp.Close()
		return err
	}
	if err := tmp.Close(); err != nil {
		return err
	}
	return os.Rename(tmp.Name(), filepath.Join(s.dir, name))
}

func (s *store) read(name string, v any) (bool, error) {
	data, err := os.ReadFile(filepath.Join(s.dir, name))
	if errors.Is(err, os.ErrNotExist) {
		return false, nil
	}
	if err != nil {
		return false, err
	}
	return true, json.Unmarshal(data, v)
}

// identity returns this computer's key pair, creating it on first use.
func (s *store) identity() (identity, error) {
	var id identity
	found, err := s.read("key.json", &id)
	if err != nil {
		return id, err
	}
	if found && id.Private != "" && id.Public != "" {
		return id, nil
	}
	if found {
		return id, errors.New("设备密钥文件不完整，请点击“重新登记”")
	}
	id.Private, id.Public, err = newKeyPair()
	if err != nil {
		return id, err
	}
	return id, s.write("key.json", id)
}

func (s *store) state() (deviceState, error) {
	var st deviceState
	_, err := s.read("state.json", &st)
	return st, err
}

func (s *store) saveState(st deviceState) error { return s.write("state.json", st) }

// reset forgets the key and the registration; the next sync registers a new device.
func (s *store) reset() error {
	for _, name := range []string{"key.json", "state.json"} {
		if err := os.Remove(filepath.Join(s.dir, name)); err != nil && !errors.Is(err, os.ErrNotExist) {
			return err
		}
	}
	return nil
}
