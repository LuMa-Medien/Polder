package api

import "time"

// Typen für den Systemzustand (RAID, SMART, Kernel-Fehler, Zeitsync, Cron, Mail-Queue, SSH/fail2ban; docs/API.md
// „Dashboard: Systemzustand“).

// SystemHealth: Zustand des Systems (details.system).
type SystemHealth struct {
	CheckedAt time.Time    `json:"checkedAt"`
	Raid      []RaidArray  `json:"raid"`
	Disks     []DiskHealth `json:"disks"`
	// Blocks: Datenträger mit Größe aus /sys/block (physische sowie RAID/LVM/Verschlüsselung); Filesystems: eingehängte
	// Dateisysteme (Netzlaufwerke nur als Typ „network“, ohne Host und Freigabe)
	Blocks      []BlockDevice  `json:"blocks"`
	Filesystems []FsInfo       `json:"filesystems"`
	DisksAt     *time.Time     `json:"disksAt"`
	Kernel      *KernelEvents  `json:"kernel"`
	TimeSync    *TimeSync      `json:"timeSync"`
	Cron        []CronEntry    `json:"cron"`
	MailQueue   *MailQueue     `json:"mailQueue"`
	SSH         *SSHFailures   `json:"ssh"`
	Fail2ban    []Fail2banJail `json:"fail2ban"`
	Truncated   bool           `json:"truncated"`
}

// RaidArray: ein Software-RAID aus /proc/mdstat.
type RaidArray struct {
	Name     string   `json:"name"`
	Level    string   `json:"level"`
	State    string   `json:"state"` // active | inactive
	Devices  []string `json:"devices"`
	Status   string   `json:"status"` // z. B. „UU“, „U_“
	Degraded bool     `json:"degraded"`
	// Sync: laufende Wiederherstellung/Prüfung (resync | recovery | check | reshape) mit Fortschritt
	SyncAction  string   `json:"syncAction"`
	SyncPercent *float64 `json:"syncPercent"`
	// SizeBytes: nutzbare Größe des Arrays (mdstat-Blöcke bzw. /sys/block/mdX/size)
	SizeBytes *uint64 `json:"sizeBytes"`
}

// BlockDevice: ein Datenträger aus /sys/block (ohne loop/ram/zram/Optik/Diskette). Kind: nvme | scsi (SATA/SAS/USB) |
// virtio | mmc | raid | lvm | crypt | dm; physisch sind nvme, scsi, virtio und mmc.
type BlockDevice struct {
	Name       string `json:"name"`
	Kind       string `json:"kind"`
	Model      string `json:"model"`
	SizeBytes  uint64 `json:"sizeBytes"`
	Rotational *bool  `json:"rotational"`
}

// FsInfo: ein eingehängtes Dateisystem. Device ist nur ein Name (ohne „/dev/“, nie Host oder Freigabe); bei
// Netzlaufwerken leer, FsType dann „network“.
type FsInfo struct {
	Mount      string `json:"mount"`
	FsType     string `json:"fsType"`
	Device     string `json:"device"`
	TotalBytes uint64 `json:"totalBytes"`
	UsedBytes  uint64 `json:"usedBytes"`
}

// DiskHealth: SMART-Werte eines Datenträgers (smartctl -H -A, nur lesend; keine Seriennummer).
type DiskHealth struct {
	Device        string  `json:"device"`
	Type          string  `json:"type"` // ata | nvme | scsi | sat …
	Model         string  `json:"model"`
	Passed        *bool   `json:"passed"`
	Standby       bool    `json:"standby"`
	TemperatureC  *int    `json:"temperatureC"`
	Reallocated   *int64  `json:"reallocated"`
	Pending       *int64  `json:"pending"`
	Uncorrectable *int64  `json:"uncorrectable"`
	PercentUsed   *int    `json:"percentUsed"`
	MediaErrors   *int64  `json:"mediaErrors"`
	PowerOnHours  *int64  `json:"powerOnHours"`
	SizeBytes     *uint64 `json:"sizeBytes"`
}

// KernelEvents: Fehler im Kernel-Protokoll der letzten 24 h je Art (oom | segfault | io | fs | ata).
type KernelEvents struct {
	WindowHours int            `json:"windowHours"`
	Counts      map[string]int `json:"counts"`
	Recent      []KernelEvent  `json:"recent"`
}

// KernelEvent: ein Eintrag (nur Art, Zeit und Prozessname bzw. Gerät – nie die Meldung selbst).
type KernelEvent struct {
	At      time.Time `json:"at"`
	Kind    string    `json:"kind"`
	Subject string    `json:"subject"`
}

// TimeSync: Zeitsynchronisation (timedatectl bzw. chronyc).
type TimeSync struct {
	Source        string   `json:"source"` // timesyncd | chrony | ntp | none
	Synchronized  *bool    `json:"synchronized"`
	NTPEnabled    *bool    `json:"ntpEnabled"`
	OffsetSeconds *float64 `json:"offsetSeconds"`
}

// CronEntry: ein Cron-Eintrag – nur Zeitplan, Benutzer und Datei, nie der Befehl.
type CronEntry struct {
	File     string `json:"file"`
	User     string `json:"user"`
	Schedule string `json:"schedule"`
}

// MailQueue: Anzahl der Nachrichten in der Warteschlange je Zustand (keine Adressen).
type MailQueue struct {
	MTA      string `json:"mta"` // postfix | exim
	Total    int    `json:"total"`
	Active   *int   `json:"active"`
	Deferred *int   `json:"deferred"`
	Hold     *int   `json:"hold"`
}

// SSHFailures: fehlgeschlagene SSH-Anmeldungen der letzten 24 h (nur Zahlen).
type SSHFailures struct {
	WindowHours  int `json:"windowHours"`
	Failed       int `json:"failed"`
	InvalidUsers int `json:"invalidUsers"`
	Accepted     int `json:"accepted"`
}

// Fail2banJail: Zähler eines Jails (keine Adressen).
type Fail2banJail struct {
	Jail            string `json:"jail"`
	CurrentlyBanned int    `json:"currentlyBanned"`
	TotalBanned     int    `json:"totalBanned"`
	CurrentlyFailed int    `json:"currentlyFailed"`
	TotalFailed     int    `json:"totalFailed"`
}

// OpsStorage: Kurzfassung für Kachel und Alarm (ops.storage): degradierte RAIDs und Datenträger mit SMART-Fehler.
type OpsStorage struct {
	RaidDegraded []string `json:"raidDegraded"`
	SmartFailing []string `json:"smartFailing"`
}
