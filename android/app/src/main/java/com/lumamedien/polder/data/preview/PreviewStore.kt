package com.lumamedien.polder.data.preview

import android.content.Context
import com.lumamedien.polder.util.FileNames
import dagger.hilt.android.qualifiers.ApplicationContext
import java.io.File
import java.io.IOException
import java.io.InputStream
import java.util.concurrent.atomic.AtomicLong
import javax.inject.Inject
import javax.inject.Singleton

/**
 * Dauerhafter Vorschau-Speicher (NICHT Cache):
 * - Cloud-Thumbs: filesDir/thumbs/<2 Zeichen>/<mediaId>.webp
 * - Thumbs nur-lokaler Medien: filesDir/thumbs-local/<mediastoreId>.webp
 * Große Vorschauen und Originale liegen nur im Cache (Coil-Disk-Cache / Video-Cache).
 */
@Singleton
class PreviewStore @Inject constructor(@ApplicationContext context: Context) {

    private val thumbsDir = File(context.filesDir, "thumbs")
    private val localDir = File(context.filesDir, "thumbs-local")
    private val tmpCounter = AtomicLong()

    fun thumbFile(mediaId: String): File {
        // Die ID kommt vom Server: nur als einzelner, harmloser Dateiname verwenden (kein Pfad-Traversal)
        val id = FileNames.safeId(mediaId)
        return File(File(thumbsDir, id.take(2)), "$id.webp")
    }

    fun hasThumb(mediaId: String): Boolean = thumbFile(mediaId).isFile

    fun existingThumbPath(mediaId: String): String? = thumbFile(mediaId).takeIf { it.isFile }?.absolutePath

    /** Schreibt atomar (tmp + rename). */
    @Throws(IOException::class)
    fun writeThumb(mediaId: String, bytes: ByteArray): File = writeAtomic(thumbFile(mediaId), bytes)

    /**
     * Schreibt atomar: in eine EINDEUTIG benannte Temp-Datei (mehrere Threads können dasselbe Thumb gleichzeitig
     * laden, ohne sich in die Quere zu kommen), dann umbenennen. Ein leerer Strom ist ein Fehler. Die Temp-Datei
     * wird bei jedem Fehler wieder gelöscht.
     */
    @Throws(IOException::class)
    fun writeThumb(mediaId: String, input: InputStream): File {
        val target = thumbFile(mediaId)
        target.parentFile?.mkdirs()
        val tmp = tempFor(target)
        try {
            val written = tmp.outputStream().use { out -> input.copyTo(out) }
            if (written <= 0L) throw IOException("Empty preview")
            if (!tmp.renameTo(target)) throw IOException("Preview could not be saved")
        } finally {
            if (tmp.exists()) tmp.delete()
        }
        return target
    }

    fun deleteThumb(mediaId: String) {
        thumbFile(mediaId).delete()
    }

    fun localThumbFile(mediastoreId: Long): File = File(localDir, "$mediastoreId.webp")

    @Throws(IOException::class)
    fun writeLocalThumb(mediastoreId: Long, bytes: ByteArray): File = writeAtomic(localThumbFile(mediastoreId), bytes)

    fun deleteLocalThumb(mediastoreId: Long) {
        localThumbFile(mediastoreId).delete()
    }

    /** Alles löschen (Abmelden ohne lokale Daten / Kontowechsel). */
    fun clearAll() {
        thumbsDir.deleteRecursively()
        localDir.deleteRecursively()
    }

    /** Belegter Platz in Bytes. */
    fun sizeBytes(): Long = dirSize(thumbsDir) + dirSize(localDir)

    private fun dirSize(dir: File): Long = dir.walkTopDown().filter { it.isFile }.sumOf { it.length() }

    private fun writeAtomic(target: File, bytes: ByteArray): File {
        target.parentFile?.mkdirs()
        val tmp = tempFor(target)
        try {
            tmp.writeBytes(bytes)
            if (!tmp.renameTo(target)) throw IOException("Preview could not be saved")
        } finally {
            if (tmp.exists()) tmp.delete()
        }
        return target
    }

    /** Eindeutiger Temp-Name neben [target] (Zähler), damit gleichzeitige Schreiber getrennt bleiben. */
    private fun tempFor(target: File): File =
        File(target.parentFile, "${target.name}.${tmpCounter.incrementAndGet()}.tmp")
}
