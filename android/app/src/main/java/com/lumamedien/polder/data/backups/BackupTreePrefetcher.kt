package com.lumamedien.polder.data.backups

import kotlinx.coroutines.CancellationException
import kotlinx.coroutines.CoroutineScope
import kotlinx.coroutines.CoroutineStart
import kotlinx.coroutines.Deferred
import kotlinx.coroutines.async

/**
 * Lädt die nächste Ebene des sichtbaren Ordners im Hintergrund vor (höchstens [parallel] Anfragen gleichzeitig) und
 * legt die Antworten in [cache] ab. Laufende Anfragen werden geteilt: Öffnet der Nutzer einen Ordner, der gerade
 * vorausgeladen wird, wartet die Anzeige mit [claim] auf genau diese Anfrage. Fehler im Hintergrund bleiben still
 * (keine Pfade in Logs). Nur aus einem Thread benutzen (Hauptthread des ViewModels).
 */
class BackupTreePrefetcher(
    private val scope: CoroutineScope,
    private val cache: BackupTreeCache,
    private val parallel: Int = BackupTreeCache.PREFETCH_PARALLEL,
    private val fetch: suspend (path: String) -> BackupListing,
) {
    private class Pending(val treeScope: String?, var claimed: Boolean = false) {
        lateinit var deferred: Deferred<List<BackupEntry>?>
    }

    private val queue = ArrayDeque<String>()
    private val running = LinkedHashMap<String, Pending>()
    private var treeScope: String? = null

    /** Anzahl laufender Anfragen (für Tests). */
    val runningCount: Int get() = running.size

    /** Warteschlange durch die Ziele des sichtbaren Ordners ersetzen. */
    fun schedule(forScope: String?, paths: List<String>) {
        if (forScope != treeScope) stop()
        treeScope = forScope
        queue.clear()
        paths.filterTo(queue) { !running.containsKey(it) }
        pump()
    }

    private fun pump() {
        while (running.size < parallel && queue.isNotEmpty()) {
            val path = queue.removeFirst()
            // Bereich gewechselt (gesperrt, anderer Stand): nichts mehr starten
            if (treeScope == null || treeScope != cache.scope) {
                queue.clear()
                return
            }
            if (cache.prefetchTargets(listOf(path)).isEmpty()) continue
            start(path)
        }
    }

    private fun start(path: String) {
        val job = Pending(treeScope)
        running[path] = job
        job.deferred = scope.async(start = CoroutineStart.LAZY) {
            var cancelled = false
            try {
                cache.ingest(job.treeScope, path, fetch(path))
            } catch (e: CancellationException) {
                cancelled = true
                throw e
            } catch (_: Exception) {
                null // still: die Anzeige lädt bei Bedarf selbst
            } finally {
                if (running[path] === job) running.remove(path)
                if (!cancelled) pump()
            }
        }
        job.deferred.start()
    }

    /**
     * Läuft für [path] im Bereich [forScope] gerade eine Anfrage? Dann wird sie bei [cancel] nicht mehr abgebrochen.
     * Ergebnis: sortierter Inhalt oder null (fehlgeschlagen).
     */
    fun claim(path: String, forScope: String?): Deferred<List<BackupEntry>?>? {
        val job = running[path] ?: return null
        if (job.treeScope != forScope) return null
        job.claimed = true
        return job.deferred
    }

    /** Sichtbaren Ordner verlassen: Warteschlange leeren, nicht beanspruchte Anfragen abbrechen. */
    fun cancel() {
        queue.clear()
        val it = running.values.iterator()
        while (it.hasNext()) {
            val job = it.next()
            if (job.claimed) continue
            it.remove()
            job.deferred.cancel()
        }
    }

    /** Alles beenden, auch beanspruchte Anfragen (Sperren, Abmelden, Verlassen des Backup-Bereichs). */
    fun stop() {
        queue.clear()
        treeScope = null
        val jobs = running.values.toList()
        running.clear()
        jobs.forEach { it.deferred.cancel() }
    }
}
