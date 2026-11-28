package com.lumamedien.polder.data.transfer

/**
 * Gleitender Mittelwert der Übertragungsgeschwindigkeit: Messpunkte (Zeit, Bytes gesamt) der letzten [windowMs]
 * Millisekunden; die Geschwindigkeit ist der Zuwachs zwischen ältestem und neuestem Punkt im Fenster.
 * Android-frei (Zeit wird übergeben), nicht threadsicher – der Aufrufer synchronisiert.
 */
class SpeedMeter(private val windowMs: Long = DEFAULT_WINDOW_MS) {
    private val times = ArrayDeque<Long>()
    private val totals = ArrayDeque<Long>()

    /** Neuer Messpunkt: [totalBytes] = bis jetzt insgesamt übertragen. */
    fun add(nowMs: Long, totalBytes: Long) {
        // Zähler zurückgesetzt (neuer Download): Messung neu beginnen
        if (totals.isNotEmpty() && totalBytes < totals.last()) clear()
        times.addLast(nowMs)
        totals.addLast(totalBytes)
        trim(nowMs)
    }

    /** Bytes pro Sekunde über das Fenster; 0, solange weniger als zwei Punkte oder keine Zeit vergangen ist. */
    fun bytesPerSecond(nowMs: Long): Long {
        trim(nowMs)
        if (times.size < 2) return 0L
        val dt = times.last() - times.first()
        if (dt <= 0L) return 0L
        val db = totals.last() - totals.first()
        return if (db <= 0L) 0L else db * 1000L / dt
    }

    fun clear() {
        times.clear()
        totals.clear()
    }

    private fun trim(nowMs: Long) {
        // Steht die Übertragung (neuester Punkt älter als das Fenster), ist die Rate 0
        if (times.isNotEmpty() && nowMs - times.last() > windowMs) {
            clear()
            return
        }
        // Punkte außerhalb des Fensters verwerfen, mindestens zwei bleiben (sonst gäbe es bei spärlichen Meldungen keine Rate)
        while (times.size > 2 && nowMs - times.first() > windowMs) {
            times.removeFirst()
            totals.removeFirst()
        }
    }

    companion object {
        const val DEFAULT_WINDOW_MS = 3_000L
    }
}

/** Stand einer Übertragung. [total] <= 0 = Größe unbekannt. */
data class TransferSnapshot(
    val done: Long = 0L,
    val total: Long = 0L,
    val bytesPerSecond: Long = 0L,
    val active: Boolean = false,
) {
    /** Anteil 0..1 oder null, wenn die Größe unbekannt ist. */
    val fraction: Float? get() = if (total > 0L) (done.toFloat() / total).coerceIn(0f, 1f) else null

    /** Ganze Prozent oder null, wenn die Größe unbekannt ist. */
    val percent: Int? get() = fraction?.let { (it * 100f).toInt() }

    companion object {
        val IDLE = TransferSnapshot()
    }
}

/** Auswertung von HTTP-Kopfzeilen. */
object ContentRange {
    /** Gesamtgröße aus `Content-Range: bytes 0-99/12345` (null bei „*“ oder ungültig). */
    fun total(header: String?): Long? {
        if (header == null) return null
        val slash = header.lastIndexOf('/')
        if (slash < 0) return null
        return header.substring(slash + 1).trim().toLongOrNull()?.takeIf { it > 0L }
    }
}

/**
 * Welche Anfragen für die Ladeanzeige gezählt werden: Original und große Vorschau eines Mediums, Inhalt und große
 * Vorschau einer Datei (Einzelansicht im Bereich „Dateien“).
 */
object TrackedUrls {
    fun isTracked(host: String?, apiHost: String?, encodedPath: String): Boolean {
        if (host == null || apiHost == null || host != apiHost) return false
        val media = (encodedPath.contains("/media/") && encodedPath.endsWith("/original")) || encodedPath.endsWith("/previews/large")
        val file = encodedPath.contains("/files/nodes/") && (encodedPath.endsWith("/content") || encodedPath.endsWith("/preview/large"))
        return media || file
    }
}

/**
 * Anteil des Anfangspuffers bei Videos: wie viel der für den Abspielstart nötigen Pufferzeit ([targetMs]) schon
 * geladen ist. Ist weniger Video übrig als nötig ([remainingMs] > 0, z. B. sehr kurze Clips), zählt der Rest.
 */
object InitialBuffer {
    fun fraction(bufferedAheadMs: Long, targetMs: Long, remainingMs: Long = 0L): Float {
        val need = if (remainingMs in 1 until targetMs) remainingMs else targetMs
        if (need <= 0L) return 1f
        return (bufferedAheadMs.coerceAtLeast(0L).toFloat() / need).coerceIn(0f, 1f)
    }
}
