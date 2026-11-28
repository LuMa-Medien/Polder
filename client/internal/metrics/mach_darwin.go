//go:build darwin

package metrics

import (
	"sync"
	"syscall"
	"unsafe"
)

// Mach-Aufrufe ohne CGO (wie golang.org/x/sys/unix): Sprung über Trampoline in libSystem (mach_darwin.s).

//go:cgo_import_dynamic libc_mach_host_self mach_host_self "/usr/lib/libSystem.B.dylib"
//go:cgo_import_dynamic libc_host_statistics host_statistics "/usr/lib/libSystem.B.dylib"

var (
	libc_mach_host_self_trampoline_addr  uintptr
	libc_host_statistics_trampoline_addr uintptr
)

//go:linkname syscall_syscall syscall.syscall
func syscall_syscall(fn, a1, a2, a3 uintptr) (r1, r2 uintptr, err syscall.Errno)

//go:linkname syscall_syscall6 syscall.syscall6
func syscall_syscall6(fn, a1, a2, a3, a4, a5, a6 uintptr) (r1, r2 uintptr, err syscall.Errno)

const (
	hostCPULoadInfo      = 3 // HOST_CPU_LOAD_INFO
	hostCPULoadInfoCount = 4 // CPU_STATE_MAX: user, system, idle, nice
)

// Host-Port nur einmal holen: jeder mach_host_self-Aufruf erhöht den Referenzzähler des Ports.
var hostPort = sync.OnceValue(func() uintptr {
	p, _, _ := syscall_syscall(libc_mach_host_self_trampoline_addr, 0, 0, 0)
	return p
})

// hostCPUTicks: aufsummierte Ticks aller Kerne (user, system, idle, nice) seit dem Start.
func hostCPUTicks() ([hostCPULoadInfoCount]uint32, bool) {
	var ticks [hostCPULoadInfoCount]uint32
	host := hostPort()
	if host == 0 {
		return ticks, false
	}
	count := uint32(hostCPULoadInfoCount)
	kr, _, _ := syscall_syscall6(libc_host_statistics_trampoline_addr, host, hostCPULoadInfo,
		uintptr(unsafe.Pointer(&ticks[0])), uintptr(unsafe.Pointer(&count)), 0, 0)
	return ticks, kr == 0 && count == hostCPULoadInfoCount
}
