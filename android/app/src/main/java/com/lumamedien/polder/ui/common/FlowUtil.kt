package com.lumamedien.polder.ui.common

import kotlinx.coroutines.delay
import kotlinx.coroutines.flow.Flow
import kotlinx.coroutines.flow.transform

/**
 * Begrenzt die Taktung: der erste Wert kommt sofort, danach höchstens einer je [intervalMs].
 * Anders als `conflate()` bremst das auch die Quelle: Room-Flows führen ihre Abfrage erst wieder aus,
 * wenn der Verbraucher weiterläuft – bei Schreibstürmen (Sicherung) spart das die teuren COUNT-Abfragen.
 */
fun <T> Flow<T>.rateLimit(intervalMs: Long): Flow<T> = transform { value ->
    emit(value)
    delay(intervalMs)
}
