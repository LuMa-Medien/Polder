package com.lumamedien.polder.data.files

import com.lumamedien.polder.data.remote.dto.FileNodeDto
import com.lumamedien.polder.data.workspaces.WorkspaceUpload
import com.lumamedien.polder.data.workspaces.toWorkspaceUpload
import com.lumamedien.polder.util.MediaTime
import java.util.Locale

/** Datei oder Ordner in der Cloud, wie die Oberfläche ihn braucht. */
data class FileItem(
    val id: String,
    val parentId: String?,
    val name: String,
    val isFolder: Boolean,
    val size: Long,
    val mimeType: String?,
    val versionId: String?,
    /** Änderungszeit der Datei beim Client (UTC-Millis). */
    val modifiedAt: Long?,
    /** Letzte Änderung des Eintrags in der Cloud (UTC-Millis). */
    val updatedAt: Long?,
    /** owner | editor | viewer */
    val role: String,
    /** Über einen Workspace-Link hochgeladen (Nachweis für die Datei-Details); sonst null. */
    val workspaceUpload: WorkspaceUpload? = null,
    val shared: Boolean,
    val trashedAt: Long?,
    val purgeAt: Long?,
    val childCount: Int?,
    /** Nur in Suchergebnissen: Pfad der Datei. */
    val path: String?,
    /** Nur in „Für mich freigegeben“: Name (sonst E-Mail) des Freigebenden. */
    val sharedBy: String?,
    /** Vorschau der Datei (Bilder, RAW, Videos, 360°); null = keine vorgesehen. */
    val preview: FilePreview? = null,
) {
    /** Darf der Nutzer hier ändern (hochladen, umbenennen, verschieben, löschen)? */
    val canEdit: Boolean get() = role == "owner" || role == "editor"

    val kind: FileKind get() = FileKinds.of(isFolder, mimeType, name)
}

fun FileNodeDto.toItem(): FileItem = FileItem(
    id = id,
    parentId = parentId,
    name = name,
    isFolder = isFolder,
    size = size,
    mimeType = mimeType,
    versionId = versionId,
    modifiedAt = MediaTime.parseIso(modifiedAt),
    updatedAt = MediaTime.parseIso(updatedAt),
    role = role,
    workspaceUpload = if (isFolder) null else workspaceUpload?.toWorkspaceUpload(),
    shared = shared,
    trashedAt = MediaTime.parseIso(trashedAt),
    purgeAt = MediaTime.parseIso(purgeAt),
    childCount = childCount,
    path = path,
    sharedBy = sharedBy?.let { it.displayName?.takeIf { n -> n.isNotBlank() } ?: it.email },
    preview = if (isFolder) null else preview?.toPreview(),
)

/** Eintrag des Brotkrumenpfads. */
data class PathEntry(val id: String, val name: String)

/** Inhalt eines Ordners. [crumbs] = Pfad von der Wurzel (ohne Wurzel) bis einschließlich dieses Ordners. */
data class FolderPage(
    val folder: FileItem?,
    val crumbs: List<PathEntry>,
    val items: List<FileItem>,
)

/** Brotkrumen aus der Serverantwort: ohne „root“-Eintrag, der Ordner selbst als letzter Eintrag. */
fun buildCrumbs(path: List<PathEntry>, folder: FileItem?): List<PathEntry> {
    val raw = path.filter { it.id != "root" }
    return if (folder != null && raw.lastOrNull()?.id != folder.id) raw + PathEntry(folder.id, folder.name) else raw
}

/** Sortierung für Listen, die der Server nicht sortiert (Papierkorb, Freigaben, Suche); Ordner immer zuerst. */
object FileSorting {
    fun sort(items: List<FileItem>, key: FileSortKey, descending: Boolean): List<FileItem> {
        val byKey: Comparator<FileItem> = when (key) {
            FileSortKey.NAME -> compareBy<FileItem> { it.name.lowercase(Locale.ROOT) }
            FileSortKey.MODIFIED -> compareBy<FileItem> { it.modifiedAt ?: it.updatedAt ?: 0L }
            FileSortKey.SIZE -> compareBy<FileItem> { it.size }
        }.thenBy { it.name.lowercase(Locale.ROOT) }
        val ordered = if (descending) byKey.reversed() else byKey
        // Ordner vor Dateien, unabhängig von der Richtung
        return items.sortedWith(compareBy<FileItem> { if (it.isFolder) 0 else 1 }.then(ordered))
    }
}
