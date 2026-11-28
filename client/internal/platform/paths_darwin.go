package platform

func systemDirs() Dirs {
	base := "/Library/Application Support/Polder Agent"
	return Dirs{
		Config: base,
		Data:   base + "/Daten",
		Log:    "/Library/Logs/Polder Agent",
	}
}
