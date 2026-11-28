package com.lumamedien.polder.data.backups

import com.lumamedien.polder.data.remote.dto.FileVersionsResponse
import com.lumamedien.polder.util.MediaTime

/**
 * Ein Stand einer Datei über aufeinanderfolgende Sicherungen (docs/API.md „Versionen einer Datei“):
 * unverändert von [from] bis [until]; heruntergeladen wird über [snapshotId].
 */
data class BackupFileVersion(
    val snapshotId: String,
    val from: Long?,
    val until: Long?,
    val snapshotCount: Int,
    val mtime: Long?,
    val size: Long,
    val current: Boolean,
) {
    /** Nur eine Sicherung bzw. gleicher Zeitpunkt: kein „von … bis …“. */
    val isSingle: Boolean get() = from == null || until == null || from == until
}

/** Versionen einer Datei, neueste zuerst. */
data class BackupFileVersions(
    val path: String,
    val versions: List<BackupFileVersion>,
    /** Die Datei fehlt im neuesten Stand (gelöscht oder nicht mehr gesichert). */
    val deletedInLatest: Boolean,
    val deletedSince: Long?,
    val truncated: Boolean,
)

/** Reine Logik (unit-getestet): Antwort des Servers → Modell. */
object BackupVersions {

    fun fromDto(dto: FileVersionsResponse): BackupFileVersions = BackupFileVersions(
        path = dto.path,
        versions = dto.versions
            .filter { it.snapshotId.isNotBlank() }
            .map { v ->
                val until = MediaTime.parseIso(v.until ?: v.time)
                BackupFileVersion(
                    snapshotId = v.snapshotId,
                    from = MediaTime.parseIso(v.from) ?: until,
                    until = until,
                    snapshotCount = v.snapshotCount.coerceAtLeast(1),
                    mtime = MediaTime.parseIso(v.mtime),
                    size = v.size.coerceAtLeast(0),
                    current = v.current,
                )
            }
            // neueste zuerst, auch wenn ein älterer Server anders sortiert
            .sortedByDescending { it.until ?: Long.MIN_VALUE },
        deletedInLatest = dto.deletedInLatest,
        deletedSince = MediaTime.parseIso(dto.deletedSince),
        truncated = dto.truncated,
    )

    /** Eintrag zum Herunterladen einer Version: gleicher Pfad und Name, Größe dieser Version (Cache-Prüfung). */
    fun entryFor(entry: BackupEntry, version: BackupFileVersion): BackupEntry =
        entry.copy(size = version.size, mtime = version.mtime ?: entry.mtime)
}
