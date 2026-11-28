package platform

func systemDirs() Dirs {
	return Dirs{
		Config: "/etc/polder-agent",
		Data:   "/var/lib/polder-agent",
		Log:    "/var/log/polder-agent",
	}
}
