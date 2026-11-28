package com.lumamedien.polder.data.freeup

import android.content.Context
import androidx.hilt.work.HiltWorker
import androidx.work.CoroutineWorker
import androidx.work.WorkerParameters
import com.lumamedien.polder.data.permission.MediaManageAccess
import com.lumamedien.polder.data.remote.TokenProvider
import dagger.assisted.Assisted
import dagger.assisted.AssistedInject

/** Täglicher Prüflauf von „Speicher freigeben“ ([FreeUpManager.check]). */
@HiltWorker
class FreeUpWorker @AssistedInject constructor(
    @Assisted appContext: Context,
    @Assisted params: WorkerParameters,
    private val manager: FreeUpManager,
    private val tokens: TokenProvider,
    private val manageMedia: MediaManageAccess,
) : CoroutineWorker(appContext, params) {
    override suspend fun doWork(): Result {
        if (tokens.currentToken() == null) return Result.success()
        // Ohne „Medien verwalten“ (nachträglich entzogen) nichts tun; Hinweis höchstens 1× pro Tag
        if (!manageMedia.ensureOrRemind()) return Result.success()
        runCatching { manager.check() }
        return Result.success()
    }
}
