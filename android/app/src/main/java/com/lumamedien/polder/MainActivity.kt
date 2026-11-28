package com.lumamedien.polder

import android.app.PendingIntent
import android.content.Context
import android.content.Intent
import android.graphics.Color
import android.os.Bundle
import androidx.activity.SystemBarStyle
import androidx.activity.compose.setContent
import androidx.activity.enableEdgeToEdge
import androidx.appcompat.app.AppCompatActivity
import androidx.compose.runtime.mutableStateOf
import com.lumamedien.polder.data.freeup.FreeUpManager
import com.lumamedien.polder.ui.navigation.PolderRoot
import com.lumamedien.polder.ui.theme.PolderTheme
import dagger.hilt.android.AndroidEntryPoint
import javax.inject.Inject

@AndroidEntryPoint
class MainActivity : AppCompatActivity() {
    @Inject
    lateinit var freeUp: FreeUpManager

    /** Antippen der Sicherungs-/Wiederherstellungs-Benachrichtigung: Sicherungsseite öffnen (einmalig). */
    private val openBackupStatus = mutableStateOf(false)

    override fun onCreate(savedInstanceState: Bundle?) {
        // Edge-to-edge mit transparenten Systemleisten; Symbolfarbe folgt Hell/Dunkel des Systems
        enableEdgeToEdge(
            statusBarStyle = SystemBarStyle.auto(Color.TRANSPARENT, Color.TRANSPARENT),
            navigationBarStyle = SystemBarStyle.auto(Color.TRANSPARENT, Color.TRANSPARENT),
        )
        super.onCreate(savedInstanceState)
        // Nach Drehen/Neuaufbau nicht erneut navigieren: nur beim ersten Start auswerten
        if (savedInstanceState == null) handleIntent(intent)
        setContent {
            PolderTheme {
                PolderRoot(
                    openBackupStatus = openBackupStatus.value,
                    onOpenBackupStatusHandled = { openBackupStatus.value = false },
                )
            }
        }
    }

    override fun onNewIntent(intent: Intent) {
        super.onNewIntent(intent)
        handleIntent(intent)
    }

    private fun handleIntent(intent: Intent?) {
        if (intent?.action == ACTION_FREE_UP) {
            // „Speicher freigeben“-Benachrichtigung: Anfrage startet, sobald der Hauptbereich sichtbar ist
            freeUp.requestNow()
            setIntent(Intent(intent).setAction(Intent.ACTION_MAIN))
        }
        if (intent?.action == ACTION_OPEN_BACKUP_STATUS) {
            openBackupStatus.value = true
            // Verbrauchen, damit ein späterer Neuaufbau nicht erneut navigiert
            setIntent(Intent(intent).setAction(Intent.ACTION_MAIN))
        }
    }

    companion object {
        const val ACTION_OPEN_BACKUP_STATUS = "com.lumamedien.polder.action.OPEN_BACKUP_STATUS"
        const val ACTION_FREE_UP = "com.lumamedien.polder.action.FREE_UP"
        const val ACTION_MANAGE_MEDIA_REQUIRED = "com.lumamedien.polder.action.MANAGE_MEDIA_REQUIRED"

        /** ContentIntent der „Speicher freigeben“-Benachrichtigung: App öffnen und die Löschanfrage starten. */
        fun freeUpPendingIntent(context: Context): PendingIntent {
            val intent = Intent(context, MainActivity::class.java)
                .setAction(ACTION_FREE_UP)
                .addFlags(Intent.FLAG_ACTIVITY_NEW_TASK or Intent.FLAG_ACTIVITY_SINGLE_TOP or Intent.FLAG_ACTIVITY_CLEAR_TOP)
            return PendingIntent.getActivity(
                context,
                REQUEST_FREE_UP,
                intent,
                PendingIntent.FLAG_IMMUTABLE or PendingIntent.FLAG_UPDATE_CURRENT,
            )
        }

        private const val REQUEST_FREE_UP = 1002

        /** ContentIntent für Sicherungs- und Wiederherstellungs-Benachrichtigungen: öffnet die Sicherungsseite. */
        fun backupStatusPendingIntent(context: Context): PendingIntent {
            val intent = Intent(context, MainActivity::class.java)
                .setAction(ACTION_OPEN_BACKUP_STATUS)
                // Vorhandene Instanz wiederverwenden (onNewIntent) statt eine zweite zu starten
                .addFlags(Intent.FLAG_ACTIVITY_NEW_TASK or Intent.FLAG_ACTIVITY_SINGLE_TOP or Intent.FLAG_ACTIVITY_CLEAR_TOP)
            return PendingIntent.getActivity(
                context,
                REQUEST_BACKUP_STATUS,
                intent,
                PendingIntent.FLAG_IMMUTABLE or PendingIntent.FLAG_UPDATE_CURRENT,
            )
        }

        private const val REQUEST_BACKUP_STATUS = 1001

        /**
         * ContentIntent des Hinweises „Medien verwalten“ fehlt: öffnet die App; dort zeigt der blockierende Bildschirm
         * den Weg zur Berechtigung. Eigene Aktion ohne Wirkung in [handleIntent] (kein Navigationsziel).
         */
        fun manageMediaPendingIntent(context: Context): PendingIntent {
            val intent = Intent(context, MainActivity::class.java)
                .setAction(ACTION_MANAGE_MEDIA_REQUIRED)
                .addFlags(Intent.FLAG_ACTIVITY_NEW_TASK or Intent.FLAG_ACTIVITY_SINGLE_TOP or Intent.FLAG_ACTIVITY_CLEAR_TOP)
            return PendingIntent.getActivity(
                context,
                REQUEST_MANAGE_MEDIA,
                intent,
                PendingIntent.FLAG_IMMUTABLE or PendingIntent.FLAG_UPDATE_CURRENT,
            )
        }

        private const val REQUEST_MANAGE_MEDIA = 1003
    }
}
