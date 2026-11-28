package com.lumamedien.polder.ui.common

import android.content.Context
import android.content.Intent
import android.content.IntentSender
import androidx.annotation.PluralsRes
import androidx.annotation.StringRes
import androidx.compose.runtime.Composable
import androidx.compose.ui.platform.LocalContext
import com.lumamedien.polder.R
import com.lumamedien.polder.data.model.GalleryItem
import com.lumamedien.polder.data.remote.ApiException
import java.io.IOException

/** Text für die UI – Ressource (übersetzbar) oder fertiger Text (z. B. Server-Meldung). */
sealed interface UiText {
    data class Res(@StringRes val id: Int, val args: List<Any> = emptyList()) : UiText
    data class Plain(val text: String) : UiText

    /** Mengentext aus plurals.xml; [count] wählt die Form, [args] sind die Formatargumente (meist die Zahl selbst). */
    data class Quantity(@PluralsRes val id: Int, val count: Int, val args: List<Any> = listOf(count)) : UiText

    fun resolve(context: Context): String = when (this) {
        is Res -> if (args.isEmpty()) context.getString(id) else context.getString(id, *args.toTypedArray())
        is Quantity -> context.resources.getQuantityString(id, count, *args.toTypedArray())
        is Plain -> text
    }
}

@Composable
fun UiText.asString(): String = resolve(LocalContext.current)

/** Fehler → verständlicher Text. */
fun Throwable.toUiText(): UiText = when (this) {
    is ApiException -> when (code) {
        ApiException.STORAGE_UNAVAILABLE -> UiText.Res(R.string.error_storage_unavailable)
        ApiException.INSUFFICIENT_STORAGE -> UiText.Res(R.string.error_insufficient_storage)
        ApiException.RATE_LIMITED -> UiText.Res(R.string.error_rate_limited)
        ApiException.NOT_FOUND -> UiText.Res(R.string.error_not_found)
        else -> if (message.isNotBlank() && !message.startsWith("HTTP ")) UiText.Plain(message) else UiText.Res(R.string.error_server, listOf(httpStatus))
    }
    is IOException -> UiText.Res(R.string.error_network)
    else -> UiText.Res(R.string.error_generic)
}

/** Einmalige Ereignisse an die UI. */
sealed interface UiEvent {
    data class Message(val text: UiText) : UiEvent

    /**
     * System-Dialog (MediaStore-Papierkorb/-Favorit) starten; das Ergebnis an
     * `onSystemRequestResult(resultCode == RESULT_OK)` des ViewModels zurückgeben.
     */
    data class LaunchIntentSender(val sender: IntentSender) : UiEvent

    /** Aktivität starten (z. B. Teilen-Chooser, Einstellungen „Zugriff auf alle Dateien“). */
    data class StartActivity(val intent: Intent) : UiEvent

    /** Einzelansicht eines anderen Elements öffnen (Original anzeigen, RAW-Paar). */
    data class OpenViewer(val key: String) : UiEvent

    /** Bildschirm schließen (z. B. nach Löschen in der Einzelansicht). */
    data object Close : UiEvent
}

/** Mehrfachauswahl (Schlüssel → Element). */
data class SelectionState(val items: Map<String, GalleryItem> = emptyMap()) {
    val active: Boolean get() = items.isNotEmpty()
    val count: Int get() = items.size
    fun contains(key: String): Boolean = items.containsKey(key)

    fun toggle(item: GalleryItem): SelectionState =
        if (items.containsKey(item.key)) SelectionState(items - item.key) else SelectionState(items + (item.key to item))

    fun add(list: List<GalleryItem>): SelectionState = SelectionState(items + list.associateBy { it.key })

    fun remove(list: List<GalleryItem>): SelectionState = SelectionState(items - list.map { it.key }.toSet())

    /** Alle ausgewählten sind Favoriten? (für Umschalten in der Aktionsleiste) */
    val allFavorite: Boolean get() = items.isNotEmpty() && items.values.all { it.isFavorite }
}
