package com.lumamedien.polder.data.folders

import android.content.ContentResolver
import android.content.Context
import android.net.Uri
import android.provider.DocumentsContract
import com.lumamedien.polder.data.files.FolderSource
import com.lumamedien.polder.data.files.ScannedFile
import com.lumamedien.polder.data.files.StoragePathRules
import dagger.hilt.android.qualifiers.ApplicationContext
import kotlinx.coroutines.Dispatchers
import kotlinx.coroutines.ensureActive
import kotlinx.coroutines.withContext
import java.io.File
import javax.inject.Inject
import javax.inject.Singleton
import kotlin.coroutines.coroutineContext

/**
 * Liest einen gesicherten Ordner rekursiv – je nach [FolderSource]:
 * - per Storage Access Framework gewählt: direkte `ContentResolver`-Abfragen der Kind-Dokumente (viel schneller als
 *   `DocumentFile`, das pro Eintrag eine eigene Abfrage macht),
 * - per Dateipfad (eigener Ordner-Wähler, „Zugriff auf alle Dateien“): [LocalFolderWalker], ohne symbolischen Links
 *   zu folgen und ohne `Android/data`/`Android/obb`.
 * Nicht lesbare Unterordner machen den Scan „unvollständig“ ([ScanResult.complete] = false), brechen ihn aber nicht ab.
 */
@Singleton
class FolderScanner @Inject constructor(
    @ApplicationContext private val context: Context,
    private val storage: LocalStorage,
) {

    private val resolver: ContentResolver get() = context.contentResolver

    /** Anzeigename des gewählten Ordners (null, wenn er sich nicht lesen lässt). */
    fun displayName(treeUri: Uri): String? = try {
        val docId = DocumentsContract.getTreeDocumentId(treeUri)
        val uri = DocumentsContract.buildDocumentUriUsingTree(treeUri, docId)
        resolver.query(uri, arrayOf(DocumentsContract.Document.COLUMN_DISPLAY_NAME), null, null, null)?.use { c ->
            if (c.moveToFirst() && !c.isNull(0)) c.getString(0) else null
        }
    } catch (_: Exception) {
        null
    }

    /** Ist der Ordner noch erreichbar (Berechtigung vorhanden, Datenträger eingebunden)? */
    fun isReachable(treeUri: Uri): Boolean = try {
        val docId = DocumentsContract.getTreeDocumentId(treeUri)
        val uri = DocumentsContract.buildDocumentUriUsingTree(treeUri, docId)
        resolver.query(uri, arrayOf(DocumentsContract.Document.COLUMN_DOCUMENT_ID), null, null, null)?.use { it.moveToFirst() } ?: false
    } catch (_: Exception) {
        false
    }

    /** Ist die Quelle erreichbar? (Ob „Zugriff auf alle Dateien“ erteilt ist, prüft der Aufrufer vorher.) */
    fun isReachable(source: FolderSource): Boolean = when (source) {
        is FolderSource.Tree -> isReachable(Uri.parse(source.uri))
        is FolderSource.LocalPath -> LocalFolderWalker.isRealDirectory(File(source.path))
    }

    suspend fun scan(source: FolderSource): ScanResult = when (source) {
        is FolderSource.Tree -> scan(Uri.parse(source.uri))
        is FolderSource.LocalPath -> scanLocal(source.path)
    }

    private suspend fun scanLocal(path: String): ScanResult = withContext(Dispatchers.IO) {
        val job = coroutineContext
        val roots = storage.rootPaths()
        LocalFolderWalker.scan(
            root = File(path),
            isBlockedDir = { StoragePathRules.isRestricted(it, roots) },
            checkActive = { job.ensureActive() },
        )
    }

    suspend fun scan(treeUri: Uri): ScanResult = withContext(Dispatchers.IO) {
        val files = ArrayList<ScannedFile>()
        var complete = true
        val rootDocId = DocumentsContract.getTreeDocumentId(treeUri)
        // Iterativ (kein Stapelüberlauf bei tiefen Bäumen); Tiefenbegrenzung gegen Verzeichnisschleifen
        val stack = ArrayDeque<Pending>()
        stack.addLast(Pending(rootDocId, "", 0))
        while (stack.isNotEmpty()) {
            coroutineContext.ensureActive()
            val dir = stack.removeLast()
            val children = list(treeUri, dir.docId)
            if (children == null) {
                complete = false
                continue
            }
            for (child in children) {
                val relative = if (dir.relativePath.isEmpty()) child.name else dir.relativePath + "/" + child.name
                if (child.isDirectory) {
                    if (dir.depth + 1 > MAX_DEPTH) {
                        complete = false
                    } else {
                        stack.addLast(Pending(child.docId, relative, dir.depth + 1))
                    }
                } else if (child.size >= 0) {
                    val uri = DocumentsContract.buildDocumentUriUsingTree(treeUri, child.docId)
                    files.add(ScannedFile(relative, uri.toString(), child.size, child.lastModified, child.mimeType))
                }
                // Dateien ohne bekannte Größe (virtuelle Dokumente, z. B. Google-Formate) lassen sich nicht hochladen
            }
        }
        ScanResult(files, complete)
    }

    private class Pending(val docId: String, val relativePath: String, val depth: Int)

    private class Child(
        val docId: String,
        val name: String,
        val isDirectory: Boolean,
        val size: Long,
        val lastModified: Long,
        val mimeType: String?,
    )

    /** Kinder eines Verzeichnisses; null = nicht lesbar. */
    private fun list(treeUri: Uri, parentDocId: String): List<Child>? {
        val childrenUri = DocumentsContract.buildChildDocumentsUriUsingTree(treeUri, parentDocId)
        val projection = arrayOf(
            DocumentsContract.Document.COLUMN_DOCUMENT_ID,
            DocumentsContract.Document.COLUMN_DISPLAY_NAME,
            DocumentsContract.Document.COLUMN_MIME_TYPE,
            DocumentsContract.Document.COLUMN_SIZE,
            DocumentsContract.Document.COLUMN_LAST_MODIFIED,
        )
        return try {
            resolver.query(childrenUri, projection, null, null, null)?.use { c ->
                val out = ArrayList<Child>(c.count.coerceAtLeast(0))
                while (c.moveToNext()) {
                    val docId = c.getString(0) ?: continue
                    val name = c.getString(1)?.takeIf { it.isNotEmpty() } ?: continue
                    val mime = c.getString(2)
                    val isDir = mime == DocumentsContract.Document.MIME_TYPE_DIR
                    out.add(
                        Child(
                            docId = docId,
                            name = name,
                            isDirectory = isDir,
                            size = if (c.isNull(3)) -1L else c.getLong(3),
                            lastModified = if (c.isNull(4)) 0L else c.getLong(4),
                            mimeType = mime,
                        ),
                    )
                }
                out
            }
        } catch (_: Exception) {
            null
        }
    }

    private companion object {
        const val MAX_DEPTH = 64
    }
}
