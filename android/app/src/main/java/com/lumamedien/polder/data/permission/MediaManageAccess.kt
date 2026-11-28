package com.lumamedien.polder.data.permission

import android.Manifest
import android.annotation.SuppressLint
import android.app.NotificationManager
import android.content.Context
import android.content.pm.PackageManager
import android.os.Build
import android.provider.MediaStore
import androidx.core.app.NotificationCompat
import androidx.core.app.NotificationManagerCompat
import com.lumamedien.polder.MainActivity
import com.lumamedien.polder.R
import com.lumamedien.polder.data.push.NotificationChannels
import com.lumamedien.polder.data.remote.TokenProvider
import com.lumamedien.polder.data.settings.SettingsRepository
import dagger.hilt.android.qualifiers.ApplicationContext
import javax.inject.Inject
import javax.inject.Singleton

/**
 * Zugriff auf „Medien verwalten“ (MANAGE_MEDIA): Prüfung und der Hinweis für Hintergrundarbeit. Wird die Berechtigung
 * nach der Einrichtung entzogen, pausieren Sicherung und „Speicher freigeben“ ([ensureOrRemind]) und zeigen höchstens
 * einmal pro Tag eine Benachrichtigung, die zurück in die App führt (dort sperrt der Bildschirm bis zur Erteilung).
 */
@Singleton
class MediaManageAccess @Inject constructor(
    @ApplicationContext private val context: Context,
    private val settings: SettingsRepository,
    private val tokens: TokenProvider,
) {
    /** Erteilt? Auf Android < 12 gibt es die Berechtigung nicht (dann immer false; maßgeblich ist [MediaManageGate]). */
    fun isGranted(): Boolean = Build.VERSION.SDK_INT >= Build.VERSION_CODES.S && MediaStore.canManageMedia(context)

    /**
     * Für Hintergrundarbeit: true = weiter. Fehlt die Berechtigung bei angemeldetem Nutzer, false (Arbeit pausieren)
     * und – höchstens einmal pro Tag – eine Benachrichtigung. Abgemeldet ist die Sperre ohne Bedeutung.
     */
    suspend fun ensureOrRemind(): Boolean {
        val blocked = MediaManageGate.blocks(
            signedIn = tokens.currentToken() != null,
            sdkInt = Build.VERSION.SDK_INT,
            granted = isGranted(),
        )
        if (!blocked) return true
        remindIfDue()
        return false
    }

    private suspend fun remindIfDue() {
        val now = System.currentTimeMillis()
        if (!MediaManageReminderPolicy.due(settings.manageMediaReminderAt(), now)) return
        if (notifyMissing()) settings.setManageMediaReminderAt(now)
    }

    @SuppressLint("MissingPermission")
    private fun notifyMissing(): Boolean {
        if (Build.VERSION.SDK_INT >= Build.VERSION_CODES.TIRAMISU &&
            context.checkSelfPermission(Manifest.permission.POST_NOTIFICATIONS) != PackageManager.PERMISSION_GRANTED
        ) {
            return false
        }
        val text = context.getString(R.string.manage_media_notification_text)
        val notification = NotificationCompat.Builder(context, NotificationChannels.ALERTS)
            .setSmallIcon(R.drawable.ic_stat_polder)
            .setContentTitle(context.getString(R.string.manage_media_notification_title))
            .setContentText(text)
            .setStyle(NotificationCompat.BigTextStyle().bigText(text))
            .setAutoCancel(true)
            .setContentIntent(MainActivity.manageMediaPendingIntent(context))
            .build()
        NotificationManagerCompat.from(context).notify(NotificationChannels.ID_MANAGE_MEDIA, notification)
        return true
    }

    /** Berechtigung erteilt: den Hinweis wieder entfernen. */
    fun cancelReminder() {
        context.getSystemService(NotificationManager::class.java)?.cancel(NotificationChannels.ID_MANAGE_MEDIA)
    }
}
