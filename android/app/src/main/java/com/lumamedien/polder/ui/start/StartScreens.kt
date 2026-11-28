package com.lumamedien.polder.ui.start

import android.Manifest
import android.content.ActivityNotFoundException
import android.content.Context
import android.content.Intent
import android.os.Build
import androidx.activity.compose.rememberLauncherForActivityResult
import androidx.activity.result.contract.ActivityResultContracts
import androidx.compose.foundation.background
import androidx.compose.foundation.layout.Arrangement
import androidx.compose.foundation.layout.Box
import androidx.compose.foundation.layout.Column
import androidx.compose.foundation.layout.Spacer
import androidx.compose.foundation.layout.fillMaxSize
import androidx.compose.foundation.layout.fillMaxWidth
import androidx.compose.foundation.layout.height
import androidx.compose.foundation.layout.padding
import androidx.compose.foundation.layout.safeDrawingPadding
import androidx.compose.foundation.layout.size
import androidx.compose.foundation.layout.widthIn
import androidx.compose.foundation.rememberScrollState
import androidx.compose.foundation.shape.CircleShape
import androidx.compose.foundation.verticalScroll
import androidx.compose.material.icons.Icons
import androidx.compose.material.icons.filled.BatteryChargingFull
import androidx.compose.material.icons.filled.Block
import androidx.compose.material.icons.filled.CleaningServices
import androidx.compose.material.icons.filled.HourglassEmpty
import androidx.compose.material.icons.filled.PhotoLibrary
import androidx.compose.material3.CircularProgressIndicator
import androidx.compose.material3.Icon
import androidx.compose.material3.Text
import androidx.compose.runtime.Composable
import androidx.compose.runtime.getValue
import androidx.compose.runtime.mutableStateOf
import androidx.compose.runtime.saveable.rememberSaveable
import androidx.compose.runtime.setValue
import androidx.compose.ui.platform.LocalContext
import com.lumamedien.polder.data.backup.BatteryOptimization
import androidx.compose.ui.Alignment
import androidx.compose.ui.Modifier
import androidx.compose.ui.draw.clip
import androidx.compose.ui.graphics.Color
import androidx.compose.ui.graphics.vector.ImageVector
import androidx.compose.ui.res.stringResource
import androidx.compose.ui.text.style.TextAlign
import androidx.compose.ui.unit.dp
import androidx.compose.foundation.text.KeyboardActions
import androidx.compose.foundation.text.KeyboardOptions
import androidx.compose.ui.text.input.ImeAction
import androidx.compose.ui.text.input.KeyboardType
import androidx.compose.ui.text.input.PasswordVisualTransformation
import com.lumamedien.polder.R
import com.lumamedien.polder.ui.files.OneUiTextField
import com.lumamedien.polder.ui.common.asString
import com.lumamedien.polder.ui.oneui.DialogAction
import com.lumamedien.polder.ui.oneui.PolderLogo
import com.lumamedien.polder.ui.oneui.OneUiDialog
import com.lumamedien.polder.ui.oneui.OneUi
import com.lumamedien.polder.ui.oneui.OneUiPrimaryButton
import com.lumamedien.polder.ui.oneui.OneUiText
import com.lumamedien.polder.ui.oneui.OneUiTextButton

/** Zentrierte Seite im One-UI-Stil (scrollbar bei kleinen Bildschirmen und großer Schrift). */
@Composable
private fun CenteredPage(content: @Composable () -> Unit) {
    Box(
        Modifier
            .fillMaxSize()
            .background(OneUi.colors.background)
            .safeDrawingPadding(),
        contentAlignment = Alignment.Center,
    ) {
        Column(
            Modifier
                .widthIn(max = 420.dp)
                .fillMaxWidth()
                .verticalScroll(rememberScrollState())
                .padding(horizontal = 32.dp, vertical = 24.dp),
            horizontalAlignment = Alignment.CenterHorizontally,
            verticalArrangement = Arrangement.spacedBy(14.dp, Alignment.CenterVertically),
        ) {
            content()
        }
    }
}

/** Runde Symbolfläche für Warte-/Sperr-/Berechtigungsseiten. */
@Composable
private fun StatusIcon(icon: ImageVector, tint: Color) {
    Box(
        Modifier.size(96.dp).clip(CircleShape).background(OneUi.colors.card),
        contentAlignment = Alignment.Center,
    ) {
        Icon(icon, contentDescription = null, tint = tint, modifier = Modifier.size(44.dp))
    }
}

@Composable
fun LoadingScreen() {
    Box(
        Modifier.fillMaxSize().background(OneUi.colors.background),
        contentAlignment = Alignment.Center,
    ) {
        CircularProgressIndicator(color = OneUi.colors.accent)
    }
}

/** Anmeldung mit Google: Logo, App-Name, kurzer Text, Button. */
@Composable
fun LoginScreen(
    state: StartUiState,
    onConnect: (String) -> Unit,
    onPassword: (email: String, password: String) -> Unit,
    onRegister: (email: String, password: String, name: String) -> Unit,
    onGoogle: () -> Unit,
    onChangeServer: () -> Unit,
    onDismissError: () -> Unit,
) {
    val colors = OneUi.colors
    val config = state.config
    var server by rememberSaveable { mutableStateOf(state.serverUrl.orEmpty()) }
    var email by rememberSaveable { mutableStateOf("") }
    var password by rememberSaveable { mutableStateOf("") }
    var name by rememberSaveable { mutableStateOf("") }
    var registering by rememberSaveable { mutableStateOf(false) }
    CenteredPage {
        PolderLogo(logoSize = 104.dp)
        Spacer(Modifier.height(6.dp))
        Text(config?.instanceName ?: stringResource(R.string.login_title), style = OneUiText.LargeTitle, textAlign = TextAlign.Center)
        if (config == null) {
            // Schritt 1: Adresse des eigenen Servers
            Text(stringResource(R.string.login_server_text), style = OneUiText.ListTitle, color = colors.secondary, textAlign = TextAlign.Center)
            OneUiTextField(
                value = server,
                onValueChange = { server = it },
                placeholder = stringResource(R.string.login_server_hint),
                modifier = Modifier.fillMaxWidth(),
                keyboardOptions = KeyboardOptions(keyboardType = KeyboardType.Uri, imeAction = ImeAction.Go),
                keyboardActions = KeyboardActions(onGo = { onConnect(server) }),
            )
            if (state.busy) {
                CircularProgressIndicator(color = colors.accent)
            } else {
                OneUiPrimaryButton(stringResource(R.string.login_connect), onClick = { onConnect(server) }, modifier = Modifier.fillMaxWidth())
            }
        } else {
            // Schritt 2: Anmeldung beim Server (Passwort, optional Google)
            Text(state.serverUrl.orEmpty(), style = OneUiText.ListSecondary, color = colors.secondary, textAlign = TextAlign.Center)
            if (registering) {
                OneUiTextField(value = name, onValueChange = { name = it }, placeholder = stringResource(R.string.login_name), modifier = Modifier.fillMaxWidth(),
                    keyboardOptions = KeyboardOptions(imeAction = ImeAction.Next))
            }
            OneUiTextField(
                value = email,
                onValueChange = { email = it },
                placeholder = stringResource(R.string.login_email),
                modifier = Modifier.fillMaxWidth(),
                keyboardOptions = KeyboardOptions(keyboardType = KeyboardType.Email, imeAction = ImeAction.Next),
            )
            OneUiTextField(
                value = password,
                onValueChange = { password = it },
                placeholder = stringResource(if (registering) R.string.login_password_new else R.string.login_password),
                modifier = Modifier.fillMaxWidth(),
                keyboardOptions = KeyboardOptions(keyboardType = KeyboardType.Password, imeAction = ImeAction.Done),
                visualTransformation = PasswordVisualTransformation(),
            )
            if (state.busy) {
                CircularProgressIndicator(color = colors.accent)
            } else {
                OneUiPrimaryButton(
                    stringResource(if (registering) R.string.login_register else R.string.login_password_button),
                    onClick = { if (registering) onRegister(email, password, name) else onPassword(email, password) },
                    modifier = Modifier.fillMaxWidth(),
                )
                if (config.login.registration != "closed") {
                    OneUiTextButton(stringResource(if (registering) R.string.login_have_account else R.string.login_create_account), onClick = { registering = !registering })
                }
                if (config.login.google != null) {
                    OneUiTextButton(stringResource(R.string.login_button), onClick = onGoogle)
                }
                OneUiTextButton(stringResource(R.string.login_change_server), onClick = onChangeServer)
            }
        }
        state.error?.let { error ->
            Text(error.asString(), color = colors.danger, style = OneUiText.ListSecondary, textAlign = TextAlign.Center)
            OneUiTextButton(stringResource(R.string.ok), onClick = onDismissError)
        }
    }
}

/** Konto wartet auf Freischaltung. */
@Composable
fun PendingScreen(state: StartUiState, onRecheck: () -> Unit, onOtherAccount: () -> Unit) {
    val colors = OneUi.colors
    CenteredPage {
        StatusIcon(Icons.Filled.HourglassEmpty, colors.accent)
        Text(stringResource(R.string.pending_title), style = OneUiText.DialogTitle, textAlign = TextAlign.Center)
        Text(stringResource(R.string.pending_text), style = OneUiText.ListTitle, color = colors.secondary, textAlign = TextAlign.Center)
        state.email?.let { Text(it, style = OneUiText.ListSecondary, textAlign = TextAlign.Center) }
        if (state.stillPending) {
            Text(stringResource(R.string.pending_still), style = OneUiText.ListSecondary, color = colors.accent, textAlign = TextAlign.Center)
        }
        Spacer(Modifier.height(6.dp))
        if (state.busy) {
            CircularProgressIndicator(color = colors.accent)
        } else {
            OneUiPrimaryButton(stringResource(R.string.pending_recheck), onClick = onRecheck, modifier = Modifier.fillMaxWidth())
            OneUiTextButton(stringResource(R.string.other_account), onClick = onOtherAccount)
        }
        state.error?.let { Text(it.asString(), color = colors.danger, style = OneUiText.ListSecondary, textAlign = TextAlign.Center) }
    }
}

/** Konto gesperrt. */
@Composable
fun BlockedScreen(state: StartUiState, onOtherAccount: () -> Unit) {
    val colors = OneUi.colors
    CenteredPage {
        StatusIcon(Icons.Filled.Block, colors.danger)
        Text(stringResource(R.string.blocked_title), style = OneUiText.DialogTitle, textAlign = TextAlign.Center)
        Text(stringResource(R.string.blocked_text), style = OneUiText.ListTitle, color = colors.secondary, textAlign = TextAlign.Center)
        state.email?.let { Text(it, style = OneUiText.ListSecondary, textAlign = TextAlign.Center) }
        Spacer(Modifier.height(6.dp))
        OneUiPrimaryButton(stringResource(R.string.other_account), onClick = onOtherAccount, modifier = Modifier.fillMaxWidth())
    }
}

/** Benötigte Laufzeit-Berechtigungen je Android-Version. */
fun requiredPermissions(): Array<String> {
    val list = ArrayList<String>()
    if (Build.VERSION.SDK_INT >= Build.VERSION_CODES.TIRAMISU) {
        list.add(Manifest.permission.READ_MEDIA_IMAGES)
        list.add(Manifest.permission.READ_MEDIA_VIDEO)
        list.add(Manifest.permission.POST_NOTIFICATIONS)
    } else {
        list.add(Manifest.permission.READ_EXTERNAL_STORAGE)
    }
    if (Build.VERSION.SDK_INT >= Build.VERSION_CODES.UPSIDE_DOWN_CAKE) {
        list.add(Manifest.permission.READ_MEDIA_VISUAL_USER_SELECTED)
    }
    list.add(Manifest.permission.ACCESS_MEDIA_LOCATION)
    return list.toTypedArray()
}

/** Schritte des Berechtigungs-Ablaufs nach der Anmeldung. */
private enum class PermissionStep { RUNTIME, BATTERY }

/** Ist der Schritt nötig (noch nicht erteilt bzw. auf diesem Android vorhanden)? */
private fun PermissionStep.applies(context: Context): Boolean = when (this) {
    PermissionStep.RUNTIME -> true
    PermissionStep.BATTERY -> !BatteryOptimization.isIgnoring(context)
}

/**
 * Erster Start, Schritt für Schritt: (1) Medien, Benachrichtigungen und Standort in Medien, (2) Akku-Optimierung
 * ausschalten (Sicherung läuft im Hintergrund durch). Schon erteilte Schritte entfallen; jeder lässt sich mit „Später“
 * überspringen (Hinweise bleiben auf der Sicherungsseite bzw. in den Einstellungen). „Medien verwalten“ ist kein
 * Schritt hier: Es ist immer erforderlich und hat den eigenen, blockierenden Bildschirm [ManageMediaRequiredScreen].
 */
@Composable
fun PermissionScreen(onDone: () -> Unit) {
    val colors = OneUi.colors
    val context = LocalContext.current
    var step by rememberSaveable { mutableStateOf(PermissionStep.RUNTIME) }
    val advance: () -> Unit = {
        val next = PermissionStep.entries.drop(step.ordinal + 1).firstOrNull { it.applies(context) }
        if (next == null) onDone() else step = next
    }
    val runtimeLauncher = rememberLauncherForActivityResult(ActivityResultContracts.RequestMultiplePermissions()) { advance() }
    val settingsLauncher = rememberLauncherForActivityResult(ActivityResultContracts.StartActivityForResult()) { advance() }
    val launchSettings: (Intent?) -> Unit = { intent ->
        if (intent == null) {
            advance()
        } else {
            try {
                settingsLauncher.launch(intent)
            } catch (_: ActivityNotFoundException) {
                advance()
            }
        }
    }
    CenteredPage {
        when (step) {
            PermissionStep.RUNTIME -> {
                StatusIcon(Icons.Filled.PhotoLibrary, colors.accent)
                Text(stringResource(R.string.permissions_title), style = OneUiText.DialogTitle, textAlign = TextAlign.Center)
                Text(stringResource(R.string.permissions_text), style = OneUiText.ListTitle, color = colors.secondary, textAlign = TextAlign.Center)
                Spacer(Modifier.height(6.dp))
                OneUiPrimaryButton(
                    stringResource(R.string.permissions_grant),
                    onClick = { runtimeLauncher.launch(requiredPermissions()) },
                    modifier = Modifier.fillMaxWidth(),
                )
            }
            PermissionStep.BATTERY -> {
                StatusIcon(Icons.Filled.BatteryChargingFull, colors.accent)
                Text(stringResource(R.string.permissions_battery_title), style = OneUiText.DialogTitle, textAlign = TextAlign.Center)
                Text(stringResource(R.string.permissions_battery_text), style = OneUiText.ListTitle, color = colors.secondary, textAlign = TextAlign.Center)
                Spacer(Modifier.height(6.dp))
                OneUiPrimaryButton(
                    stringResource(R.string.battery_hint_action),
                    onClick = { launchSettings(BatteryOptimization.requestIntent(context)) },
                    modifier = Modifier.fillMaxWidth(),
                )
            }
        }
        OneUiTextButton(stringResource(R.string.later), onClick = advance)
    }
}

/**
 * Blockierender Bildschirm: „Medien verwalten“ (MANAGE_MEDIA, Android 12+) ist immer erforderlich. Keine andere
 * Navigation erreichbar, außer Abmelden. Die Prüfung läuft in onResume ([StartViewModel.refreshManageMedia]); ist die
 * Berechtigung erteilt, verschwindet der Bildschirm von selbst.
 */
@Composable
fun ManageMediaRequiredScreen(busy: Boolean, onLogout: (keepLocalData: Boolean) -> Unit) {
    val colors = OneUi.colors
    val context = LocalContext.current
    var confirmLogout by rememberSaveable { mutableStateOf(false) }
    val grant: () -> Unit = {
        val intent = manageMediaIntent(context)
        if (intent != null) {
            try {
                context.startActivity(intent)
            } catch (_: ActivityNotFoundException) {
                // Seite der Sonderberechtigung nicht vorhanden: App-Einstellungen als Ausweg
                try {
                    context.startActivity(appSettingsIntent(context))
                } catch (_: ActivityNotFoundException) {
                    // nichts weiter möglich
                }
            }
        }
    }
    CenteredPage {
        StatusIcon(Icons.Filled.CleaningServices, colors.accent)
        Text(stringResource(R.string.manage_media_required_title), style = OneUiText.DialogTitle, textAlign = TextAlign.Center)
        Text(
            stringResource(R.string.manage_media_required_text),
            style = OneUiText.ListTitle,
            color = colors.secondary,
            textAlign = TextAlign.Center,
        )
        Text(
            stringResource(R.string.manage_media_required_howto),
            style = OneUiText.ListSecondary,
            color = colors.secondary,
            textAlign = TextAlign.Center,
        )
        Spacer(Modifier.height(6.dp))
        if (busy) {
            CircularProgressIndicator(color = colors.accent)
        } else {
            OneUiPrimaryButton(stringResource(R.string.manage_media_required_grant), onClick = grant, modifier = Modifier.fillMaxWidth())
            OneUiTextButton(stringResource(R.string.logout), onClick = { confirmLogout = true })
        }
    }
    if (confirmLogout) {
        OneUiDialog(
            title = stringResource(R.string.logout),
            message = stringResource(R.string.logout_text),
            onDismissRequest = { confirmLogout = false },
            actions = listOf(
                DialogAction(stringResource(R.string.logout_keep), { confirmLogout = false; onLogout(true) }, emphasized = true),
                DialogAction(stringResource(R.string.logout_delete), { confirmLogout = false; onLogout(false) }, destructive = true),
                DialogAction(stringResource(R.string.cancel), { confirmLogout = false }),
            ),
        )
    }
}
