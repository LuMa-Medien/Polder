package com.lumamedien.polder.util

import kotlinx.coroutines.CancellationException
import kotlinx.coroutines.CoroutineStart
import kotlinx.coroutines.DelicateCoroutinesApi
import kotlinx.coroutines.Dispatchers
import kotlinx.coroutines.awaitCancellation
import kotlinx.coroutines.coroutineScope
import kotlinx.coroutines.ensureActive
import kotlinx.coroutines.launch
import java.io.IOException
import kotlin.coroutines.coroutineContext

/**
 * Führt eine BLOCKIERENDE Lese-Operation auf diesem Objekt (z. B. einem OkHttp-ResponseBody) so aus, dass sie bei
 * Abbruch der Coroutine sofort endet: Ein Wächter-Coroutine schließt das Objekt, sobald der Aufrufer abgebrochen wird;
 * das blockierte Lesen bricht dann mit einer [IOException] ab, die hier in eine [CancellationException] übersetzt wird.
 * Ohne diesen Wächter würde ein hängendes `read()` bis zum Netz-Timeout weiterlaufen. Das Objekt wird am Ende
 * (auch bei Erfolg und Fehlern) geschlossen.
 */
@OptIn(DelicateCoroutinesApi::class)
suspend fun <T> AutoCloseable.runCancellable(block: () -> T): T {
    val self = this
    return coroutineScope {
        // ATOMIC: Der Wächter läuft auch dann an, wenn schon vor seinem Start abgebrochen wurde (sonst bliebe das
        // blockierte Lesen bis zum Netz-Timeout hängen).
        val watcher = launch(Dispatchers.IO, start = CoroutineStart.ATOMIC) {
            try {
                awaitCancellation()
            } finally {
                closeQuietly(self)
            }
        }
        try {
            block()
        } catch (e: IOException) {
            // Wurde das Lesen durch den Abbruch beendet, ist das ein Abbruch und kein Netzfehler.
            coroutineContext.ensureActive()
            throw e
        } finally {
            watcher.cancel()
            closeQuietly(self)
        }
    }
}

private fun closeQuietly(c: AutoCloseable) {
    try {
        c.close()
    } catch (_: Exception) {
        // schon geschlossen o. Ä.
    }
}
