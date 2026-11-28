package com.lumamedien.polder.data.backup

import com.lumamedien.polder.data.preview.coil.ThumbRequest
import kotlinx.coroutines.flow.MutableStateFlow
import kotlinx.coroutines.flow.StateFlow
import kotlinx.coroutines.flow.asStateFlow
import kotlinx.coroutines.flow.update
import javax.inject.Inject
import javax.inject.Singleton

enum class BackupPhase { IDLE, SCANNING, HASHING, CHECKING, UPLOADING, PREVIEWS }

/** Live-Fortschritt der laufenden Sicherung (Sicherungsstatus-Screen und Benachrichtigung). */
data class BackupProgress(
    val running: Boolean = false,
    val phase: BackupPhase = BackupPhase.IDLE,
    /** Offene Dateien zu Beginn des Laufs (wächst, falls neue hinzukommen). */
    val total: Int = 0,
    val done: Int = 0,
    val failed: Int = 0,
    /** Davon übersprungen (gleiche Datei im Cloud-Papierkorb). */
    val skipped: Int = 0,
    val currentName: String? = null,
    /** Bytes der aktuellen Datei (gehasht bzw. hochgeladen), höchstens ≈ 4-mal je Sekunde aktualisiert. */
    val currentBytes: Long = 0,
    val currentSize: Long = 0,
    /** Vorschau der aktuellen Datei (lokales Vorschaubild). */
    val currentThumb: ThumbRequest? = null,
    /** Geglättete Übertragungsrate der aktuellen Datei (Bytes/s); 0 = unbekannt. */
    val bytesPerSecond: Long = 0,
    /** Videos wurden übersprungen (nicht am Laden). */
    val videosDeferred: Boolean = false,
    val lastRunAt: Long? = null,
    val lastError: String? = null,
) {
    /** Noch offene Dateien in diesem Lauf. */
    val remaining: Int get() = (total - done - failed).coerceAtLeast(0)
}

/**
 * Geglättete Übertragungsrate (exponentieller gleitender Mittelwert über die veröffentlichten Abschnitte).
 * Rein und unit-getestet.
 */
class TransferRate(private val alpha: Double = 0.3) {
    private var lastAt = -1L
    private var value = 0.0

    fun reset(now: Long) {
        lastAt = now
        value = 0.0
    }

    /** [bytes] seit dem letzten Aufruf, Zeitpunkt [now] (ms) → aktuelle Rate (Bytes/s). */
    fun add(bytes: Long, now: Long): Long {
        if (lastAt < 0) {
            lastAt = now
            return value.toLong()
        }
        val dt = now - lastAt
        if (dt <= 0) return value.toLong()
        lastAt = now
        val instant = bytes * 1000.0 / dt
        value = if (value <= 0.0) instant else value + alpha * (instant - value)
        return value.toLong()
    }
}

@Singleton
class BackupProgressTracker internal constructor(private val clock: () -> Long) {

    @Inject
    constructor() : this(System::currentTimeMillis)

    private val _state = MutableStateFlow(BackupProgress())
    val state: StateFlow<BackupProgress> = _state.asStateFlow()

    // Byte-Zähler der aktuellen Datei: kommt je geschriebenem Block aus dem Upload-Thread, wird gesammelt und
    // höchstens alle PUBLISH_MS veröffentlicht (sonst würde jede Änderung die Oberfläche neu zeichnen)
    private val lock = Any()
    private var unpublished = 0L
    private var lastPublish = 0L
    private val rate = TransferRate()

    private fun resetCounter() = synchronized(lock) {
        unpublished = 0L
        lastPublish = clock()
        rate.reset(lastPublish)
    }

    fun start(total: Int, videosDeferred: Boolean) {
        resetCounter()
        _state.update {
            it.copy(running = true, phase = BackupPhase.SCANNING, total = total, done = 0, failed = 0, skipped = 0, currentName = null,
                currentBytes = 0, currentSize = 0, currentThumb = null, bytesPerSecond = 0, videosDeferred = videosDeferred, lastError = null)
        }
    }

    fun phase(phase: BackupPhase) {
        flush()
        _state.update { it.copy(phase = phase) }
    }

    fun total(total: Int) = _state.update { it.copy(total = maxOf(total, it.done + it.failed)) }

    fun current(name: String?, size: Long, thumb: ThumbRequest? = null) {
        resetCounter()
        _state.update { it.copy(currentName = name, currentBytes = 0, currentSize = size, currentThumb = thumb, bytesPerSecond = 0) }
    }

    /** [delta] weitere Bytes der aktuellen Datei (gedrosselt veröffentlicht). */
    fun bytes(delta: Long) {
        val publish: Long
        val speed: Long
        synchronized(lock) {
            unpublished += delta
            val now = clock()
            if (now - lastPublish < PUBLISH_MS) return
            publish = unpublished
            unpublished = 0L
            lastPublish = now
            speed = rate.add(publish, now)
        }
        _state.update { it.copy(currentBytes = it.currentBytes + publish, bytesPerSecond = speed) }
    }

    /** Absoluter Stand der aktuellen Datei (z. B. Fortsetzung ab Server-Offset). */
    fun setBytes(value: Long) {
        synchronized(lock) {
            unpublished = 0L
        }
        _state.update { it.copy(currentBytes = value) }
    }

    /** Gesammelte, noch nicht veröffentlichte Bytes sofort übernehmen. */
    private fun flush() {
        val publish = synchronized(lock) {
            val p = unpublished
            unpublished = 0L
            p
        }
        if (publish > 0) _state.update { it.copy(currentBytes = it.currentBytes + publish) }
    }

    fun fileDone() {
        flush()
        _state.update { it.copy(done = it.done + 1) }
    }

    fun fileFailed() {
        flush()
        _state.update { it.copy(failed = it.failed + 1) }
    }

    /** Nicht hochgeladen, weil die gleiche Datei in der Cloud im Papierkorb liegt (zählt als erledigt). */
    fun fileSkipped() = _state.update { it.copy(done = it.done + 1, skipped = it.skipped + 1) }

    fun finish(error: String?) {
        resetCounter()
        _state.update {
            it.copy(running = false, phase = BackupPhase.IDLE, currentName = null, currentBytes = 0, currentSize = 0, currentThumb = null,
                bytesPerSecond = 0, lastRunAt = System.currentTimeMillis(), lastError = error)
        }
    }

    companion object {
        /** Höchstens ≈ 4 Aktualisierungen je Sekunde. */
        const val PUBLISH_MS = 250L
    }
}
