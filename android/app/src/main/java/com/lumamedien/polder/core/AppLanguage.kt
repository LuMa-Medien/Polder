package com.lumamedien.polder.core

import android.content.Context
import android.content.ContextWrapper
import android.content.res.Configuration
import android.os.Build
import androidx.appcompat.app.AppCompatDelegate
import androidx.core.os.LocaleListCompat
import java.util.Locale

/**
 * App-Sprache: System (Standard), Englisch oder Deutsch.
 *
 * Ab Android 13 hält das System die Per-App-Sprache (locales_config.xml); AppCompat reicht sie durch. Davor speichert
 * die App die Wahl selbst (SharedPreferences) und setzt sie über AppCompat für Activities; Application und Dienste
 * bekommen sie über [wrap] (Benachrichtigungen aus Workern).
 */
object AppLanguage {
    const val SYSTEM = ""
    const val ENGLISH = "en"
    const val GERMAN = "de"
    val SUPPORTED = listOf(ENGLISH, GERMAN)

    private const val PREFS = "polder_language"
    private const val KEY_CHOICE = "choice"
    private const val KEY_EXPLICIT = "explicit"

    /** Gewählte Sprache: [SYSTEM], [ENGLISH] oder [GERMAN]. */
    fun choice(context: Context): String {
        if (Build.VERSION.SDK_INT >= Build.VERSION_CODES.TIRAMISU) {
            return normalize(AppCompatDelegate.getApplicationLocales().toLanguageTags())
        }
        return normalize(runCatching { prefs(context).getString(KEY_CHOICE, SYSTEM) }.getOrNull())
    }

    /** Hat die Person die Sprache selbst gewählt (dann gilt ein Server-Vorschlag nicht)? */
    fun isExplicit(context: Context): Boolean =
        runCatching { prefs(context).getBoolean(KEY_EXPLICIT, false) }.getOrDefault(false)

    /** Setzt die Sprache (explizite Wahl in den Einstellungen). */
    fun set(context: Context, choice: String) {
        val normalized = normalize(choice)
        runCatching { prefs(context).edit().putString(KEY_CHOICE, normalized).putBoolean(KEY_EXPLICIT, true).apply() }
        applyToDelegate(normalized)
    }

    /** Beim App-Start: gespeicherte Wahl an AppCompat geben (vor Android 13 nötig, danach ein No-op). */
    fun applyStored(context: Context) {
        if (Build.VERSION.SDK_INT >= Build.VERSION_CODES.TIRAMISU) return
        applyToDelegate(choice(context))
    }

    /** Wirksame Sprache der App („en“ oder „de“; sonst Englisch). */
    fun effective(context: Context): String {
        val c = choice(context)
        if (c != SYSTEM) return c
        return if (context.resources.configuration.locales[0]?.language == GERMAN) GERMAN else ENGLISH
    }

    /** Sprache aus dem Konto-Profil des Servers (Feld optional), nur wenn unterstützt – sonst null. */
    fun fromServer(locale: String?): String? {
        val language = locale?.trim()?.lowercase(Locale.ROOT)?.substringBefore('-')?.substringBefore('_')
        return language?.takeIf { it in SUPPORTED }
    }

    /** Context mit der gewählten Sprache für Application und Dienste (nur nötig vor Android 13). */
    fun wrap(base: Context): Context {
        if (Build.VERSION.SDK_INT >= Build.VERSION_CODES.TIRAMISU) return base
        val tag = normalize(runCatching { prefs(base).getString(KEY_CHOICE, SYSTEM) }.getOrNull())
        if (tag == SYSTEM) return base
        val config = Configuration(base.resources.configuration)
        config.setLocale(Locale.forLanguageTag(tag))
        return ContextWrapper(base.createConfigurationContext(config))
    }

    private fun applyToDelegate(choice: String) {
        AppCompatDelegate.setApplicationLocales(
            if (choice == SYSTEM) LocaleListCompat.getEmptyLocaleList() else LocaleListCompat.forLanguageTags(choice),
        )
    }

    private fun normalize(tag: String?): String {
        val language = tag?.trim()?.lowercase(Locale.ROOT)?.substringBefore(',')?.substringBefore('-')?.substringBefore('_')
        return if (language != null && language in SUPPORTED) language else SYSTEM
    }

    // Vor dem Application-Context kann [base] noch keinen applicationContext haben (attachBaseContext) → direkt nutzen
    private fun prefs(context: Context) = (context.applicationContext ?: context).getSharedPreferences(PREFS, Context.MODE_PRIVATE)
}
