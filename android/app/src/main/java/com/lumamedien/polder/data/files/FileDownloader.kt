package com.lumamedien.polder.data.files

import android.content.ClipData
import android.content.Intent
import android.net.Uri
import com.lumamedien.polder.data.remote.ApiClient
import com.lumamedien.polder.util.FileNames
import java.io.File
import javax.inject.Inject
import javax.inject.Singleton

/**
 * Lädt Dateien der Cloud in den App-Cache (Dateien: `GET /files/nodes/{id}/content`, Ordner: ZIP) – für „Öffnen mit …“,
 * Teilen und „Herunterladen“. Schon vollständig geladene Dateien (gleiche Version) werden wiederverwendet.
 * Enthält ein Ordner Link-Uploads aus Workspaces, legt der Server „Urheber und Nutzungsrechte.csv“ (und ggf.
 * „Nutzungsrechte.txt“) oben ins ZIP – die App reicht das ZIP unverändert weiter.
 */
@Singleton
class FileDownloader @Inject constructor(
    private val apiClient: ApiClient,
    private val downloads: CacheDownloads,
) {
    /** Datei bzw. Ordner (als ZIP) im Cache bereitstellen. [onProgress] meldet (geladen, gesamt); gesamt 0 = unbekannt. */
    suspend fun fetch(item: FileItem, onProgress: (done: Long, total: Long) -> Unit): File {
        if (item.isFolder) {
            val target = downloads.targetFor(CacheKeys.forZip(item.id, item.updatedAt), zipName(item.name))
            downloads.existing(target, 0L)?.let { return it }
            downloads.prepare(0L)
            return downloads.write(apiClient.api.fileZip(item.id), target, 0L, onProgress)
        }
        val target = downloads.targetFor(CacheKeys.forNode(item.versionId, item.id), item.name)
        downloads.existing(target, item.size)?.let { return it }
        downloads.prepare(item.size)
        return downloads.write(apiClient.api.fileContent(item.id), target, item.size, onProgress)
    }

    /** Name der Datei, wie sie beim Nutzer landet (Ordner → „Name.zip“). */
    fun downloadName(item: FileItem): String = if (item.isFolder) zipName(item.name) else item.name

    /** MIME-Typ der geladenen Datei. */
    fun mimeOf(item: FileItem): String = if (item.isFolder) "application/zip" else FileMimes.resolve(item.mimeType, item.name)

    /** Datei nach `Downloads` kopieren (MediaStore). */
    fun saveToDownloads(file: File, name: String, mime: String): Uri = downloads.saveToDownloads(file, name, mime)

    fun uriFor(file: File): Uri = downloads.uriFor(file)

    private fun zipName(name: String): String = FileNames.safe(name, "Ordner") + ".zip"
}

/** Intents zum Öffnen und Teilen geladener Dateien (Lesezugriff über den FileProvider). */
object FileIntents {

    /** „Öffnen mit …“ (Auswahldialog des Systems). */
    fun view(uri: Uri, mime: String, chooserTitle: String): Intent {
        val clip = ClipData.newRawUri("", uri)
        val view = Intent(Intent.ACTION_VIEW).apply {
            setDataAndType(uri, mime)
            clipData = clip
            addFlags(Intent.FLAG_GRANT_READ_URI_PERMISSION)
        }
        return Intent.createChooser(view, chooserTitle).apply {
            clipData = clip
            addFlags(Intent.FLAG_GRANT_READ_URI_PERMISSION)
        }
    }

    /** Teilen (`ACTION_SEND`). */
    fun send(uri: Uri, mime: String, chooserTitle: String): Intent {
        val clip = ClipData.newRawUri("", uri)
        val send = Intent(Intent.ACTION_SEND).apply {
            type = mime
            putExtra(Intent.EXTRA_STREAM, uri)
            clipData = clip
            addFlags(Intent.FLAG_GRANT_READ_URI_PERMISSION)
        }
        return Intent.createChooser(send, chooserTitle).apply {
            clipData = clip
            addFlags(Intent.FLAG_GRANT_READ_URI_PERMISSION)
        }
    }
}
