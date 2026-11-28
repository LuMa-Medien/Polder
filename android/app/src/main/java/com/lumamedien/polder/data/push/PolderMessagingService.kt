package com.lumamedien.polder.data.push

import android.Manifest
import android.annotation.SuppressLint
import android.app.PendingIntent
import android.content.Intent
import android.content.pm.PackageManager
import android.os.Build
import androidx.core.app.NotificationCompat
import androidx.core.app.NotificationManagerCompat
import androidx.core.content.ContextCompat
import com.google.firebase.messaging.FirebaseMessagingService
import com.google.firebase.messaging.RemoteMessage
import com.lumamedien.polder.MainActivity
import com.lumamedien.polder.R
import dagger.hilt.android.AndroidEntryPoint
import javax.inject.Inject

/**
 * FCM-Empfang: neues Token → PUT /sessions/current/fcm-token; Nachricht → Benachrichtigung im Kanal „alerts“.
 * Push-Nachrichten enthalten nur Status/Hinweis (keine Dateinamen/Bilder).
 */
@AndroidEntryPoint
class PolderMessagingService : FirebaseMessagingService() {

    @Inject lateinit var fcm: FcmManager

    override fun onNewToken(token: String) {
        fcm.onNewToken(token)
    }

    @SuppressLint("MissingPermission") // Prüfung von POST_NOTIFICATIONS erfolgt unten
    override fun onMessageReceived(message: RemoteMessage) {
        val title = message.notification?.title ?: message.data["title"] ?: getString(R.string.app_name)
        val body = message.notification?.body ?: message.data["body"] ?: return
        val critical = message.data["level"] == "critical"
        val intent = Intent(this, MainActivity::class.java).addFlags(Intent.FLAG_ACTIVITY_NEW_TASK or Intent.FLAG_ACTIVITY_CLEAR_TOP)
        val pending = PendingIntent.getActivity(this, 0, intent, PendingIntent.FLAG_IMMUTABLE or PendingIntent.FLAG_UPDATE_CURRENT)
        val notification = NotificationCompat.Builder(this, NotificationChannels.ALERTS)
            .setSmallIcon(R.drawable.ic_stat_polder)
            .setContentTitle(title)
            .setContentText(body)
            .setStyle(NotificationCompat.BigTextStyle().bigText(body))
            .setPriority(if (critical) NotificationCompat.PRIORITY_HIGH else NotificationCompat.PRIORITY_DEFAULT)
            .setCategory(if (critical) NotificationCompat.CATEGORY_ALARM else NotificationCompat.CATEGORY_STATUS)
            .setSilent(!critical && message.data["level"] == "info")
            .setAutoCancel(true)
            .setContentIntent(pending)
            .build()
        if (Build.VERSION.SDK_INT >= Build.VERSION_CODES.TIRAMISU &&
            ContextCompat.checkSelfPermission(this, Manifest.permission.POST_NOTIFICATIONS) != PackageManager.PERMISSION_GRANTED
        ) {
            return
        }
        NotificationManagerCompat.from(this).notify((System.currentTimeMillis() % Int.MAX_VALUE).toInt(), notification)
    }
}
