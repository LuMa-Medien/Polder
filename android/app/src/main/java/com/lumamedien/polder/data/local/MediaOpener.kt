package com.lumamedien.polder.data.local

import android.Manifest
import android.content.Context
import android.content.pm.PackageManager
import android.net.Uri
import android.os.Build
import android.os.Environment
import android.os.ParcelFileDescriptor
import android.provider.MediaStore
import androidx.core.content.ContextCompat
import dagger.hilt.android.qualifiers.ApplicationContext
import java.io.FileInputStream
import java.io.FileNotFoundException
import javax.inject.Inject
import javax.inject.Singleton

/** Geöffnete Datei + ob es das unveränderte Original (mit GPS) ist. */
class OpenedMedia(val stream: FileInputStream, val original: Boolean)

/** Das Original war beim Hashen lesbar, jetzt nicht mehr (z. B. ACCESS_MEDIA_LOCATION entzogen). */
class OriginalUnavailableException(uri: Uri) : FileNotFoundException("Original no longer readable: $uri")

/**
 * Öffnet lokale Medien – wenn möglich das unveränderte Original (MediaStore.setRequireOriginal),
 * damit GPS-Daten erhalten bleiben. Ohne ACCESS_MEDIA_LOCATION wird normal (geschwärzt) geöffnet.
 * Hashen und Hochladen nutzen denselben Modus ([openForHash] merkt ihn, [openStream] mit `redacted`).
 */
@Singleton
class MediaOpener @Inject constructor(@ApplicationContext private val context: Context) {

    private fun granted(p: String) = ContextCompat.checkSelfPermission(context, p) == PackageManager.PERMISSION_GRANTED

    fun hasLocationPermission(): Boolean = granted(Manifest.permission.ACCESS_MEDIA_LOCATION)

    /** Mindestens Lesezugriff auf Bilder oder Videos (auch Teilzugriff ab Android 14). */
    fun hasMediaPermission(): Boolean {
        val a = access()
        return a.images || a.videos || a.partial
    }

    /** Nur Teilzugriff (ausgewählte Fotos) ab Android 14. */
    fun hasOnlyPartialAccess(): Boolean {
        val a = access()
        return a.partial && !a.images && !a.videos
    }

    /** Aktueller Stand der Medienrechte (Änderung → Vollabgleich, siehe [ScanLogic]). */
    fun access(): MediaAccess {
        val images: Boolean
        val videos: Boolean
        if (Build.VERSION.SDK_INT >= Build.VERSION_CODES.TIRAMISU) {
            images = granted(Manifest.permission.READ_MEDIA_IMAGES)
            videos = granted(Manifest.permission.READ_MEDIA_VIDEO)
        } else {
            images = granted(Manifest.permission.READ_EXTERNAL_STORAGE)
            videos = images
        }
        val partial = Build.VERSION.SDK_INT >= Build.VERSION_CODES.UPSIDE_DOWN_CAKE &&
            granted(Manifest.permission.READ_MEDIA_VISUAL_USER_SELECTED)
        return MediaAccess(
            images = images,
            videos = videos,
            partial = partial,
            location = hasLocationPermission(),
            allFiles = Environment.isExternalStorageManager(),
        )
    }

    private fun openOriginal(uri: Uri): ParcelFileDescriptor? {
        if (!hasLocationPermission()) return null
        return try {
            context.contentResolver.openFileDescriptor(MediaStore.setRequireOriginal(uri), "r")
        } catch (_: SecurityException) {
            null
        } catch (_: UnsupportedOperationException) {
            null
        } catch (_: IllegalArgumentException) {
            null // URI unterstützt kein Original (z. B. kein MediaStore-URI)
        }
    }

    private fun openPlain(uri: Uri): ParcelFileDescriptor =
        context.contentResolver.openFileDescriptor(uri, "r") ?: throw FileNotFoundException("Not readable: $uri")

    @Throws(FileNotFoundException::class)
    fun openFileDescriptor(uri: Uri): ParcelFileDescriptor = openOriginal(uri) ?: openPlain(uri)

    /** Zum Hashen: Original, sonst geschwärzt – mit Kennzeichen, welcher Modus galt. */
    @Throws(FileNotFoundException::class)
    fun openForHash(uri: Uri): OpenedMedia {
        val original = openOriginal(uri)
        return if (original != null) {
            OpenedMedia(ParcelFileDescriptor.AutoCloseInputStream(original), true)
        } else {
            OpenedMedia(ParcelFileDescriptor.AutoCloseInputStream(openPlain(uri)), false)
        }
    }

    /**
     * FileInputStream (seekbar über channel.position). [redacted] = null: wie [openFileDescriptor];
     * false: Original erzwingen (wie beim Hashen) – sonst [OriginalUnavailableException]; true: geschwärzt.
     */
    @Throws(FileNotFoundException::class)
    fun openStream(uri: Uri, redacted: Boolean? = null): FileInputStream {
        val pfd = when (redacted) {
            null -> openFileDescriptor(uri)
            true -> openPlain(uri)
            false -> openOriginal(uri) ?: throw OriginalUnavailableException(uri)
        }
        return ParcelFileDescriptor.AutoCloseInputStream(pfd)
    }
}
