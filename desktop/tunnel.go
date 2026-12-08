package main

// tunnel brings the system's official WireGuard up and down.
type tunnel interface {
	// Ready reports why the tunnel cannot be controlled (missing WireGuard,
	// missing administrator rights), or nil.
	Ready() error
	Up(conf string) error
	Down() error
	Running() bool
}
