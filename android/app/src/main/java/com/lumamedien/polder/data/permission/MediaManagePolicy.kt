package com.lumamedien.polder.data.permission

/**
 * Reine Entscheidungslogik zur Berechtigung „Medien verwalten“ (MANAGE_MEDIA, ab Android 12 / API 31).
 * Vorgabe: Ohne sie ist die App unter Android 12+ nicht nutzbar. Android-frei, damit JVM-Tests genügen.
 */
object MediaManageGate {
    /** Erste Android-Version (S = 12, API 31) mit der Berechtigung. */
    const val MIN_SDK = 31

    /** Gibt es die Berechtigung auf dieser Android-Version überhaupt? Davor gibt es keine Sperre. */
    fun applies(sdkInt: Int): Boolean = sdkInt >= MIN_SDK

    /** Ist die Voraussetzung erfüllt (nicht nötig oder erteilt)? */
    fun satisfied(sdkInt: Int, granted: Boolean): Boolean = !applies(sdkInt) || granted

    /** Sperrt der blockierende Bildschirm die App? Nur angemeldet, ab Android 12 und ohne erteilte Berechtigung. */
    fun blocks(signedIn: Boolean, sdkInt: Int, granted: Boolean): Boolean = signedIn && !satisfied(sdkInt, granted)
}

/** Drosselung der Hinweis-Benachrichtigung „Polder braucht die Berechtigung“: höchstens einmal pro Tag. */
object MediaManageReminderPolicy {
    const val INTERVAL_MS = 24L * 60 * 60 * 1000

    /**
     * Darf jetzt (wieder) benachrichtigt werden? [lastAt] = Zeitpunkt der letzten Benachrichtigung (ms, 0 = nie).
     * Steht die Uhr vor dem letzten Zeitpunkt (Uhr zurückgestellt), gilt der Hinweis als fällig.
     */
    fun due(lastAt: Long, now: Long): Boolean = lastAt <= 0L || now < lastAt || now - lastAt >= INTERVAL_MS
}
