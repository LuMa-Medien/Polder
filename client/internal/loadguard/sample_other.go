//go:build !linux && !darwin && !windows

package loadguard

import "errors"

var errUnsupported = errors.New("auf dieser Plattform nicht gemessen")

// ReadSample gibt es auf dieser Plattform nicht.
func ReadSample() (Sample, error) { return Sample{}, errUnsupported }

// ReadDisk gibt es auf dieser Plattform nicht.
func ReadDisk(string) (Disk, error) { return Disk{}, errUnsupported }
