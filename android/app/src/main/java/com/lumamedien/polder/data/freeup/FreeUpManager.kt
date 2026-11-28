package com.lumamedien.polder.data.freeup

import android.Manifest
import android.annotation.SuppressLint
import android.app.NotificationManager
import android.app.PendingIntent
import android.content.Context
import android.content.Intent
import android.content.IntentSender
import android.content.pm.PackageManager
import android.net.Uri
import android.os.Build
import android.os.Environment
import android.provider.MediaStore
import android.util.Log
import androidx.core.app.NotificationCompat
import androidx.core.app.NotificationManagerCompat
import androidx.lifecycle.Lifecycle
import androidx.lifecycle.ProcessLifecycleOwner
import com.lumamedien.polder.MainActivity
import com.lumamedien.polder.R
import com.lumamedien.polder.data.db.FreeUpCandidate
import com.lumamedien.polder.data.db.FreeUpStats
import com.lumamedien.polder.data.db.PolderDatabase
import com.lumamedien.polder.data.local.MediaOpener
import com.lumamedien.polder.data.local.MediaStoreScanner
import com.lumamedien.polder.data.media.FreeUpPlan
import com.lumamedien.polder.data.media.LocalRemoval
import com.lumamedien.polder.data.media.LocalRemovalPolicy
import com.lumamedien.polder.data.push.NotificationChannels
import com.lumamedien.polder.data.settings.AppSettings
import com.lumamedien.polder.data.settings.SettingsRepository
import com.lumamedien.polder.data.sync.ServerStateRefresher
import com.lumamedien.polder.ui.common.formatBytes
import dagger.hilt.android.qualifiers.ApplicationContext
import kotlinx.coroutines.Dispatchers
import kotlinx.coroutines.flow.MutableStateFlow
import kotlinx.coroutines.flow.StateFlow
import kotlinx.coroutines.withContext
import kotlinx.coroutines.withTimeoutOrNull
import javax.inject.Inject
import javax.inject.Singleton

/** Ergebnis von [FreeUpManager.removalRequest] für einen Stapel. */
sealed interface FreeUpRequest {
    /** MediaStore-Anfrage starten. */
    data class Launch(val sender: IntentSender) : FreeUpRequest

    /**
     * Direkt gelöscht (ohne Rückfrage, „Zugriff auf alle Dateien“): [count] Dateien mit [bytes]. Was nicht direkt ging,
     * steckt in der MediaStore-Anfrage [rest] (null = alles erledigt).
     */
    data class Removed(val count: Int, val bytes: Long, val rest: IntentSender?) : FreeUpRequest

    /** Nichts mehr sicher zu entfernen → nächster Stapel. */
    data object Skip : FreeUpRequest

    /** Endgültig gewünscht, Serverstand nicht abrufbar (ohne Netz, Fehler) → Durchgang beenden, nichts entfernen. */
    data object Stop : FreeUpRequest
}

/**
 * „Speicher freigeben“: entfernt Originale vom Gerät, deren Cloud-Kopie geprüft ist (verified, nicht im Papierkorb)
 * und deren Aufnahme älter als die gewählte Frist ist ([PolderSchemaSql.FREE_UP_CANDIDATES]).
 *
 * Gelöscht wird über MediaStore-Anfragen, je nach Einstellung „endgültig löschen statt Papierkorb“
 * ([AppSettings.freeUpPermanent], Standard an): [MediaStore.createDeleteRequest] (endgültig, Speicher sofort frei;
 * auch auf Samsung nicht im Galerie-Papierkorb, siehe [LocalRemoval]) bzw. [MediaStore.createTrashRequest]
 * (System-Papierkorb, 30 Tage rückholbar, belegt so lange weiter Speicher). Unmittelbar vor jeder Anfrage wird die
 * Sicherheitsregel erneut geprüft ([checkedPlan]) – vor endgültigen Anfragen auf einem soeben mit dem Server
 * abgeglichenen Stand ([ServerStateRefresher]); ohne Serverstand wird nichts entfernt (auch nicht in den Papierkorb).
 * Bestandsinstallationen löschen bis zur Antwort auf die Rückfrage nur in den Papierkorb (`FreeUpPermanentConsent`,
 * Rückfrage in `FreeUpHost`). Die Anfrage muss eine Activity starten: Ist die App sichtbar,
 * startet die Oberfläche sie direkt ([pending] → `FreeUpHost`); mit „Medienverwaltung“ (MANAGE_MEDIA, Android 12+) ohne Rückfrage. Ohne sichtbare
 * App erscheint eine Benachrichtigung („N Originale (X GB) …“), deren Antippen die App öffnet und die Anfrage startet.
 *
 * Automatisch ([FreeUpAutoPolicy]): Mit „Zugriff auf alle Dateien“ und „endgültig löschen“ (Rückfrage beantwortet)
 * löscht die App direkt per [android.content.ContentResolver.delete] – im Hintergrund wie bei sichtbarer App, ohne
 * Systemdialog, nach derselben Prüfung ([checkedPlan]). Danach höchstens eine stille Info („X Originale (Y GB)
 * freigegeben“); was nicht direkt ging, fällt auf die MediaStore-Anfrage zurück. Die Aufforderung erscheint höchstens
 * alle 7 Tage ([FreeUpAutoPolicy.promptDue]).
 *
 * Nach dem Löschen entfernt der Löschabgleich des Scanners die lokale Zeile; die Cloud-Kopie bleibt unberührt und
 * die Medien erscheinen weiter als „Nur in Polder gespeichert“.
 */
@Singleton
class FreeUpManager @Inject constructor(
    @ApplicationContext private val context: Context,
    private val db: PolderDatabase,
    private val settings: SettingsRepository,
    private val scanner: MediaStoreScanner,
    private val opener: MediaOpener,
    private val serverState: ServerStateRefresher,
) {
    private val dao get() = db.localMediaDao()
    private val _pending = MutableStateFlow(false)

    /** Anstoß an die Oberfläche: jetzt freigeben (die Activity startet die MediaStore-Anfragen); bleibt bis [consume]. */
    val pending: StateFlow<Boolean> = _pending

    fun consume() {
        _pending.value = false
    }

    /** Grenze (Aufnahmezeit in ms) für die Einstellung; null = aus. */
    private fun cutoffFor(s: AppSettings, now: Long = System.currentTimeMillis()): Long? =
        if (s.freeUpAfterDays < 0) null else now - s.freeUpAfterDays * DAY_MILLIS

    /** Was jetzt freigegeben werden könnte (null = Einstellung aus). */
    suspend fun stats(): FreeUpStats? = withContext(Dispatchers.IO) {
        val s = settings.current()
        val cutoff = cutoffFor(s) ?: return@withContext null
        dao.freeUpStats(cutoff, s.freeUpFavorites)
    }

    /**
     * Was jede Stufe (Tage, 0 = sofort) mit [includeFavorites] jetzt freigeben würde – für die Auswahl in den
     * Einstellungen. Nur bereits geprüft gesicherte Dateien; später gesicherte kommen hinzu.
     */
    suspend fun statsPerLevel(levels: List<Int>, includeFavorites: Boolean): Map<Int, FreeUpStats> =
        withContext(Dispatchers.IO) {
            val now = System.currentTimeMillis()
            levels.filter { it >= 0 }.associateWith { days -> dao.freeUpStats(now - days * DAY_MILLIS, includeFavorites) }
        }

    /** Nächster Stapel (≤ 500), ohne schon angefragte Dateien. */
    suspend fun nextBatch(exclude: Set<Long>): List<FreeUpCandidate> = withContext(Dispatchers.IO) {
        val s = settings.current()
        val cutoff = cutoffFor(s) ?: return@withContext emptyList()
        dao.freeUpCandidates(cutoff, s.freeUpFavorites, BATCH + exclude.size)
            .filter { it.mediastoreId !in exclude }
            .take(BATCH)
    }

    /**
     * Sicherheitsprüfung für einen Stapel (≤ [BATCH]) unmittelbar vor dem Entfernen – gemeinsam für MediaStore-Anfrage
     * und Direktlöschen: geprüfte Cloud-Kopie, nicht im Cloud-Papierkorb, unverändert (`verifiedLocalIds`); endgültig
     * oder Papierkorb nach [AppSettings.freeUpPermanent] ([LocalRemovalPolicy.forFreeUp]); endgültig erst nach frischem
     * Abgleich mit dem Server ([ServerStateRefresher]), sonst [FreeUpPlan.ServerUnavailable]
     * ([LocalRemovalPolicy.planFreeUp]). Nur die Dateien aus [FreeUpPlan.Remove] dürfen entfernt werden.
     */
    private suspend fun checkedPlan(batch: List<FreeUpCandidate>, s: AppSettings): FreeUpPlan<FreeUpCandidate> {
        val removal = LocalRemovalPolicy.forFreeUp(s.freeUpPermanent)
        // Endgültig: zuerst den Serverstand holen (/sync/changes), damit die Prüfung nicht auf veraltetem Stand läuft
        val serverFresh = removal == LocalRemoval.DELETE && serverState.refresh()
        val ids = batch.map { it.mediastoreId }
        val safe = dao.verifiedLocalIds(ids)
        return when (val plan = LocalRemovalPolicy.planFreeUp(ids, removal, safe, serverFresh, BATCH)) {
            FreeUpPlan.ServerUnavailable -> FreeUpPlan.ServerUnavailable
            FreeUpPlan.NothingSafe -> FreeUpPlan.NothingSafe
            is FreeUpPlan.Remove -> {
                val byId = batch.associateBy { it.mediastoreId }
                val items = plan.ids.mapNotNull { byId[it] }
                if (items.isEmpty()) FreeUpPlan.NothingSafe else FreeUpPlan.Remove(plan.removal, items)
            }
        }
    }

    /**
     * Für die sichtbare App (`FreeUpHost`): einen Stapel geprüft entfernen ([checkedPlan]). Ist automatisches Löschen
     * möglich ([FreeUpAutoPolicy.canDeleteDirectly]), wird direkt gelöscht ([FreeUpRequest.Removed], der Rest ggf. als
     * Anfrage); sonst die MediaStore-Anfrage ([FreeUpRequest.Launch]) – endgültig oder Papierkorb.
     */
    suspend fun removalRequest(batch: List<FreeUpCandidate>): FreeUpRequest = withContext(Dispatchers.IO) {
        val s = settings.current()
        when (val plan = checkedPlan(batch, s)) {
            FreeUpPlan.ServerUnavailable -> FreeUpRequest.Stop
            FreeUpPlan.NothingSafe -> FreeUpRequest.Skip
            is FreeUpPlan.Remove -> {
                val direct = plan.removal == LocalRemoval.DELETE &&
                    FreeUpAutoPolicy.canDeleteDirectly(s.freeUpPermanent, s.freeUpPermanentAsk, hasAllFilesAccess())
                if (direct) {
                    val result = deleteDirectly(plan.ids)
                    FreeUpRequest.Removed(
                        count = result.deleted.size,
                        bytes = result.deleted.sumOf { it.size },
                        rest = if (result.failed.isEmpty()) null else createRequest(LocalRemoval.DELETE, result.failed),
                    )
                } else {
                    FreeUpRequest.Launch(createRequest(plan.removal, plan.ids))
                }
            }
        }
    }

    private fun createRequest(removal: LocalRemoval, items: List<FreeUpCandidate>): IntentSender {
        val uris = items.map { Uri.parse(it.contentUri) }
        return when (removal) {
            // Endgültig: der MediaProvider löscht Datei und Zeile (kein System-/Samsung-Papierkorb)
            LocalRemoval.DELETE -> MediaStore.createDeleteRequest(context.contentResolver, uris).intentSender
            LocalRemoval.TRASH -> MediaStore.createTrashRequest(context.contentResolver, uris, true).intentSender
        }
    }

    /** Ergebnis von [deleteDirectly]: gelöscht bzw. nicht erlaubt (→ MediaStore-Anfrage). */
    private class DirectResult(val deleted: List<FreeUpCandidate>, val failed: List<FreeUpCandidate>)

    /**
     * Endgültig ohne Rückfrage löschen – nur für soeben geprüfte Dateien ([checkedPlan]) und nur mit „Zugriff auf alle
     * Dateien“ (der MediaProvider erlaubt einem Speicher-Manager das Löschen auch fremder Einträge, ohne IntentSender).
     * Je URI einzeln: Eine SecurityException (auch RecoverableSecurityException) oder ein Eintrag, der danach noch da
     * ist, kommt in [DirectResult.failed]; ein schon verschwundener Eintrag entfällt (der Löschabgleich räumt die
     * lokale Zeile auf). Blockierend (auf [Dispatchers.IO] rufen).
     */
    private fun deleteDirectly(items: List<FreeUpCandidate>): DirectResult {
        val deleted = ArrayList<FreeUpCandidate>()
        val failed = ArrayList<FreeUpCandidate>()
        val resolver = context.contentResolver
        for (item in items) {
            val uri = Uri.parse(item.contentUri)
            val count = try {
                resolver.delete(uri, null, null)
            } catch (e: SecurityException) {
                Log.w(TAG, "Direktlöschen nicht erlaubt: ${e.message}")
                -1
            } catch (e: Exception) {
                Log.w(TAG, "Direktlöschen fehlgeschlagen: ${e.message}")
                -1
            }
            when {
                count > 0 -> deleted.add(item)
                count < 0 || stillExists(uri) -> failed.add(item)
                else -> Unit // nichts gelöscht, Eintrag aber schon weg
            }
        }
        return DirectResult(deleted, failed)
    }

    /** Gibt es den MediaStore-Eintrag noch? Im Zweifel ja (dann fällt er auf die Anfrage zurück). */
    private fun stillExists(uri: Uri): Boolean = try {
        context.contentResolver.query(uri, arrayOf(MediaStore.MediaColumns._ID), null, null, null)
            ?.use { it.moveToFirst() } ?: false
    } catch (_: Exception) {
        true
    }

    /** „Zugriff auf alle Dateien“ (MANAGE_EXTERNAL_STORAGE) erteilt → automatisches Freigeben möglich. */
    fun hasAllFilesAccess(): Boolean = Environment.isExternalStorageManager()

    /** „Medienverwaltung“ erteilt → Android fragt beim Löschen nicht nach (Android 12+). */
    fun canManageMedia(): Boolean = Build.VERSION.SDK_INT >= Build.VERSION_CODES.S && MediaStore.canManageMedia(context)

    /** Nach einer Anfrage: Löschabgleich, damit die lokalen Zeilen verschwinden (Cloud-Kopie bleibt). */
    suspend fun afterRequest() {
        withTimeoutOrNull(60_000L) {
            runCatching { scanner.scan(full = false, checkDeleted = true) }
        }
        cancelNotification()
    }

    private fun appVisible(): Boolean =
        ProcessLifecycleOwner.get().lifecycle.currentState.isAtLeast(Lifecycle.State.STARTED)

    /**
     * Prüflauf (Worker): gibt es Kandidaten, startet die sichtbare App das Freigeben sofort; sonst wird – wenn möglich
     * ([FreeUpAutoPolicy.decide]) – im Hintergrund direkt gelöscht (danach stille Info), andernfalls erscheint die
     * Aufforderung (höchstens alle 7 Tage). Rückgabe = Anzahl der Kandidaten.
     */
    suspend fun check(): Int {
        if (!opener.hasMediaPermission()) return 0
        val stats = stats() ?: run {
            cancelNotification()
            return 0
        }
        val s = settings.current()
        val visible = withContext(Dispatchers.Main) { appVisible() }
        val direct = FreeUpAutoPolicy.canDeleteDirectly(s.freeUpPermanent, s.freeUpPermanentAsk, hasAllFilesAccess())
        when (FreeUpAutoPolicy.decide(stats.itemCount, visible, direct)) {
            FreeUpAutoPolicy.Action.NOTHING -> cancelNotification()
            FreeUpAutoPolicy.Action.RUN_IN_APP -> _pending.value = true
            FreeUpAutoPolicy.Action.DELETE_IN_BACKGROUND -> {
                val result = runInBackground()
                if (result.deleted > 0) {
                    afterRequest()
                    notifyFreed(result.deleted, result.bytes)
                }
                val remaining = stats()
                if (remaining != null && FreeUpAutoPolicy.promptAfterBackground(result.failed, remaining.itemCount)) {
                    promptIfDue(remaining)
                }
            }
            FreeUpAutoPolicy.Action.PROMPT -> promptIfDue(stats)
        }
        return stats.itemCount
    }

    /** Ergebnis von [runInBackground]. */
    private class BackgroundResult(val deleted: Int, val bytes: Long, val failed: Int)

    /**
     * Im Hintergrund direkt löschen: je Stapel (≤ [BATCH], höchstens [MAX_BATCHES]) unmittelbar davor geprüft
     * ([checkedPlan], also je Stapel frischer Serverabgleich) und nur, solange die Voraussetzungen gelten. Ohne
     * Serverstand endet der Durchgang, ohne etwas zu löschen (nächster Lauf).
     */
    private suspend fun runInBackground(): BackgroundResult = withContext(Dispatchers.IO) {
        val requested = HashSet<Long>()
        var deleted = 0
        var bytes = 0L
        var failed = 0
        for (round in 0 until MAX_BATCHES) {
            val batch = nextBatch(requested)
            if (batch.isEmpty()) break
            requested.addAll(batch.map { it.mediastoreId })
            val s = settings.current()
            if (!FreeUpAutoPolicy.canDeleteDirectly(s.freeUpPermanent, s.freeUpPermanentAsk, hasAllFilesAccess())) {
                // Inzwischen entzogen oder umgestellt → Rest über die Aufforderung
                failed += batch.size
                break
            }
            when (val plan = checkedPlan(batch, s)) {
                FreeUpPlan.ServerUnavailable -> break
                FreeUpPlan.NothingSafe -> continue
                is FreeUpPlan.Remove -> {
                    if (plan.removal != LocalRemoval.DELETE) {
                        failed += plan.ids.size
                        break
                    }
                    val result = deleteDirectly(plan.ids)
                    deleted += result.deleted.size
                    bytes += result.deleted.sumOf { it.size }
                    failed += result.failed.size
                }
            }
        }
        BackgroundResult(deleted, bytes, failed)
    }

    /** Aus der Oberfläche (Einstellung geändert, Benachrichtigung angetippt): jetzt freigeben. */
    fun requestNow() {
        _pending.value = true
    }

    /** Aufforderung zeigen, höchstens alle 7 Tage ([FreeUpAutoPolicy.promptDue]). */
    private suspend fun promptIfDue(stats: FreeUpStats) {
        val now = System.currentTimeMillis()
        if (!FreeUpAutoPolicy.promptDue(settings.freeUpPromptAt(), now)) return
        val s = settings.current()
        val status = FreeUpAutoPolicy.status(s.freeUpPermanent, s.freeUpPermanentAsk, hasAllFilesAccess())
        if (notifyPrompt(stats, status)) settings.setFreeUpPromptAt(now)
    }

    private fun canNotify(): Boolean =
        Build.VERSION.SDK_INT < Build.VERSION_CODES.TIRAMISU ||
            context.checkSelfPermission(Manifest.permission.POST_NOTIFICATIONS) == PackageManager.PERMISSION_GRANTED

    /** Aufforderung „N Originale (X GB) können entfernt werden“ samt Hinweis, wie es automatisch ginge. */
    @SuppressLint("MissingPermission")
    private fun notifyPrompt(stats: FreeUpStats, status: FreeUpAutoPolicy.Status): Boolean {
        if (!canNotify()) return false
        val count = context.resources.getQuantityString(
            R.plurals.free_up_notification_text,
            stats.itemCount,
            stats.itemCount,
            formatBytes(stats.totalBytes),
        )
        val hint = when (status) {
            FreeUpAutoPolicy.Status.ACTIVE -> null // automatisch möglich, aber nicht alles ging direkt
            FreeUpAutoPolicy.Status.NEEDS_ALL_FILES -> R.string.free_up_notification_hint_all_files
            FreeUpAutoPolicy.Status.NEEDS_PERMANENT -> R.string.free_up_notification_hint_permanent
            FreeUpAutoPolicy.Status.NEEDS_BOTH -> R.string.free_up_notification_hint_both
        }
        val text = if (hint == null) count else count + " " + context.getString(hint)
        val notification = NotificationCompat.Builder(context, NotificationChannels.BACKUP)
            .setSmallIcon(R.drawable.ic_stat_polder)
            .setContentTitle(context.getString(R.string.free_up_notification_title))
            .setContentText(text)
            .setStyle(NotificationCompat.BigTextStyle().bigText(text))
            .setAutoCancel(true)
            .setContentIntent(MainActivity.freeUpPendingIntent(context))
            .build()
        NotificationManagerCompat.from(context).notify(NotificationChannels.ID_FREE_UP, notification)
        return true
    }

    /** Stille Info nach automatischem Freigeben: „X Originale (Y GB) freigegeben“ (eigener Kanal, ohne Ton). */
    @SuppressLint("MissingPermission")
    private fun notifyFreed(count: Int, bytes: Long) {
        if (!canNotify()) return
        val text = context.resources.getQuantityString(R.plurals.free_up_done_text, count, count, formatBytes(bytes))
        val open = PendingIntent.getActivity(
            context,
            REQUEST_OPEN,
            Intent(context, MainActivity::class.java)
                .setAction(Intent.ACTION_MAIN)
                .addFlags(Intent.FLAG_ACTIVITY_NEW_TASK or Intent.FLAG_ACTIVITY_SINGLE_TOP),
            PendingIntent.FLAG_IMMUTABLE or PendingIntent.FLAG_UPDATE_CURRENT,
        )
        val notification = NotificationCompat.Builder(context, NotificationChannels.FREE_UP)
            .setSmallIcon(R.drawable.ic_stat_polder)
            .setContentTitle(context.getString(R.string.free_up_done_title))
            .setContentText(text)
            .setStyle(NotificationCompat.BigTextStyle().bigText(text))
            .setPriority(NotificationCompat.PRIORITY_MIN)
            .setCategory(NotificationCompat.CATEGORY_STATUS)
            .setSilent(true)
            .setOnlyAlertOnce(true)
            .setAutoCancel(true)
            .setContentIntent(open)
            .build()
        NotificationManagerCompat.from(context).notify(NotificationChannels.ID_FREE_UP_DONE, notification)
    }

    private fun cancelNotification() {
        context.getSystemService(NotificationManager::class.java)?.cancel(NotificationChannels.ID_FREE_UP)
    }

    companion object {
        const val BATCH = LocalRemovalPolicy.MAX_BATCH

        /** Höchstens so viele Stapel je Durchgang (Oberfläche und Hintergrund). */
        const val MAX_BATCHES = 20
        private const val DAY_MILLIS = 86_400_000L
        private const val TAG = "FreeUpManager"

        /** RequestCode der stillen Info (öffnet die App); verschieden von denen in [MainActivity]. */
        private const val REQUEST_OPEN = 1105
    }
}
