package com.lumamedien.polder.ui.oneui

import android.app.Activity
import android.content.Context
import android.content.ContextWrapper
import androidx.annotation.PluralsRes
import androidx.compose.runtime.Composable
import androidx.compose.ui.platform.LocalConfiguration
import androidx.compose.ui.platform.LocalContext
import java.text.NumberFormat
import java.util.Locale

/** Zahl mit Tausendertrenner der App-Sprache („1.234“ / „1,234“). */
fun formatCount(value: Int, locale: Locale = Locale.getDefault()): String = NumberFormat.getIntegerInstance(locale).format(value)

/** Plural-Text aus den Ressourcen (stabil, ohne experimentelle Compose-API). */
@Composable
fun pluralString(@PluralsRes id: Int, count: Int, vararg args: Any): String {
    // Konfiguration lesen, damit bei Sprach-/Größenwechsel neu zusammengesetzt wird
    LocalConfiguration.current
    return LocalContext.current.resources.getQuantityString(id, count, *args)
}

/** Activity hinter einem (evtl. mehrfach umhüllten) Context. */
fun Context.findActivity(): Activity? {
    var current: Context? = this
    while (current is ContextWrapper) {
        if (current is Activity) return current
        current = current.baseContext
    }
    return null
}
