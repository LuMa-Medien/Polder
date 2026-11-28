package com.lumamedien.polder.data.folders

import com.lumamedien.polder.data.backup.TransferRate
import kotlinx.coroutines.flow.MutableStateFlow
import kotlinx.coroutines.flow.StateFlow
import kotlinx.coroutines.flow.asStateFlow
import kotlinx.coroutines.flow.update
import javax.inject.Inject
import javax.inject.Singleton

enum class FolderBackupPhase { IDLE, SCANNING, HASHING, UPLOADING }

/** Live-Fortschritt der Ordnersicherung (Karte „Ordner“ auf der Sicherungsstatus-Seite und Benachrichtigung). */
data class FolderBackupProgress(
    val running: Boolean = false,
    val phase: FolderBackupPhase = FolderBackupPhase.IDLE,
    /** Name des Ordners, der gerade bearbeitet wird. */
    val folderName: String? = null,
    /** Dateien, die in diesem Lauf hochgeladen werden sollten (wächst, falls neue hinzukommen). */
    val total: Int = 0,
    val done: Int = 0,
    val failed: Int = 0,
    val currentName: String? = null,
    val currentBytes: Long = 0,
    val currentSize: Long = 0,
    val bytesPerSecond: Long = 0,
    val lastRunAt: Long? = null,
    val lastError: String? = null,
) {
    val remaining: Int get() = (total - done - failed).coerceAtLeast(0)
}

/** Fortschritt der Ordnersicherung, gedrosselt veröffentlicht (höchstens ≈ 4-mal je Sekunde, wie bei den Fotos). */
@Singleton
class FolderBackupProgressTracker internal constructor(private val clock: () -> Long) {

    @Inject
    constructor() : this(System::currentTimeMillis)

    private val _state = MutableStateFlow(FolderBackupProgress())
    val state: StateFlow<FolderBackupProgress> = _state.asStateFlow()

    private val lock = Any()
    private var unpublished = 0L
    private var lastPublish = 0L
    private val rate = TransferRate()

    private fun resetCounter() = synchronized(lock) {
        unpublished = 0L
        lastPublish = clock()
        rate.reset(lastPublish)
    }

    fun start() {
        resetCounter()
        _state.update {
            it.copy(
                running = true, phase = FolderBackupPhase.SCANNING, folderName = null, total = 0, done = 0, failed = 0,
                currentName = null, currentBytes = 0, currentSize = 0, bytesPerSecond = 0, lastError = null,
            )
        }
    }

    fun phase(phase: FolderBackupPhase, folderName: String? = null) {
        flush()
        _state.update { it.copy(phase = phase, folderName = folderName ?: it.folderName) }
    }

    fun addTotal(count: Int) = _state.update { it.copy(total = it.total + count) }

    fun current(name: String?, size: Long) {
        resetCounter()
        _state.update { it.copy(currentName = name, currentBytes = 0, currentSize = size, bytesPerSecond = 0) }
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
        synchronized(lock) { unpublished = 0L }
        _state.update { it.copy(currentBytes = value) }
    }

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

    fun finish(error: String?) {
        resetCounter()
        _state.update {
            it.copy(
                running = false, phase = FolderBackupPhase.IDLE, folderName = null, currentName = null, currentBytes = 0,
                currentSize = 0, bytesPerSecond = 0, lastRunAt = System.currentTimeMillis(), lastError = error,
            )
        }
    }

    companion object {
        /** Höchstens ≈ 4 Aktualisierungen je Sekunde. */
        const val PUBLISH_MS = 250L
    }
}
