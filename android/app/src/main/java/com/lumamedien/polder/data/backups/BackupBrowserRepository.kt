package com.lumamedien.polder.data.backups

import com.lumamedien.polder.data.files.CacheDownloads
import com.lumamedien.polder.data.files.CacheKeys
import com.lumamedien.polder.data.files.SnapshotPaths
import com.lumamedien.polder.data.remote.ApiClient
import com.lumamedien.polder.data.remote.ApiException
import com.lumamedien.polder.data.remote.dto.BackupUnlockRequest
import com.lumamedien.polder.data.remote.dto.DeviceDto
import com.lumamedien.polder.data.remote.dto.SnapshotDto
import com.lumamedien.polder.data.remote.dto.SnapshotEntryDto
import com.lumamedien.polder.data.remote.dto.SnapshotListingResponse
import com.lumamedien.polder.util.FileNames
import com.lumamedien.polder.util.MediaTime
import java.io.File
import java.util.Locale
import java.util.concurrent.CopyOnWriteArrayList
import javax.inject.Inject
import javax.inject.Singleton

/** Es gibt keine gültige Freischaltung (noch nicht eingegeben, abgelaufen oder vom Server abgelehnt) → Passwort abfragen. */
class BackupLockedException : Exception("Backup password required")

/** Gerät mit mindestens einem Backup. */
data class BackupDevice(
    val id: String,
    val name: String,
    val platform: String,
    val kind: String,
    val online: Boolean,
    val snapshotCount: Int,
    val sizeBytes: Long,
    val lastSuccessAt: Long?,
    val overdue: Boolean,
)

/** Gespeicherter Stand eines Geräts. */
data class BackupSnapshot(
    val id: String,
    val shortId: String,
    val time: Long?,
    val hostname: String?,
    val paths: List<String>,
    val filesTotal: Long?,
    val bytesTotal: Long?,
)

/** Eintrag in einem Snapshot (Ordner, Datei oder Verknüpfung). */
data class BackupEntry(
    val name: String,
    val path: String,
    val isDirectory: Boolean,
    val isSymlink: Boolean,
    val size: Long?,
    val mtime: Long?,
)

/**
 * Freischaltung zum Durchsuchen der Backups: Das Token (`lbu_…`, 15 min gültig, an die Sitzung gebunden) liegt nur im
 * Arbeitsspeicher – nie in DataStore, Datenbank oder Logs. Das Backup-Passwort selbst wird nicht gespeichert.
 */
@Singleton
class BackupUnlockStore @Inject constructor() {
    @Volatile
    private var token: String? = null

    @Volatile
    private var expiresAt: Long = 0L

    private val clearListeners = CopyOnWriteArrayList<() -> Unit>()

    fun set(token: String, expiresAtMillis: Long?) {
        this.token = token
        // Ohne Ablaufzeit vom Server: vorsichtig 14 Minuten annehmen (Server: 15 min, bei Nutzung verlängert)
        this.expiresAt = expiresAtMillis ?: (System.currentTimeMillis() + VALID_MS)
    }

    /** Nach erfolgreicher Nutzung verlängert der Server die Freischaltung; hier ebenso (vorsichtig 14 Minuten). */
    fun touch(now: Long = System.currentTimeMillis()) {
        if (current(now) != null) expiresAt = maxOf(expiresAt, now + VALID_MS)
    }

    /** [listener] läuft, sobald die Freischaltung endet (Sperren, Ablauf, Abmelden, vom Server abgelehnt). */
    fun addClearListener(listener: () -> Unit) {
        clearListeners += listener
    }

    fun clear() {
        token = null
        expiresAt = 0L
        clearListeners.forEach { it() }
    }

    /** Gültiges Token oder null; ein abgelaufenes wird dabei verworfen (samt allem, was daran hängt). */
    fun current(now: Long = System.currentTimeMillis()): String? {
        val t = token ?: return null
        if (now < expiresAt) return t
        clear()
        return null
    }

    val isUnlocked: Boolean get() = current() != null

    private companion object {
        const val VALID_MS = 14 * 60_000L
    }
}

/**
 * Geräte-Backups durchsuchen (docs/API.md „Snapshots und Wiederherstellung“): nach `POST /backup/unlock` mit dem
 * Backup-Passwort tragen die Snapshot-Endpunkte den Header `X-Backup-Unlock`. `403 backup_locked` (abgelaufen) löscht
 * die Freischaltung – die Oberfläche fragt das Passwort erneut ab.
 *
 * Schnelles Durchsuchen (docs/API.md „Ordnerbaum-Zwischenspeicher“): `ls` mit `depth=2`; die Antworten stehen in
 * [BackupTreeCache] nur im Arbeitsspeicher, gebunden an Gerät, Snapshot und Freischaltungs-Token, und werden beim
 * Sperren, Ablauf, Abmelden ([BackupUnlockStore.clear]) und beim Verlassen des Backup-Bereichs ([forgetTree]) verworfen.
 */
@Singleton
class BackupBrowserRepository @Inject constructor(
    private val apiClient: ApiClient,
    private val unlockStore: BackupUnlockStore,
    private val downloads: CacheDownloads,
) {
    private val tree = BackupTreeCache()

    init {
        unlockStore.addClearListener { tree.clear() }
    }

    val isUnlocked: Boolean get() = unlockStore.isUnlocked

    /** Ordnerbaum im Speicher (für das Vorausladen im ViewModel). */
    val treeCache: BackupTreeCache get() = tree

    /** Passwort prüfen lassen. Falsch → `ApiException` mit Code `backup_password_wrong`. */
    suspend fun unlock(password: String) {
        val response = apiClient.call { backupUnlock(BackupUnlockRequest(password)) }
        unlockStore.set(response.unlockToken, MediaTime.parseIso(response.expiresAt))
    }

    fun lock() = unlockStore.clear()

    /** Backup-Bereich verlassen: Ordnerbaum im Speicher verwerfen. */
    fun forgetTree() = tree.clear()

    /** Bereich des Ordnerbaums für diesen Stand (bindet ihn an das aktuelle Token) oder null ohne Freischaltung. */
    fun treeScope(deviceId: String, snapshotId: String): String? = tree.bind(deviceId, snapshotId, unlockStore.current())

    /** Bereits bekannter Inhalt eines Ordners (ohne Anfrage) oder null. */
    fun cachedList(deviceId: String, snapshotId: String, path: String): List<BackupEntry>? {
        treeScope(deviceId, snapshotId) ?: return null
        return tree.get(path)
    }

    /** Geräte, die ein Backup haben (`backup != null`). */
    suspend fun devicesWithBackup(): List<BackupDevice> =
        apiClient.call { devices() }.devices.mapNotNull { it.toBackupDevice() }

    suspend fun snapshots(deviceId: String): List<BackupSnapshot> = withUnlock { token ->
        apiClient.call { deviceSnapshots(deviceId, token) }.snapshots.map { it.toSnapshot() }
    }

    /**
     * Inhalt eines Ordners im Snapshot (`ls` mit depth=2), Ordner zuerst, dann nach Namen. Die mitgelieferten
     * Unterordner landen im Ordnerbaum ([cachedList]).
     */
    suspend fun list(deviceId: String, snapshotId: String, path: String): List<BackupEntry> = withUnlock { token ->
        val scope = tree.bind(deviceId, snapshotId, token)
        val response = apiClient.call { snapshotListing(deviceId, snapshotId, path, token, BackupTreeCache.LS_DEPTH) }
        tree.ingest(scope, path, response.toListing())
    }

    /** Für das Vorausladen: `ls` mit depth=2, Ergebnis noch nicht im Baum (das übernimmt [BackupTreePrefetcher]). */
    suspend fun listing(deviceId: String, snapshotId: String, path: String): BackupListing = withUnlock { token ->
        apiClient.call { snapshotListing(deviceId, snapshotId, path, token, BackupTreeCache.LS_DEPTH) }.toListing()
    }

    /** Versionen einer Datei über alle gespeicherten Stände des Geräts, neueste zuerst. */
    suspend fun versions(deviceId: String, path: String): BackupFileVersions = withUnlock { token ->
        BackupVersions.fromDto(apiClient.call { fileVersions(deviceId, path, token) })
    }

    /** Datei (oder Ordner als ZIP) in den App-Cache laden. */
    suspend fun fetch(
        deviceId: String,
        snapshotId: String,
        entry: BackupEntry,
        onProgress: (done: Long, total: Long) -> Unit,
    ): File = withUnlock { token ->
        val isZip = entry.isDirectory
        val key = CacheKeys.forSnapshot(deviceId, snapshotId, entry.path + if (isZip) "#zip" else "")
        val target = downloads.targetFor(key, downloadName(entry))
        val expected = if (isZip) 0L else (entry.size ?: 0L)
        downloads.existing(target, expected) ?: run {
            downloads.prepare(expected)
            downloads.write(apiClient.api.snapshotDownload(deviceId, snapshotId, entry.path, token), target, expected, onProgress)
        }
    }

    fun downloadName(entry: BackupEntry): String {
        val base = entry.name.ifBlank { "Backup" }
        return if (entry.isDirectory) FileNames.safe(base, "Backup") + ".zip" else base
    }

    fun uriFor(file: File) = downloads.uriFor(file)

    fun saveToDownloads(file: File, name: String, mime: String) = downloads.saveToDownloads(file, name, mime)

    private suspend fun <T> withUnlock(block: suspend (token: String) -> T): T {
        val token = unlockStore.current() ?: throw BackupLockedException()
        try {
            return block(token).also { unlockStore.touch() }
        } catch (e: ApiException) {
            if (e.code == ApiException.BACKUP_LOCKED) {
                unlockStore.clear()
                throw BackupLockedException()
            }
            throw e
        }
    }

    private fun DeviceDto.toBackupDevice(): BackupDevice? {
        val b = backup ?: return null
        return BackupDevice(
            id = id,
            name = name.ifBlank { hostname.orEmpty() },
            platform = platform,
            kind = kind,
            online = online,
            snapshotCount = b.snapshotCount,
            sizeBytes = b.sizeBytes,
            lastSuccessAt = MediaTime.parseIso(b.lastSuccessAt),
            overdue = b.overdue,
        )
    }

    private fun SnapshotDto.toSnapshot(): BackupSnapshot = BackupSnapshot(
        id = id,
        shortId = shortId ?: id.take(8),
        time = MediaTime.parseIso(time),
        hostname = hostname,
        paths = paths,
        filesTotal = summary?.totalFilesProcessed,
        bytesTotal = summary?.totalBytesProcessed,
    )

    private fun SnapshotListingResponse.toListing(): BackupListing =
        BackupListing(path = path, entries = entries.map { it.toListingEntry() }, cached = cached)

    private fun SnapshotEntryDto.toListingEntry(): BackupListingEntry = BackupListingEntry(
        entry = toEntry(),
        children = children?.map { it.toListingEntry() },
        childrenTruncated = childrenTruncated,
    )

    private fun SnapshotEntryDto.toEntry(): BackupEntry = BackupEntry(
        name = name.ifBlank { SnapshotPaths.name(path) },
        path = path,
        isDirectory = type == "dir",
        isSymlink = type == "symlink",
        size = size,
        mtime = MediaTime.parseIso(mtime),
    )

    companion object {
        /** Ordner vor Dateien, dann nach Namen (ohne Beachtung der Groß-/Kleinschreibung). */
        fun sortEntries(entries: List<BackupEntry>): List<BackupEntry> =
            entries.sortedWith(compareBy<BackupEntry> { if (it.isDirectory) 0 else 1 }.thenBy { it.name.lowercase(Locale.ROOT) })
    }
}
