package com.lumamedien.polder.data.share

import android.content.Context
import androidx.work.Worker
import androidx.work.WorkerParameters
import java.io.File

/**
 * Räumt `cacheDir/share` und `cacheDir/files` (geladene Dateien der Cloud, siehe `CacheDownloads`) auf, auch wenn lange
 * nicht mehr geteilt wurde (Dateien älter als 24 h, Größenobergrenze).
 */
class ShareCleanupWorker(context: Context, params: WorkerParameters) : Worker(context, params) {
    override fun doWork(): Result {
        val cache = ShareCache(File(applicationContext.cacheDir, "share"))
        cache.cleanup()
        cache.trim(SharePolicy.MAX_CACHE_BYTES)
        val files = ShareCache(File(applicationContext.cacheDir, "files"))
        files.cleanup()
        files.trim(SharePolicy.MAX_CACHE_BYTES)
        return Result.success()
    }

    companion object {
        const val UNIQUE_NAME = "share-cleanup"
    }
}
