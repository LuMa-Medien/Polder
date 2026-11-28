package com.lumamedien.polder.data.folders

import com.lumamedien.polder.data.files.FolderSources
import com.lumamedien.polder.data.files.ScannedFile
import com.lumamedien.polder.data.files.StoragePathRules
import java.io.File
import java.io.IOException
import java.nio.file.Files
import java.nio.file.InvalidPathException
import java.nio.file.LinkOption
import java.nio.file.NoSuchFileException
import java.nio.file.attribute.BasicFileAttributes

/** Ergebnis eines Scans: gefundene Dateien und ob wirklich alles gelesen werden konnte. */
class ScanResult(val files: List<ScannedFile>, val complete: Boolean)

/**
 * Liest einen Ordner per Dateipfad (`java.io`/`java.nio`, rein und unit-getestet) – für Ordner aus dem eigenen
 * Ordner-Wähler mit „Zugriff auf alle Dateien“. Wie beim SAF-Scan ([FolderScanner]) iterativ mit Tiefenbegrenzung;
 * nicht lesbare Unterordner machen den Scan unvollständig, brechen ihn aber nicht ab.
 * - Symbolischen Links wird nie gefolgt (weder Ordner noch Dateien): keine Schleifen, nichts außerhalb des Ordners.
 * - Gesperrte Ordner ([isBlockedDir], z. B. `Android/data`) werden übersprungen, ohne den Scan unvollständig zu machen.
 * - Versteckte Dateien werden wie beim SAF-Scan mitgesichert; nur MediaStore-Zwischenstände
 *   ([StoragePathRules.isTransientName]) bleiben außen vor.
 */
object LocalFolderWalker {
    const val MAX_DEPTH = 64

    /** Unterordner eines Verzeichnisses für den Ordner-Wähler. */
    data class DirEntry(val name: String, val path: String)

    /**
     * Scannt [root]. [checkActive] wird je Verzeichnis gerufen (Abbruch durch Werfen, z. B. `ensureActive`).
     * Ist [root] selbst kein echtes Verzeichnis (fehlt, Link), ist das Ergebnis leer und unvollständig.
     */
    fun scan(root: File, isBlockedDir: (String) -> Boolean = { false }, checkActive: () -> Unit = {}): ScanResult {
        val files = ArrayList<ScannedFile>()
        if (attributes(root)?.isDirectory != true) return ScanResult(files, complete = false)
        var complete = true
        val stack = ArrayDeque<Pending>()
        stack.addLast(Pending(root, "", 0))
        while (stack.isNotEmpty()) {
            checkActive()
            val dir = stack.removeLast()
            val names = dir.file.list()
            if (names == null) {
                complete = false
                continue
            }
            for (name in names) {
                if (name.isEmpty() || name == "." || name == "..") continue
                val child = File(dir.file, name)
                val attrs = try {
                    Files.readAttributes(child.toPath(), BasicFileAttributes::class.java, LinkOption.NOFOLLOW_LINKS)
                } catch (_: NoSuchFileException) {
                    continue // zwischen Auflisten und Lesen gelöscht
                } catch (_: IOException) {
                    complete = false
                    continue
                } catch (_: InvalidPathException) {
                    complete = false
                    continue
                } catch (_: SecurityException) {
                    complete = false
                    continue
                }
                val relative = if (dir.relativePath.isEmpty()) name else dir.relativePath + "/" + name
                when {
                    attrs.isSymbolicLink -> Unit // nie folgen
                    attrs.isDirectory -> when {
                        isBlockedDir(child.path) -> Unit
                        dir.depth + 1 > MAX_DEPTH -> complete = false
                        else -> stack.addLast(Pending(child, relative, dir.depth + 1))
                    }
                    attrs.isRegularFile -> if (!StoragePathRules.isTransientName(name)) {
                        files.add(
                            ScannedFile(
                                relativePath = relative,
                                uri = FolderSources.fileUri(child.path),
                                size = attrs.size(),
                                lastModified = attrs.lastModifiedTime().toMillis().coerceAtLeast(0L),
                                mimeType = null, // ergibt sich beim Hochladen aus der Endung (FileMimes.resolve)
                            ),
                        )
                    }
                    else -> Unit // Geräte, Sockets, Pipes
                }
            }
        }
        return ScanResult(files, complete)
    }

    /**
     * Echte Unterordner von [dir] (keine Links, keine versteckten), nach Namen sortiert; null = nicht lesbar.
     */
    fun listDirectories(dir: File): List<DirEntry>? {
        if (attributes(dir)?.isDirectory != true) return null
        val names = dir.list() ?: return null
        return names
            .filter { it.isNotEmpty() && !StoragePathRules.isHiddenName(it) }
            .mapNotNull { name ->
                val child = File(dir, name)
                if (attributes(child)?.isDirectory == true) DirEntry(name, child.path) else null
            }
            .sortedWith(compareBy(String.CASE_INSENSITIVE_ORDER) { it.name })
    }

    /** Ist [path] ein echtes Verzeichnis (kein symbolischer Link)? */
    fun isRealDirectory(path: File): Boolean = attributes(path)?.isDirectory == true

    /** Ist [path] eine echte Datei (kein symbolischer Link)? */
    fun isRealFile(path: File): Boolean = attributes(path)?.isRegularFile == true

    /** Attribute ohne Links zu folgen (ein Link meldet weder isDirectory noch isRegularFile); null = nicht lesbar. */
    private fun attributes(file: File): BasicFileAttributes? = try {
        Files.readAttributes(file.toPath(), BasicFileAttributes::class.java, LinkOption.NOFOLLOW_LINKS)
    } catch (_: IOException) {
        null
    } catch (_: InvalidPathException) {
        null
    } catch (_: SecurityException) {
        null
    }

    private class Pending(val file: File, val relativePath: String, val depth: Int)
}
