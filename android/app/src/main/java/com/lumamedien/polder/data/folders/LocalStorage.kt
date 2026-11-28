package com.lumamedien.polder.data.folders

import android.content.ActivityNotFoundException
import android.content.Context
import android.content.Intent
import android.net.Uri
import android.os.Environment
import android.os.storage.StorageManager
import android.provider.Settings
import com.lumamedien.polder.data.files.StoragePathRules
import dagger.hilt.android.qualifiers.ApplicationContext
import java.io.File
import javax.inject.Inject
import javax.inject.Singleton

/** Ein eingebundener Speicher (intern, SD-Karte, USB) für den eigenen Ordner-Wähler. */
data class StorageRoot(val path: String, val label: String, val primary: Boolean)

/**
 * Dateisystem-Zugriff der Ordnersicherung per Dateipfad: „Zugriff auf alle Dateien“ (`MANAGE_EXTERNAL_STORAGE`),
 * eingebundene Speicher und deren Unterordner. Ohne diese Berechtigung ist nur die SAF-Auswahl möglich.
 */
@Singleton
class LocalStorage @Inject constructor(@ApplicationContext private val context: Context) {

    fun hasAllFilesAccess(): Boolean = Environment.isExternalStorageManager()

    /** Eingebundene Speicher, interner zuerst; Rückfall `Environment.getExternalStorageDirectory()`. */
    fun roots(): List<StorageRoot> {
        val out = ArrayList<StorageRoot>()
        val volumes = try {
            context.getSystemService(StorageManager::class.java)?.storageVolumes.orEmpty()
        } catch (_: Exception) {
            emptyList()
        }
        for (volume in volumes) {
            val state = volume.state
            if (state != Environment.MEDIA_MOUNTED && state != Environment.MEDIA_MOUNTED_READ_ONLY) continue
            val path = volume.directory?.path?.let { StoragePathRules.normalize(it) } ?: continue
            if (out.any { it.path == path }) continue
            out.add(StorageRoot(path, volume.getDescription(context) ?: File(path).name, volume.isPrimary))
        }
        if (out.none { it.primary }) {
            @Suppress("DEPRECATION") // für Dateipfade mit „Zugriff auf alle Dateien“ weiterhin der richtige Weg
            val primary = StoragePathRules.normalize(Environment.getExternalStorageDirectory().path)
            if (primary != null && out.none { it.path == primary }) out.add(0, StorageRoot(primary, primary.substringAfterLast('/'), true))
        }
        return out.sortedByDescending { it.primary }
    }

    fun rootPaths(): List<String> = roots().map { it.path }

    /** Unterordner für den Wähler (blockierend, auf `Dispatchers.IO` rufen); null = nicht lesbar. */
    fun listDirectories(path: String): List<LocalFolderWalker.DirEntry>? = LocalFolderWalker.listDirectories(File(path))

    /** Echtes Verzeichnis (kein symbolischer Link)? Blockierend. */
    fun isRealDirectory(path: String): Boolean = LocalFolderWalker.isRealDirectory(File(path))

    companion object {
        /**
         * Öffnet die Systemseite „Zugriff auf alle Dateien“ für diese App, ersatzweise die allgemeine Liste
         * (manche Geräte kennen die App-Seite nicht). false = keine der Seiten vorhanden.
         */
        fun openAllFilesAccessSettings(context: Context): Boolean {
            val forApp = Intent(Settings.ACTION_MANAGE_APP_ALL_FILES_ACCESS_PERMISSION, Uri.fromParts("package", context.packageName, null))
            val general = Intent(Settings.ACTION_MANAGE_ALL_FILES_ACCESS_PERMISSION)
            for (intent in listOf(forApp, general)) {
                try {
                    context.startActivity(intent)
                    return true
                } catch (_: ActivityNotFoundException) {
                    // nächste Variante
                } catch (_: SecurityException) {
                    // nächste Variante
                }
            }
            return false
        }
    }
}
