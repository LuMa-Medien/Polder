//go:build !linux && !windows && !darwin

package metrics

// Andere Plattformen: keine Messwerte.
type noSource struct{}

func platformSource() source { return noSource{} }

func (noSource) cpu() (uint64, uint64, int, error) { return 0, 0, 0, errUnsupported }
func (noSource) memory() (memInfo, error)          { return memInfo{}, errUnsupported }
func (noSource) network() (uint64, uint64, error)  { return 0, 0, errUnsupported }
func (noSource) disk() (uint64, uint64, error)     { return 0, 0, errUnsupported }
func (noSource) load() ([]float64, error)          { return nil, errUnsupported }
func (noSource) uptime() (int64, error)            { return 0, errUnsupported }
func (noSource) processes() (int, error)           { return 0, errUnsupported }
func (noSource) mounts() ([]mount, error)          { return nil, errUnsupported }
func (noSource) statfs(string) (fsUsage, error)    { return fsUsage{}, errUnsupported }
