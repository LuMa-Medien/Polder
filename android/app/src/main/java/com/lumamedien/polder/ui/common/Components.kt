package com.lumamedien.polder.ui.common

import android.app.Activity
import android.content.ActivityNotFoundException
import androidx.activity.compose.rememberLauncherForActivityResult
import androidx.activity.result.IntentSenderRequest
import androidx.activity.result.contract.ActivityResultContracts
import androidx.compose.foundation.layout.Box
import androidx.compose.foundation.layout.fillMaxSize
import androidx.compose.foundation.layout.padding
import androidx.compose.material3.MaterialTheme
import androidx.compose.material3.SnackbarHostState
import androidx.compose.material3.Text
import androidx.compose.runtime.Composable
import androidx.compose.runtime.LaunchedEffect
import androidx.compose.runtime.getValue
import androidx.compose.runtime.rememberUpdatedState
import androidx.compose.ui.Alignment
import androidx.compose.ui.Modifier
import androidx.compose.ui.platform.LocalContext
import androidx.compose.ui.unit.dp
import com.lumamedien.polder.R
import com.lumamedien.polder.util.ByteFormat
import kotlinx.coroutines.flow.Flow
import kotlinx.coroutines.launch
import java.util.Locale

/** Formatiert eine Videodauer (m:ss bzw. h:mm:ss). */
fun formatDuration(ms: Long?): String {
    if (ms == null || ms <= 0) return ""
    val total = ms / 1000
    val h = total / 3600
    val m = (total % 3600) / 60
    val s = total % 60
    return if (h > 0) String.format(Locale.ROOT, "%d:%02d:%02d", h, m, s) else String.format(Locale.ROOT, "%d:%02d", m, s)
}

/** Bytes → „12,3 MB“ (siehe [ByteFormat]). */
fun formatBytes(bytes: Long): String = ByteFormat.size(bytes)

/**
 * Verarbeitet [UiEvent]s: Snackbar, System-Dialoge (IntentSender), Activities, Navigation.
 */
@Composable
fun UiEventHandler(
    events: Flow<UiEvent>,
    snackbar: SnackbarHostState,
    onSystemRequestResult: (Boolean) -> Unit,
    onOpenViewer: (String) -> Unit = {},
    onClose: () -> Unit = {},
) {
    val context = LocalContext.current
    val onResult by rememberUpdatedState(onSystemRequestResult)
    val openViewer by rememberUpdatedState(onOpenViewer)
    val close by rememberUpdatedState(onClose)
    val launcher = rememberLauncherForActivityResult(ActivityResultContracts.StartIntentSenderForResult()) { result ->
        onResult(result.resultCode == Activity.RESULT_OK)
    }
    LaunchedEffect(events) {
        events.collect { event ->
            when (event) {
                is UiEvent.Message -> launch { snackbar.showSnackbar(event.text.resolve(context)) }
                is UiEvent.LaunchIntentSender -> launcher.launch(IntentSenderRequest.Builder(event.sender).build())
                is UiEvent.StartActivity -> try {
                    context.startActivity(event.intent)
                } catch (_: ActivityNotFoundException) {
                    launch { snackbar.showSnackbar(context.getString(R.string.error_generic)) }
                }
                is UiEvent.OpenViewer -> openViewer(event.key)
                UiEvent.Close -> close()
            }
        }
    }
}

/** Mittig zentrierter Hinweis (leere Listen). */
@Composable
fun CenterNote(text: String, modifier: Modifier = Modifier) {
    Box(modifier.fillMaxSize().padding(32.dp), contentAlignment = Alignment.Center) {
        Text(text, style = MaterialTheme.typography.bodyLarge, color = MaterialTheme.colorScheme.onSurfaceVariant)
    }
}
