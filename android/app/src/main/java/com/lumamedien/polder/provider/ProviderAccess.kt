package com.lumamedien.polder.provider

import android.content.Context
import android.content.Intent
import android.net.Uri
import dagger.hilt.android.qualifiers.ApplicationContext
import javax.inject.Inject
import javax.inject.Singleton

/**
 * Zugriffsänderungen der Provider (Hilt-Singleton): beim Abmelden werden alle URI-Berechtigungen, die Fremd-Apps
 * auf Dokumente von Polder haben (auch persistierte), widerrufen und die Dateiauswahl benachrichtigt.
 * Wird von der Anmeldeverwaltung bei jedem Wechsel „Token vorhanden / nicht vorhanden“ aufgerufen.
 */
@Singleton
class ProviderAccess @Inject constructor(@ApplicationContext private val context: Context) {

    private fun documentsAuthority(): String = context.packageName + ".documents"

    /** Sitzung beendet (Abmelden, 401, Konto wartend/gesperrt). */
    fun onSessionEnded() {
        revokeGrants()
        notifyAll(documentsAuthority())
    }

    /** Sitzung begonnen (Anmeldung). */
    fun onSessionStarted() {
        notifyAll(documentsAuthority())
    }

    private fun revokeGrants() {
        try {
            val flags = Intent.FLAG_GRANT_READ_URI_PERMISSION or Intent.FLAG_GRANT_WRITE_URI_PERMISSION
            // Ein URI nur mit Authority passt auf alle früher erteilten URIs darunter (Dokumente und Bäume).
            context.revokeUriPermission(Uri.parse("content://" + documentsAuthority()), flags)
        } catch (_: Exception) {
            // Widerruf ist best effort; die Provider selbst verweigern ohne Anmeldung ohnehin den Zugriff
        }
    }

    private fun notifyAll(authority: String) {
        val resolver = context.contentResolver
        try {
            resolver.notifyChange(android.provider.DocumentsContract.buildRootsUri(authority), null)
            resolver.notifyChange(changesUri(authority), null)
        } catch (_: Exception) {
            // keine Benachrichtigung – dann eben beim nächsten Öffnen
        }
    }

    companion object {
        /** Gemeinsamer „Inhalt hat sich geändert“-URI aller Listen-Cursor des DocumentsProviders. */
        fun changesUri(authority: String): Uri = Uri.parse("content://$authority/polder-changes")
    }
}
