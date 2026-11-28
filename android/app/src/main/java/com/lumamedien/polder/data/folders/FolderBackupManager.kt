package com.lumamedien.polder.data.folders

import android.content.Context
import android.content.Intent
import android.net.Uri
import com.lumamedien.polder.data.db.BackupFolderEntity
import com.lumamedien.polder.data.db.PolderDatabase
import com.lumamedien.polder.data.files.CloudPaths
import com.lumamedien.polder.data.files.FolderSource
import com.lumamedien.polder.data.files.FolderSources
import com.lumamedien.polder.data.files.PathCheck
import com.lumamedien.polder.data.files.StoragePathRules
import com.lumamedien.polder.data.work.WorkScheduler
import dagger.hilt.android.qualifiers.ApplicationContext
import kotlinx.coroutines.Dispatchers
import kotlinx.coroutines.flow.Flow
import kotlinx.coroutines.flow.combine
import kotlinx.coroutines.withContext
import javax.inject.Inject
import javax.inject.Singleton

/** Ein gesicherter Ordner mit Zählern für die Oberfläche. */
data class FolderOverview(
    val id: Long,
    val name: String,
    val treeUri: String,
    /** Per Dateipfad gewählt (eigener Ordner-Wähler) – braucht „Zugriff auf alle Dateien“. */
    val isLocalPath: Boolean,
    val fileCount: Int,
    val uploaded: Int,
    /** Noch nicht gesichert (inkl. Fehlgeschlagene und Archive, die auf ihr Mindestalter warten). */
    val pending: Int,
    val failed: Int,
    val lastRunAt: Long?,
    val lastError: String?,
)

/** Ergebnis von [FolderBackupManager.addFolder]. */
sealed interface AddFolderResult {
    data class Added(val name: String) : AddFolderResult
    data object AlreadyAdded : AddFolderResult
    data object Failed : AddFolderResult
}

/**
 * Verwaltung der gesicherten Ordner (Einstellungen): hinzufügen (per SAF mit dauerhafter Leseberechtigung oder per
 * Dateipfad mit „Zugriff auf alle Dateien“), entfernen, Übersicht mit Zählern, „Jetzt sichern“. Die eigentliche Arbeit
 * macht [FolderBackupWorker] über [WorkScheduler].
 */
@Singleton
class FolderBackupManager @Inject constructor(
    @ApplicationContext private val context: Context,
    private val db: PolderDatabase,
    private val scheduler: WorkScheduler,
    private val scanner: FolderScanner,
    private val progress: FolderBackupProgressTracker,
    private val storage: LocalStorage,
) {
    private val dao get() = db.folderBackupDao()

    /** Ordner mit Zählern (aktualisiert sich mit jeder Änderung der Tabellen). */
    val overview: Flow<List<FolderOverview>> = combine(dao.observeFolders(), dao.observeStats()) { folders, stats ->
        val byFolder = stats.associateBy { it.folderId }
        folders.map { f ->
            val s = byFolder[f.id]
            FolderOverview(
                id = f.id,
                name = f.displayName,
                treeUri = f.treeUri,
                isLocalPath = FolderSources.parse(f.treeUri) is FolderSource.LocalPath,
                fileCount = s?.fileCount ?: 0,
                uploaded = s?.uploaded ?: 0,
                pending = s?.pending ?: 0,
                failed = s?.failed ?: 0,
                lastRunAt = f.lastRunAt,
                lastError = f.lastError,
            )
        }
    }

    val progressState get() = progress.state

    /**
     * Nimmt den per `ACTION_OPEN_DOCUMENT_TREE` gewählten Ordner auf: dauerhafte Leseberechtigung sichern, eintragen,
     * periodische Sicherung einplanen und sofort einen Lauf starten.
     */
    suspend fun addFolder(treeUri: Uri): AddFolderResult {
        try {
            context.contentResolver.takePersistableUriPermission(treeUri, Intent.FLAG_GRANT_READ_URI_PERMISSION)
        } catch (_: SecurityException) {
            return AddFolderResult.Failed
        }
        if (dao.folderByUri(treeUri.toString()) != null) return AddFolderResult.AlreadyAdded
        return insert(treeUri.toString(), scanner.displayName(treeUri) ?: treeUri.lastPathSegment?.substringAfterLast(':'))
    }

    /**
     * Nimmt einen im eigenen Ordner-Wähler gewählten Pfad auf (nur mit „Zugriff auf alle Dateien“; nicht die
     * Speicherwurzel, nicht `Android/data`/`Android/obb`, keine symbolischen Links). Gespeichert als `file://`-URI.
     */
    suspend fun addLocalFolder(path: String): AddFolderResult {
        if (!storage.hasAllFilesAccess()) return AddFolderResult.Failed
        val normalized = StoragePathRules.normalize(path) ?: return AddFolderResult.Failed
        val usable = withContext(Dispatchers.IO) {
            StoragePathRules.check(normalized, storage.rootPaths()) == PathCheck.OK && storage.isRealDirectory(normalized)
        }
        if (!usable) return AddFolderResult.Failed
        val stored = FolderSource.LocalPath(normalized).stored
        if (dao.folderByUri(stored) != null) return AddFolderResult.AlreadyAdded
        return insert(stored, normalized.substringAfterLast('/'))
    }

    /** Eintragen (eindeutiger Name in der Cloud), periodische Sicherung einplanen und sofort einen Lauf starten. */
    private suspend fun insert(stored: String, rawName: String?): AddFolderResult {
        val base = CloudPaths.sanitizeName(rawName, "Ordner")
        val name = CloudPaths.uniqueName(base, dao.folders().map { it.displayName })
        val id = dao.insertFolder(BackupFolderEntity(treeUri = stored, displayName = name, addedAt = System.currentTimeMillis()))
        if (id < 0) return AddFolderResult.AlreadyAdded
        scheduler.scheduleFolderBackup()
        scheduler.folderBackupNow(manual = true)
        return AddFolderResult.Added(name)
    }

    /** Entfernt den Ordner aus der Sicherung (die schon gesicherten Dateien bleiben in der Cloud). */
    suspend fun removeFolder(id: Long) {
        val folder = dao.folder(id) ?: return
        dao.removeFolder(id)
        val source = FolderSources.parse(folder.treeUri)
        if (source is FolderSource.Tree) {
            try {
                context.contentResolver.releasePersistableUriPermission(Uri.parse(source.uri), Intent.FLAG_GRANT_READ_URI_PERMISSION)
            } catch (_: SecurityException) {
                // Berechtigung war schon weg
            }
        }
        scheduler.scheduleFolderBackup() // ohne Ordner wird die periodische Arbeit abgebrochen
    }

    /** Gibt es Ordner per Dateipfad (die „Zugriff auf alle Dateien“ brauchen)? */
    suspend fun hasLocalPathFolders(): Boolean = dao.folders().any { FolderSources.parse(it.treeUri) is FolderSource.LocalPath }

    /** „Jetzt sichern“ (nicht, solange schon ein Lauf läuft). */
    suspend fun backupNow() {
        if (progress.state.value.running) return
        scheduler.folderBackupNow(manual = true)
    }
}
