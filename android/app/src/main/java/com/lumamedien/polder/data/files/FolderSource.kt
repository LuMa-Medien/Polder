package com.lumamedien.polder.data.files

import java.net.URI
import java.net.URISyntaxException

/**
 * Herkunft eines gesicherten Ordners (rein, unit-getestet). Gespeichert wird sie unverändert in
 * `backup_folder.tree_uri` – ohne Schemaänderung:
 * - [Tree]: per Storage Access Framework gewählter Baum (`content://…/tree/…`, dauerhafte Leseberechtigung),
 * - [LocalPath]: im eigenen Ordner-Wähler gewählter Dateipfad (`file:///storage/emulated/0/Download`), nur mit
 *   „Zugriff auf alle Dateien“ lesbar. So lassen sich auch `Download` und Co. sichern, die Android über
 *   `ACTION_OPEN_DOCUMENT_TREE` sperrt.
 * Dateien eines [LocalPath]-Ordners tragen in `folder_file.uri` ebenfalls einen `file://`-URI ([FolderSources.fileUri]).
 */
sealed interface FolderSource {
    /** Wert für `backup_folder.tree_uri`. */
    val stored: String

    data class Tree(val uri: String) : FolderSource {
        override val stored: String get() = uri
    }

    /** [path] absolut und normalisiert (ohne abschließenden „/“, siehe [StoragePathRules.normalize]). */
    data class LocalPath(val path: String) : FolderSource {
        override val stored: String get() = FolderSources.fileUri(path)
    }
}

object FolderSources {
    /** Gespeicherten Wert deuten: `file://` → [FolderSource.LocalPath], alles andere (bestehende SAF-Ordner) → [FolderSource.Tree]. */
    fun parse(stored: String): FolderSource =
        pathFromFileUri(stored)?.let { FolderSource.LocalPath(it) } ?: FolderSource.Tree(stored)

    /** `file:///…` mit kodierten Sonderzeichen (Leerzeichen, `%`, `#`, `?`, Umlaute) – umkehrbar über [pathFromFileUri]. */
    fun fileUri(path: String): String = URI("file", "", path, null, null).toASCIIString()

    /** Absoluter Pfad eines `file://`-URI, sonst null (auch für `content://`). */
    fun pathFromFileUri(uri: String): String? {
        if (!uri.startsWith("file:", ignoreCase = true)) return null
        return try {
            URI(uri).path?.takeIf { it.startsWith("/") }
        } catch (_: URISyntaxException) {
            null
        }
    }
}
