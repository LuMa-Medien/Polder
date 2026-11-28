package com.lumamedien.polder.ui.start

import android.Manifest
import android.content.Context
import android.content.Intent
import android.content.pm.PackageManager
import android.net.Uri
import android.os.Build
import android.provider.Settings

private fun Context.granted(permission: String): Boolean = checkSelfPermission(permission) == PackageManager.PERMISSION_GRANTED

/** Ohne „Standort in Medien“ entfernt Android die GPS-Daten aus den gelesenen Dateien. */
fun mediaLocationMissing(context: Context): Boolean = !context.granted(Manifest.permission.ACCESS_MEDIA_LOCATION)

/** Ab Android 13 ohne Berechtigung erscheinen keine Benachrichtigungen (Sicherungsfortschritt). */
fun notificationsMissing(context: Context): Boolean =
    Build.VERSION.SDK_INT >= Build.VERSION_CODES.TIRAMISU && !context.granted(Manifest.permission.POST_NOTIFICATIONS)

/** Sonderzugriff „Medienverwaltung“ (Android 12+): Löschen/Verschieben in den Papierkorb ohne Rückfrage. */
fun manageMediaIntent(context: Context): Intent? =
    if (Build.VERSION.SDK_INT >= Build.VERSION_CODES.S) {
        Intent(Settings.ACTION_REQUEST_MANAGE_MEDIA, Uri.parse("package:" + context.packageName))
    } else {
        null
    }

/** App-Einstellungen (zum dauerhaft abgelehnten Zugriff). */
fun appSettingsIntent(context: Context): Intent =
    Intent(Settings.ACTION_APPLICATION_DETAILS_SETTINGS, Uri.fromParts("package", context.packageName, null))
