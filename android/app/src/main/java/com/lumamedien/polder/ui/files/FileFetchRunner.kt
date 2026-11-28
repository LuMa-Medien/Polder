package com.lumamedien.polder.ui.files

import android.content.Context
import com.lumamedien.polder.R
import com.lumamedien.polder.data.files.FileDownloader
import com.lumamedien.polder.data.files.FileIntents
import com.lumamedien.polder.data.files.FileItem
import com.lumamedien.polder.ui.common.UiEvent
import com.lumamedien.polder.ui.common.UiText
import kotlinx.coroutines.CancellationException
import kotlinx.coroutines.CoroutineScope
import kotlinx.coroutines.Job
import kotlinx.coroutines.channels.SendChannel
import kotlinx.coroutines.flow.MutableStateFlow
import kotlinx.coroutines.flow.StateFlow
import kotlinx.coroutines.flow.asStateFlow
import kotlinx.coroutines.flow.update
import kotlinx.coroutines.launch

/** Was mit einer geladenen Datei geschieht. */
enum class FetchAction { OPEN, SHARE, SAVE }

/**
 * Lädt Dateien in den App-Cache und öffnet („Öffnen mit …“), teilt oder speichert sie nach `Downloads` – gemeinsam
 * für die Dateiliste und die Einzelansicht. Fortschritt in [download] (für den [DownloadProgressDialog]), Meldungen
 * und Intents über [events]. Ein neuer Auftrag bricht den laufenden ab.
 */
internal class FileFetchRunner(
    private val context: Context,
    private val downloader: FileDownloader,
    private val scope: CoroutineScope,
    private val events: SendChannel<UiEvent>,
    private val errorText: (Throwable) -> UiText,
) {
    private val _download = MutableStateFlow<DownloadUi?>(null)
    val download: StateFlow<DownloadUi?> = _download.asStateFlow()

    private var job: Job? = null

    fun run(items: List<FileItem>, action: FetchAction) {
        if (items.isEmpty()) return
        job?.cancel()
        job = scope.launch {
            var saved = 0
            try {
                items.forEachIndexed { i, item ->
                    _download.value = DownloadUi(downloader.downloadName(item), 0, item.size, i + 1, items.size)
                    val file = downloader.fetch(item) { done, total ->
                        _download.update { cur -> cur?.copy(done = done, total = total) }
                    }
                    val mime = downloader.mimeOf(item)
                    when (action) {
                        FetchAction.OPEN -> events.trySend(
                            UiEvent.StartActivity(FileIntents.view(downloader.uriFor(file), mime, context.getString(R.string.files_open_with))),
                        )
                        FetchAction.SHARE -> events.trySend(
                            UiEvent.StartActivity(FileIntents.send(downloader.uriFor(file), mime, context.getString(R.string.share_chooser_title))),
                        )
                        FetchAction.SAVE -> {
                            downloader.saveToDownloads(file, downloader.downloadName(item), mime)
                            saved++
                        }
                    }
                }
                if (action == FetchAction.SAVE) {
                    events.trySend(UiEvent.Message(UiText.Quantity(R.plurals.files_saved_to_downloads, saved)))
                }
            } catch (e: CancellationException) {
                events.trySend(UiEvent.Message(UiText.Res(R.string.msg_cancelled)))
                throw e
            } catch (e: Exception) {
                events.trySend(UiEvent.Message(errorText(e)))
            } finally {
                _download.value = null
            }
        }
    }

    fun cancel() {
        job?.cancel()
    }
}
