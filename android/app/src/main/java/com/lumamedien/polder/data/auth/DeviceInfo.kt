package com.lumamedien.polder.data.auth

import android.content.Context
import android.os.Build
import android.provider.Settings
import com.lumamedien.polder.BuildConfig
import java.util.UUID

/** Geräteangaben für Anmeldung und Herkunft. */
object DeviceInfo {
    /** Vom Nutzer vergebener Gerätename (z. B. „Galaxy S24 von Max“), sonst Modell. */
    fun deviceName(context: Context): String {
        val name = try {
            Settings.Global.getString(context.contentResolver, Settings.Global.DEVICE_NAME)
        } catch (_: Exception) {
            null
        }
        return name?.takeIf { it.isNotBlank() } ?: Build.MODEL
    }

    fun deviceModel(): String = Build.MODEL

    fun appVersion(): String = BuildConfig.VERSION_NAME

    /**
     * Zufällige, dauerhafte ID dieser App-Installation (bleibt beim Abmelden erhalten, nicht im Backup/Gerätewechsel).
     * Der Server ersetzt damit beim erneuten Anmelden die alte Sitzung desselben Geräts, statt eine weitere anzulegen.
     */
    @Synchronized
    fun installationId(context: Context): String {
        val prefs = context.getSharedPreferences(PREFS, Context.MODE_PRIVATE)
        prefs.getString(KEY_INSTALLATION_ID, null)?.let { return it }
        val id = UUID.randomUUID().toString()
        prefs.edit().putString(KEY_INSTALLATION_ID, id).commit()
        return id
    }

    private const val PREFS = "polder_installation"
    private const val KEY_INSTALLATION_ID = "installation_id"
}
