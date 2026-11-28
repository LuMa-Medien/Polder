package platform

import "os/exec"

func onACPower() bool {
	out, err := exec.Command("pmset", "-g", "batt").Output()
	if err != nil {
		return true
	}
	return darwinOnAC(string(out))
}
