package com.lumamedien.polder.data.files

import javax.inject.Inject
import javax.inject.Singleton

/**
 * Übergabe der Dateiliste an die Einzelansicht („Dateien“): die Liste ist schon geladen, die Ansicht startet ohne
 * erneute Abfrage. Nur im Speicher und nur der jeweils letzte Aufruf; fehlt der Eintrag (z. B. nach einem Neustart
 * des Prozesses), lädt die Einzelansicht den Ordner selbst.
 */
@Singleton
class FileViewerContext @Inject constructor() {
    private var startId: String? = null
    private var items: List<FileItem> = emptyList()

    @Synchronized
    fun put(startId: String, items: List<FileItem>) {
        this.startId = startId
        this.items = items
    }

    /** Liste für [startId] (enthält sie das Element nicht, null). */
    @Synchronized
    fun take(startId: String): List<FileItem>? =
        if (this.startId == startId && items.any { it.id == startId }) items else null
}
