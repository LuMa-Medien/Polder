package com.lumamedien.polder.provider

import java.io.FileNotFoundException

/**
 * Fehlerabbildung an der Provider-Grenze (rein, unit-getestet).
 *
 * Binder kann nur wenige Ausnahmetypen an den Aufrufer weitergeben; jede andere Ausnahme (z. B. [java.io.IOException]
 * oder ApiException als Kotlin-Wurf ohne throws-Angabe) beendet den PROZESS der App. Deshalb wird alles
 * Unbekannte vor dem Verlassen des Providers umgewandelt.
 */
object ProviderErrors {

    /** Wird von ContentProvider/Binder unverändert zum Aufrufer transportiert. */
    fun isPassable(e: Throwable): Boolean =
        e is FileNotFoundException || e is SecurityException || e is IllegalArgumentException ||
            e is IllegalStateException || e is UnsupportedOperationException || e is NullPointerException ||
            e.javaClass.name == "android.os.OperationCanceledException"

    /** Für query*-Methoden: Unbekanntes wird zu [IllegalStateException]. */
    fun sanitize(e: Throwable): Exception = when {
        isPassable(e) -> e as? Exception ?: IllegalStateException(describe(e), e)
        else -> IllegalStateException(describe(e), e)
    }

    /** Für open*-Methoden: Unbekanntes wird zu [FileNotFoundException] (der übliche „geht nicht“-Fehler). */
    fun sanitizeForFile(e: Throwable): Exception = when {
        isPassable(e) -> e as? Exception ?: FileNotFoundException(describe(e))
        else -> FileNotFoundException(describe(e))
    }

    private fun describe(e: Throwable): String = e.javaClass.simpleName + (e.message?.let { ": $it" } ?: "")
}
