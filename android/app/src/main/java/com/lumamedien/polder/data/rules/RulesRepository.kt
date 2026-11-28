package com.lumamedien.polder.data.rules

import android.util.Log
import androidx.room.withTransaction
import com.lumamedien.polder.data.db.KvKeys
import com.lumamedien.polder.data.db.KvStore
import com.lumamedien.polder.data.db.LocalMediaEntity
import com.lumamedien.polder.data.db.PolderDatabase
import com.lumamedien.polder.data.db.SourceRuleEntity
import com.lumamedien.polder.data.media.MediaMapper
import com.lumamedien.polder.data.model.CategoryRef
import com.lumamedien.polder.data.remote.ApiClient
import kotlinx.coroutines.sync.Mutex
import kotlinx.coroutines.sync.withLock
import javax.inject.Inject
import javax.inject.Singleton

/**
 * Hält die Herkunfts-Regeln (Server, sonst eingebaute Startregeln) und berechnet Kategorien neu.
 */
@Singleton
class RulesRepository @Inject constructor(
    private val db: PolderDatabase,
    private val kv: KvStore,
    private val apiClient: ApiClient,
) {
    @Volatile private var cached: SourceRuleEngine? = null
    private val recomputeMutex = Mutex()

    suspend fun engine(): SourceRuleEngine {
        cached?.let { return it }
        val stored = db.ruleDao().all()
        val rules = if (stored.isEmpty()) {
            DefaultSourceRules.RULES
        } else {
            stored.map { SourceRule(it.priority, it.categoryKey, it.label, it.field, it.pattern) }
        }
        return SourceRuleEngine(rules) { rule, reason ->
            // Verworfene Server-Regel melden (ohne Medieninhalte; Muster/Feld stammen vom Server)
            Log.w(TAG, "Herkunftsregel verworfen ($reason): priority=${rule.priority} key=${rule.categoryKey} field=${rule.field} pattern=${rule.pattern}")
        }.also { cached = it }
    }

    suspend fun currentVersion(): String = kv.get(KvKeys.RULES_VERSION) ?: DefaultSourceRules.VERSION

    /** Kategorie einer lokalen Datei (origin = device, Felder aus MediaStore). */
    fun categorizeLocal(engine: SourceRuleEngine, e: LocalMediaEntity): CategoryRef =
        categorizeLocal(engine, e.relativePath, e.bucketDisplayName, e.ownerPackageName, e.displayName)

    fun categorizeLocal(
        engine: SourceRuleEngine,
        relativePath: String?,
        bucketDisplayName: String?,
        ownerPackageName: String?,
        displayName: String?,
    ): CategoryRef = engine.categorize(
        listOf(
            SourceFacts(
                origin = "device",
                ownerPackageName = ownerPackageName,
                relativePath = relativePath,
                bucketDisplayName = bucketDisplayName,
                originalFilename = displayName,
                isPrimary = true,
            ),
        ),
    )

    /** Lädt GET /source-rules, falls [serverVersion] abweicht (oder null = immer). true = geändert. */
    suspend fun refreshIfChanged(serverVersion: String?): Boolean {
        if (serverVersion != null && serverVersion == kv.get(KvKeys.RULES_VERSION)) return false
        val response = apiClient.call { sourceRules() }
        db.ruleDao().replaceAll(
            response.rules.map { SourceRuleEntity(priority = it.priority, categoryKey = it.categoryKey, label = it.label, field = it.field, pattern = it.pattern) },
        )
        kv.put(KvKeys.RULES_VERSION, response.version)
        cached = null
        return true
    }

    /** Kategorien neu berechnen, wenn die angewandte Regelversion veraltet ist (in Batches). */
    suspend fun recomputeIfNeeded() {
        val version = currentVersion()
        if (kv.get(KvKeys.RULES_APPLIED_VERSION) == version) return
        recomputeAll()
        kv.put(KvKeys.RULES_APPLIED_VERSION, version)
    }

    suspend fun recomputeAll() = recomputeMutex.withLock {
        val engine = engine()
        val cloudDao = db.cloudMediaDao()
        var after = ""
        while (true) {
            val rows = cloudDao.categoriesAfter(after, BATCH)
            if (rows.isEmpty()) break
            val sources = cloudDao.sourcesOfMany(rows.map { it.id }).groupBy { it.mediaId }
            // Nur Änderungen schreiben: unveränderte Batches lösen keine Transaktion/Invalidierung aus (N7)
            val changed = rows.mapNotNull { row ->
                val cat = engine.categorize(sources[row.id].orEmpty().sortedBy { it.position }.map { MediaMapper.sourceFacts(it) })
                if (cat.key != row.categoryKey || cat.label != row.categoryLabel) Triple(row.id, cat.key, cat.label) else null
            }
            if (changed.isNotEmpty()) {
                db.withTransaction {
                    for ((id, key, label) in changed) cloudDao.updateCategory(id, key, label)
                }
            }
            after = rows.last().id
        }
        val localDao = db.localMediaDao()
        var afterLocal = -1L
        while (true) {
            val page = localDao.pageAfter(afterLocal, BATCH)
            if (page.isEmpty()) break
            db.withTransaction {
                for (e in page) {
                    val cat = categorizeLocal(engine, e)
                    if (cat.key != e.categoryKey || cat.label != e.categoryLabel) {
                        localDao.updateCategory(e.mediastoreId, cat.key, cat.label)
                    }
                }
            }
            afterLocal = page.last().mediastoreId
        }
    }

    companion object {
        private const val BATCH = 400
        private const val TAG = "RulesRepository"
    }
}
