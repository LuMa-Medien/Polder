package platform

func onACPower() bool { return linuxOnAC("/sys/class/power_supply") }
