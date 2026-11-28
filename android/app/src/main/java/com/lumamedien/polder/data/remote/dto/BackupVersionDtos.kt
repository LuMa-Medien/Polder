package com.lumamedien.polder.data.remote.dto

import kotlinx.serialization.Serializable

// Versionen einer Datei im Geräte-Backup – exakt nach docs/API.md „Versionen einer Datei“
// (GET /devices/{id}/versions?path=…). Unbekannte Felder werden ignoriert.

@Serializable
data class FileVersionDto(
    /** Snapshot zum Herunterladen dieser Version (jüngster der Spanne). */
    val snapshotId: String,
    val time: String? = null,
    val firstSnapshotId: String? = null,
    val from: String? = null,
    val until: String? = null,
    val snapshotCount: Int = 1,
    val mtime: String? = null,
    val size: Long = 0,
    val current: Boolean = false,
)

@Serializable
data class FileVersionsResponse(
    val path: String = "/",
    val latestSnapshotId: String? = null,
    val latestSnapshotTime: String? = null,
    val snapshotsSearched: Int = 0,
    val deletedInLatest: Boolean = false,
    val deletedSince: String? = null,
    val truncated: Boolean = false,
    val versions: List<FileVersionDto> = emptyList(),
)
