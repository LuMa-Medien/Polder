package com.lumamedien.polder.data.files

import com.lumamedien.polder.data.remote.ApiClient
import com.lumamedien.polder.data.remote.dto.CreateFolderRequest
import com.lumamedien.polder.data.remote.dto.FileNodeDto
import com.lumamedien.polder.data.remote.dto.FolderChildrenResponse
import com.lumamedien.polder.data.remote.dto.RestoreNodeRequest
import kotlinx.serialization.json.JsonObject
import kotlinx.serialization.json.buildJsonObject
import kotlinx.serialization.json.put
import javax.inject.Inject
import javax.inject.Singleton

/**
 * Zugriff auf „Dateien“ (docs/API.md): Ordnerinhalt, Papierkorb, Freigaben, Suche und die Änderungen (Neuer Ordner,
 * Umbenennen, Verschieben, Löschen, Wiederherstellen). Alle Fehler kommen als `ApiException` an.
 */
@Singleton
class FilesRepository @Inject constructor(private val apiClient: ApiClient) {

    /** Gesamter Inhalt eines Ordners ([folderId] = null: eigene Wurzel), serverseitig sortiert (Ordner zuerst). */
    suspend fun folder(folderId: String?, sort: FileSortKey, descending: Boolean): FolderPage {
        val id = folderId ?: ROOT
        val order = if (descending) "desc" else "asc"
        val items = ArrayList<FileItem>()
        var first: FolderChildrenResponse? = null
        var cursor: String? = null
        var pages = 0
        do {
            val page = apiClient.call { fileChildren(id, cursor, PAGE_SIZE, sort.api, order) }
            if (first == null) first = page
            items.addAll(page.items.map { it.toItem() })
            cursor = page.nextCursor
            pages++
        } while (cursor != null && pages < MAX_PAGES)
        val folder = first?.folder?.toItem()
        val path = first?.path.orEmpty().map { PathEntry(it.id, it.name) }
        return FolderPage(folder, buildCrumbs(path, folder), items)
    }

    /** Papierkorb (nur die gelöschten Wurzeln – ein gelöschter Ordner erscheint ohne seinen Inhalt). */
    suspend fun trash(): List<FileItem> {
        val out = ArrayList<FileItem>()
        var cursor: String? = null
        var pages = 0
        do {
            val page = apiClient.call { fileTrash(cursor, PAGE_SIZE) }
            out.addAll(page.items.map { it.toItem() })
            cursor = page.nextCursor
            pages++
        } while (cursor != null && pages < MAX_PAGES)
        return out
    }

    /** „Für mich freigegeben“: angenommene Freigaben anderer. */
    suspend fun shared(): List<FileItem> = apiClient.call { fileShared() }.items.map { it.toItem() }

    /** Suche nach Namen (ohne Beachtung der Groß-/Kleinschreibung). */
    suspend fun search(query: String): List<FileItem> = apiClient.call { fileSearch(query.trim(), SEARCH_LIMIT) }.items.map { it.toItem() }

    suspend fun createFolder(parentId: String?, name: String): FileItem =
        apiClient.call { createFolder(CreateFolderRequest(parentId = parentId, name = name)) }.toItem()

    suspend fun rename(id: String, name: String): FileItem = patch(id) { put("name", name) }

    /** Verschieben; [parentId] = null: in die eigene Wurzel. */
    suspend fun move(id: String, parentId: String?): FileItem = patch(id) { put("parentId", parentId) }

    /** In den Papierkorb (30 Tage wiederherstellbar). */
    suspend fun trash(id: String): FileItem = apiClient.call { trashFileNode(id) }.toItem()

    /** Aus dem Papierkorb holen; bei gleichem Namen im Ordner wird umbenannt statt zu scheitern. */
    suspend fun restore(id: String): FileItem =
        apiClient.call { restoreFileNode(id, RestoreNodeRequest(onConflict = "rename")) }.toItem()

    suspend fun purge(id: String) = apiClient.callUnit { purgeFileNode(id) }

    suspend fun emptyTrash() = apiClient.callUnit { emptyFileTrash() }

    private suspend fun patch(id: String, build: kotlinx.serialization.json.JsonObjectBuilder.() -> Unit): FileItem {
        val body: JsonObject = buildJsonObject(build)
        val node: FileNodeDto = apiClient.call { patchFileNode(id, body) }
        return node.toItem()
    }

    companion object {
        /** Pfadsegment der eigenen Wurzel in `GET /files/folders/{id|root}/children`. */
        const val ROOT = "root"
        private const val PAGE_SIZE = 200
        private const val MAX_PAGES = 100
        private const val SEARCH_LIMIT = 100
    }
}
