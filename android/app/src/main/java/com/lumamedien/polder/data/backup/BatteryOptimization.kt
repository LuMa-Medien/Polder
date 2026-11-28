package com.lumamedien.polder.data.backup

import android.content.Context
import android.content.Intent
import android.net.Uri
import android.os.Build
import android.os.PowerManager
import android.provider.Settings

/**
 * Akku-Optimierung („Doze“, App-Standby) und Hersteller-Akkuverwaltung (Samsung „Ruhende Apps“).
 * Ist die App ausgenommen, darf die Sicherung auch aus dem Hintergrund als Vordergrund-Dienst laufen und wird
 * nicht nach wenigen Minuten beendet. Verteilung als APK: REQUEST_IGNORE_BATTERY_OPTIMIZATIONS ist erlaubt.
 */
object BatteryOptimization {
    fun isIgnoring(context: Context): Boolean {
        val pm = context.getSystemService(PowerManager::class.java) ?: return false
        return pm.isIgnoringBatteryOptimizations(context.packageName)
    }

    /** Systemdialog „Akku-Optimierung beenden?“ für diese App. */
    fun requestIntent(context: Context): Intent =
        Intent(Settings.ACTION_REQUEST_IGNORE_BATTERY_OPTIMIZATIONS, Uri.parse("package:" + context.packageName))

    /** Rückfall: Liste der Akku-Optimierung. */
    fun settingsIntent(): Intent = Intent(Settings.ACTION_IGNORE_BATTERY_OPTIMIZATION_SETTINGS)

    /** App-Details (dort bei Samsung: Akku → „Nicht eingeschränkt“). */
    fun appDetailsIntent(context: Context): Intent =
        Intent(Settings.ACTION_APPLICATION_DETAILS_SETTINGS, Uri.fromParts("package", context.packageName, null))

    /** Samsung-Geräte haben eine eigene Akkuverwaltung („Ruhende Apps“, „Nicht eingeschränkt“). */
    val isSamsung: Boolean get() = Build.MANUFACTURER.equals("samsung", ignoreCase = true)
}
