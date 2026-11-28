package com.lumamedien.polder.provider

import android.content.ContentResolver
import android.content.Context
import android.content.res.AssetFileDescriptor
import android.database.Cursor
import android.database.MatrixCursor
import android.graphics.Point
import android.os.Bundle
import android.os.CancellationSignal
import android.os.ParcelFileDescriptor
import android.provider.DocumentsContract
import android.provider.DocumentsContract.Document
import android.provider.DocumentsContract.Root
import android.provider.DocumentsProvider
import com.lumamedien.polder.R
import com.lumamedien.polder.data.db.ProviderQueries
import kotlinx.coroutines.CoroutineScope
import kotlinx.coroutines.Dispatchers
import kotlinx.coroutines.SupervisorJob
import kotlinx.coroutines.delay
import kotlinx.coroutines.isActive
import kotlinx.coroutines.launch
import java.io.FileNotFoundException
import java.util.concurrent.atomic.AtomicBoolean

/**
 * Eintrag „Polder“ im System-Dateiauswahldialog (docs/KONZEPT.md 9.2), nur lesend.
 *
 * Baum: Zeitleiste/<Jahr>/<Monat>, Alben/<Kategorie|Google-Album>, Personen/<Name>, Favoriten.
 * Nur Cloud-Medien (nicht im Papierkorb, nicht ausgeblendet). Dokument-IDs siehe [DocId].
 * Ohne Anmeldung gibt es keine Wurzel und keinen Zugriff (auch nicht über noch gültige URI-Berechtigungen).
 * Die Methoden laufen auf Binder-Threads und dürfen blockieren. Unbekannte Ausnahmen werden in vom Binder
 * transportierbare umgewandelt ([ProviderErrors]), damit sie nicht den App-Prozess beenden.
 */
class PolderDocumentsProvider : DocumentsProvider() {

    private val scope = CoroutineScope(SupervisorJob() + Dispatchers.Default)
    private val watching = AtomicBoolean(false)

    private fun ctx(): Context = context ?: throw IllegalStateException("Kein Kontext")

    private fun backend(): ProviderBackend {
        val b = providerBackend(ctx())
        startWatching()
        return b
    }

    private fun authority(): String = ctx().packageName + ".documents"

    override fun onCreate(): Boolean = true

    /**
     * Beim ersten Zugriff starten (nicht in onCreate: Hilt ist dort noch nicht bereit): offene Ordnerlisten bei
     * Änderungen der Datenbank neu laden lassen. Fehler werden mit Pause wiederholt statt die Überwachung für
     * immer zu beenden. (Wurzel-Benachrichtigungen bei An-/Abmelden kommen aus [ProviderAccess].)
     */
    private fun startWatching() {
        if (!watching.compareAndSet(false, true)) return
        scope.launch {
            while (isActive) {
                try {
                    providerBackend(ctx()).contentChanges().collect { notifyContentChanged() }
                } catch (e: kotlinx.coroutines.CancellationException) {
                    throw e
                } catch (_: Exception) {
                    // Komponente noch nicht bereit o. Ä. – später erneut versuchen
                }
                delay(WATCH_RETRY_MS)
            }
        }
    }

    private fun notifyContentChanged() {
        ctx().contentResolver.notifyChange(ProviderAccess.changesUri(authority()), null)
    }

    private inline fun <T> guarded(block: () -> T): T = try {
        block()
    } catch (e: Exception) {
        throw ProviderErrors.sanitize(e)
    }

    private inline fun <T> guardedFile(block: () -> T): T = try {
        block()
    } catch (e: Exception) {
        throw ProviderErrors.sanitizeForFile(e)
    }

    // ---- Wurzel ----

    override fun queryRoots(projection: Array<out String>?): Cursor = guarded {
        val columns = projection?.toList()?.toTypedArray() ?: DEFAULT_ROOT_PROJECTION
        val result = MatrixCursor(columns)
        val backend = backend()
        if (!backend.isSignedIn()) return@guarded result
        result.addMap(
            mapOf(
                Root.COLUMN_ROOT_ID to ROOT_ID,
                Root.COLUMN_DOCUMENT_ID to DocId.ROOT_ID,
                Root.COLUMN_TITLE to backend.rootTitle(),
                Root.COLUMN_ICON to R.drawable.ic_provider_root,
                Root.COLUMN_FLAGS to (Root.FLAG_SUPPORTS_IS_CHILD or Root.FLAG_SUPPORTS_SEARCH or Root.FLAG_SUPPORTS_RECENTS),
                Root.COLUMN_MIME_TYPES to "image/*\nvideo/*",
            ),
        )
        result
    }

    // ---- Dokumente ----

    override fun queryDocument(documentId: String, projection: Array<out String>?): Cursor = guarded {
        val result = MatrixCursor(documentColumns(projection))
        val backend = backend()
        backend.requireSignedIn()
        val id = DocId.parse(documentId) ?: throw FileNotFoundException("Invalid ID: $documentId")
        if (id == DocId.Root) {
            result.addMap(folderRow(DocId.ROOT_ID, backend.rootTitle(), 0))
        } else {
            val entry = backend.describe(id) ?: throw FileNotFoundException("Not found: $documentId")
            result.addMap(entryRow(backend, entry))
        }
        result
    }

    override fun queryChildDocuments(parentDocumentId: String, projection: Array<out String>?, sortOrder: String?): Cursor =
        listChildren(parentDocumentId, projection, 0, 0, honored = false)

    /** Mit Seitenangaben (ContentResolver.QUERY_ARG_LIMIT / QUERY_ARG_OFFSET); ohne Angabe höchstens [ProviderBackend.MAX_LISTING] Medien. */
    override fun queryChildDocuments(parentDocumentId: String, projection: Array<out String>?, queryArgs: Bundle?): Cursor {
        val limit = queryArgs?.getInt(ContentResolver.QUERY_ARG_LIMIT, 0) ?: 0
        val offset = queryArgs?.getInt(ContentResolver.QUERY_ARG_OFFSET, 0) ?: 0
        return listChildren(parentDocumentId, projection, limit, offset, honored = limit > 0 || offset > 0)
    }

    private fun listChildren(parentDocumentId: String, projection: Array<out String>?, limit: Int, offset: Int, honored: Boolean): Cursor =
        guarded {
            val result = MatrixCursor(documentColumns(projection))
            val backend = backend()
            backend.requireSignedIn()
            val parent = DocId.parse(parentDocumentId) ?: throw FileNotFoundException("Invalid ID: $parentDocumentId")
            if (parent is DocId.Media) throw FileNotFoundException("Not a folder: $parentDocumentId")
            for (entry in backend.children(parent, limit, offset)) result.addMap(entryRow(backend, entry))
            result.setNotificationUri(ctx().contentResolver, ProviderAccess.changesUri(authority()))
            if (honored) {
                result.extras = Bundle().apply {
                    putStringArray(
                        ContentResolver.EXTRA_HONORED_ARGS,
                        arrayOf(ContentResolver.QUERY_ARG_LIMIT, ContentResolver.QUERY_ARG_OFFSET),
                    )
                }
            }
            result
        }

    override fun queryRecentDocuments(rootId: String, projection: Array<out String>?): Cursor = guarded {
        val result = MatrixCursor(documentColumns(projection))
        val backend = backend()
        if (!backend.isSignedIn()) return@guarded result
        for (entry in backend.mediaEntries(backend.mediaRows(ProviderQueries.recent(RECENT_LIMIT)))) {
            result.addMap(entryRow(backend, entry))
        }
        result.setNotificationUri(ctx().contentResolver, ProviderAccess.changesUri(authority()))
        result
    }

    override fun querySearchDocuments(rootId: String, query: String, projection: Array<out String>?): Cursor = guarded {
        val result = MatrixCursor(documentColumns(projection))
        val backend = backend()
        if (!backend.isSignedIn() || query.isBlank()) return@guarded result
        for (entry in backend.mediaEntries(backend.mediaRows(ProviderQueries.search(query.trim(), SEARCH_LIMIT)))) {
            result.addMap(entryRow(backend, entry))
        }
        result
    }

    override fun isChildDocument(parentDocumentId: String, documentId: String): Boolean = guarded {
        val parent = DocId.parse(parentDocumentId) ?: return@guarded false
        val child = DocId.parse(documentId) ?: return@guarded false
        val backend = backend()
        if (!backend.isSignedIn()) return@guarded false
        backend.isDescendant(parent, child)
    }

    override fun openDocument(documentId: String, mode: String, signal: CancellationSignal?): ParcelFileDescriptor = guardedFile {
        // Nur lesen: jede Schreib-/Anhänge-/Kürzen-Angabe ablehnen
        if (mode.any { it == 'w' || it == 'a' || it == 't' }) throw SecurityException("Polder is read-only")
        signal?.throwIfCanceled()
        val id = DocId.parse(documentId) as? DocId.Media ?: throw FileNotFoundException("Not a media item: $documentId")
        backend().openOriginal(id.mediaId)
    }

    override fun openDocumentThumbnail(documentId: String, sizeHint: Point, signal: CancellationSignal?): AssetFileDescriptor = guardedFile {
        val id = DocId.parse(documentId) as? DocId.Media ?: throw FileNotFoundException("Not a media item: $documentId")
        val backend = backend()
        backend.requireSignedIn()
        backend.openThumb(id.mediaId, signal)
    }

    // ---- Zeilen ----

    private fun documentColumns(projection: Array<out String>?): Array<String> =
        projection?.toList()?.toTypedArray() ?: DEFAULT_DOCUMENT_PROJECTION

    private fun folderRow(documentId: String, name: String, flags: Int): Map<String, Any?> = mapOf(
        Document.COLUMN_DOCUMENT_ID to documentId,
        Document.COLUMN_MIME_TYPE to Document.MIME_TYPE_DIR,
        Document.COLUMN_DISPLAY_NAME to name,
        Document.COLUMN_LAST_MODIFIED to null,
        Document.COLUMN_FLAGS to flags,
        Document.COLUMN_SIZE to null,
    )

    private fun entryRow(backend: ProviderBackend, entry: TreeEntry): Map<String, Any?> = when (entry) {
        // Ordner mit Medien nach Datum sortieren lassen (neueste zuerst) – die übrigen nach Name
        is TreeEntry.Folder -> folderRow(entry.id.encode(), entry.name, if (hasMedia(entry.id)) Document.FLAG_DIR_PREFERS_LAST_MODIFIED else 0)
        is TreeEntry.MediaFile -> mapOf(
            Document.COLUMN_DOCUMENT_ID to DocId.Media(entry.row.id).encode(),
            Document.COLUMN_MIME_TYPE to backend.mimeOf(entry.row),
            Document.COLUMN_DISPLAY_NAME to entry.name,
            Document.COLUMN_LAST_MODIFIED to entry.row.takenAt,
            Document.COLUMN_FLAGS to (if (entry.row.hasThumb) Document.FLAG_SUPPORTS_THUMBNAIL else 0),
            Document.COLUMN_SIZE to entry.row.size,
        )
    }

    private fun hasMedia(id: DocId.Dir): Boolean = ProviderQueries.whereFor(id) != null

    /** Zeile in der Reihenfolge der angefragten Spalten (unbekannte Spalten = null). */
    private fun MatrixCursor.addMap(values: Map<String, Any?>) {
        val names = columnNames
        val row = arrayOfNulls<Any>(names.size)
        for (i in names.indices) row[i] = values[names[i]]
        addRow(row)
    }

    private companion object {
        const val ROOT_ID = "polder"
        const val RECENT_LIMIT = 64
        const val SEARCH_LIMIT = 200
        const val WATCH_RETRY_MS = 5_000L

        val DEFAULT_ROOT_PROJECTION = arrayOf(
            Root.COLUMN_ROOT_ID, Root.COLUMN_DOCUMENT_ID, Root.COLUMN_TITLE, Root.COLUMN_ICON,
            Root.COLUMN_FLAGS, Root.COLUMN_MIME_TYPES,
        )

        val DEFAULT_DOCUMENT_PROJECTION = arrayOf(
            Document.COLUMN_DOCUMENT_ID, Document.COLUMN_MIME_TYPE, Document.COLUMN_DISPLAY_NAME,
            Document.COLUMN_LAST_MODIFIED, Document.COLUMN_FLAGS, Document.COLUMN_SIZE,
        )
    }
}
