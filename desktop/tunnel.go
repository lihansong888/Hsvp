package main

// tunnel is the WireGuard connection that runs inside this program.
type tunnel interface {
	// Ready reports why the tunnel cannot be started (missing administrator
	// rights and the like), or nil.
	Ready() error
	Up(c tunConfig) error
	Down() error
	Running() bool
}
