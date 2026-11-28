package com.lumamedien.polder.data.local

import android.content.ContentResolver
import android.content.Context
import android.database.ContentObserver
import android.net.Uri
import android.os.Handler
import android.os.Looper
import android.provider.MediaStore
import com.lumamedien.polder.core.ApplicationScope
import com.lumamedien.polder.data.remote.TokenProvider
import com.lumamedien.polder.data.work.WorkScheduler
import dagger.hilt.android.qualifiers.ApplicationContext
import kotlinx.coroutines.CoroutineScope
import kotlinx.coroutines.channels.BufferOverflow
import kotlinx.coroutines.flow.MutableSharedFlow
import kotlinx.coroutines.flow.debounce
import kotlinx.coroutines.launch
import java.util.concurrent.atomic.AtomicBoolean
import javax.inject.Inject
import javax.inject.Singleton

/**
 * Beobachtet Bilder- und Video-Collection; nach Änderungen (entprellt) Scan + Sicherungs-Anstoß.
 * Lösch-Benachrichtigungen (NOTIFY_DELETE) lösen zusätzlich den Löschabgleich aus, damit gelöschte Dateien
 * nicht bis zum nächsten Vollabgleich als lokale Kopie gelten (M8).
 */
@Singleton
class MediaStoreObserver @Inject constructor(
    @ApplicationContext private val context: Context,
    private val scanner: MediaStoreScanner,
    private val scheduler: WorkScheduler,
    private val tokens: TokenProvider,
    @ApplicationScope private val scope: CoroutineScope,
) {
    private val trigger = MutableSharedFlow<Unit>(extraBufferCapacity = 1, onBufferOverflow = BufferOverflow.DROP_OLDEST)
    private val deleteSeen = AtomicBoolean(false)
    private var started = false

    private val observer = object : ContentObserver(Handler(Looper.getMainLooper())) {
        override fun onChange(selfChange: Boolean) {
            trigger.tryEmit(Unit)
        }

        override fun onChange(selfChange: Boolean, uri: Uri?) {
            trigger.tryEmit(Unit)
        }

        override fun onChange(selfChange: Boolean, uris: Collection<Uri>, flags: Int) {
            if (flags and ContentResolver.NOTIFY_DELETE != 0) deleteSeen.set(true)
            trigger.tryEmit(Unit)
        }
    }

    @Synchronized
    fun start() {
        if (started) return
        started = true
        val resolver = context.contentResolver
        resolver.registerContentObserver(MediaStore.Images.Media.EXTERNAL_CONTENT_URI, true, observer)
        resolver.registerContentObserver(MediaStore.Video.Media.EXTERNAL_CONTENT_URI, true, observer)
        scope.launch {
            trigger.debounce(DEBOUNCE_MS).collect {
                val deleted = deleteSeen.getAndSet(false)
                runCatching { scanner.scan(full = false, checkDeleted = deleted) }
                if (tokens.currentToken() != null) scheduler.backupNow()
            }
        }
    }

    /** Manueller Anstoß (z. B. nach erteilter Berechtigung – der Scanner erkennt die Änderung selbst). */
    fun poke() {
        trigger.tryEmit(Unit)
    }

    private companion object {
        const val DEBOUNCE_MS = 3_000L
    }
}
