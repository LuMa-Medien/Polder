package com.lumamedien.polder.data.share

import android.content.Intent
import com.lumamedien.polder.data.model.GalleryItem
import kotlinx.coroutines.flow.MutableStateFlow
import kotlinx.coroutines.flow.StateFlow
import javax.inject.Inject
import javax.inject.Singleton

/**
 * Fortschritt beim Laden von Originalen zum Teilen: Datei [index] von [total] (1-basiert),
 * [bytesDone] von [bytesTotal] Bytes der aktuellen Datei ([bytesTotal] = 0: unbekannt).
 */
data class ShareProgress(val index: Int, val total: Int, val bytesDone: Long, val bytesTotal: Long)

/** Standard für Implementierungen ohne Fortschrittsanzeige. */
internal val IdleShareProgress: StateFlow<ShareProgress?> = MutableStateFlow<ShareProgress?>(null)

/**
 * Teilen-Hook. Die Implementierung ([FileProviderShareLauncher]: lokale URI direkt, sonst Original nach
 * cacheDir/share/ laden) ist in ShareModule (core/di/AppModules.kt) gebunden.
 *
 * Ablauf für die UI: [checkShare] (Vorabprüfung: zu viele / zu wenig Platz / Rückfrage) → [prepareShare]
 * (lädt bei Bedarf, liefert [ShareResult]) → Intent starten. Fortschritt: [progress]; Abbrechen: [cancel] oder
 * Abbruch der aufrufenden Coroutine.
 */
interface ShareLauncher {
    /** Ist Teilen verfügbar? (No-op: false → UI blendet „Teilen“ aus bzw. zeigt Hinweis.) */
    val isAvailable: Boolean

    /** Fortschritt eines laufenden Downloads (null = nichts aktiv). */
    val progress: StateFlow<ShareProgress?> get() = IdleShareProgress

    /** Prüft vorab, ohne etwas zu laden: Obergrenze, freier Platz, Größe der Downloads, Rückfrage nötig? */
    suspend fun checkShare(items: List<GalleryItem>): ShareCheck = ShareCheck.Ok(0, 0L)

    /**
     * Bereitet die Dateien vor (ggf. Download) und liefert [ShareResult.Ready] mit fertigem Chooser-Intent
     * (ACTION_SEND/ACTION_SEND_MULTIPLE), [ShareResult.Cancelled] oder [ShareResult.Failed] mit Grund.
     * Wirft nur, wenn die aufrufende Coroutine selbst abgebrochen wurde.
     */
    suspend fun prepareShare(items: List<GalleryItem>): ShareResult = ShareResult.Failed(ShareFailure.NOTHING_TO_SHARE)

    /** Bricht ein laufendes [prepareShare] ab (es liefert dann [ShareResult.Cancelled]). Teilreste werden gelöscht. */
    fun cancel() {}

    /** Kurzform für Aufrufer ohne Fehlergrund: der Intent oder null bei Fehler/Abbruch. */
    suspend fun createShareIntent(items: List<GalleryItem>): Intent? =
        (prepareShare(items) as? ShareResult.Ready)?.intent
}

/** Variante ohne Funktion (nicht mehr gebunden; für Tests/Vorschauen). */
@Singleton
class NoOpShareLauncher @Inject constructor() : ShareLauncher {
    override val isAvailable: Boolean = false
}
