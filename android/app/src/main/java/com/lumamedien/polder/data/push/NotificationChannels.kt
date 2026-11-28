package com.lumamedien.polder.data.push

import android.app.NotificationChannel
import android.app.NotificationManager
import android.content.Context
import com.lumamedien.polder.R

/** Benachrichtigungskanäle „backup“, „alerts“, „restore“, „free_up“. */
object NotificationChannels {
    const val BACKUP = "backup"
    const val ALERTS = "alerts"
    const val RESTORE = "restore"

    /** Stille Info „Speicher automatisch freigegeben“ (ohne Ton, ohne Symbol in der Statusleiste). */
    const val FREE_UP = "free_up"

    const val ID_BACKUP = 1001
    const val ID_RESTORE = 1002
    const val ID_PACKS = 1003

    /** Benachrichtigung des nutzerinitiierten Sicherungs-Jobs (Android 14+). */
    const val ID_BACKUP_JOB = 1004

    /** „Speicher freigeben“: Originale können vom Gerät entfernt werden. */
    const val ID_FREE_UP = 1005

    /** Ordnersicherung läuft (Vordergrund-Benachrichtigung des Workers). */
    const val ID_FOLDER_BACKUP = 1006

    /** Hinweis: „Medien verwalten“ fehlt, Sicherung und „Speicher freigeben“ pausieren. */
    const val ID_MANAGE_MEDIA = 1007

    /** „Speicher freigeben“: Originale wurden automatisch entfernt (stille Info, Kanal [FREE_UP]). */
    const val ID_FREE_UP_DONE = 1008

    fun createAll(context: Context) {
        val nm = context.getSystemService(NotificationManager::class.java) ?: return
        nm.createNotificationChannels(
            listOf(
                NotificationChannel(BACKUP, context.getString(R.string.channel_backup), NotificationManager.IMPORTANCE_LOW).apply {
                    description = context.getString(R.string.channel_backup_desc)
                    setShowBadge(false)
                },
                NotificationChannel(ALERTS, context.getString(R.string.channel_alerts), NotificationManager.IMPORTANCE_HIGH).apply {
                    description = context.getString(R.string.channel_alerts_desc)
                },
                NotificationChannel(RESTORE, context.getString(R.string.channel_restore), NotificationManager.IMPORTANCE_LOW).apply {
                    description = context.getString(R.string.channel_restore_desc)
                    setShowBadge(false)
                },
                NotificationChannel(FREE_UP, context.getString(R.string.channel_free_up), NotificationManager.IMPORTANCE_MIN).apply {
                    description = context.getString(R.string.channel_free_up_desc)
                    setShowBadge(false)
                    setSound(null, null)
                    enableVibration(false)
                },
            ),
        )
    }
}
