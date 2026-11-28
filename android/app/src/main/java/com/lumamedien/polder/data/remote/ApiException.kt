package com.lumamedien.polder.data.remote

import kotlinx.serialization.json.Json
import kotlinx.serialization.json.JsonElement
import kotlinx.serialization.json.JsonObject
import kotlinx.serialization.json.JsonPrimitive
import kotlinx.serialization.json.contentOrNull
import kotlinx.serialization.json.longOrNull

/**
 * Fehler des Servers gemäß Fehlertabelle in API.md.
 * [extra] enthält zusätzliche Felder (z. B. "offset" bei offset_mismatch, "fields" bei validation_failed).
 */
class ApiException(
    val code: String,
    val httpStatus: Int,
    override val message: String,
    val extra: JsonObject? = null,
    /** Aus dem Header Retry-After (Sekunden), falls vorhanden. */
    val retryAfterSeconds: Long? = null,
) : Exception("$httpStatus $code: $message") {

    /** Server-Offset bei 409 offset_mismatch. */
    val serverOffset: Long?
        get() = (extra?.get("offset") as? JsonPrimitive)?.longOrNull

    /** Feldfehler bei 422 validation_failed. */
    val fieldErrors: Map<String, String>
        get() {
            val fields = extra?.get("fields") as? JsonObject ?: return emptyMap()
            return fields.mapValues { (_, v) -> (v as? JsonPrimitive)?.contentOrNull ?: v.toString() }
        }

    /** Später erneut versuchen (Speicher/Box/Rate-Limit). */
    val isTransient: Boolean
        get() = httpStatus == 503 || httpStatus == 507 || httpStatus == 429 || httpStatus >= 500

    companion object {
        const val BAD_REQUEST = "bad_request"
        const val UNAUTHORIZED = "unauthorized"
        const val INVALID_GOOGLE_TOKEN = "invalid_google_token"
        const val ACCOUNT_PENDING = "account_pending"
        const val ACCOUNT_BLOCKED = "account_blocked"

        /** 403 ohne (bekannten) Code im Body – App-intern, kein Server-Code. */
        const val FORBIDDEN = "forbidden"
        const val NOT_FOUND = "not_found"
        const val OFFSET_MISMATCH = "offset_mismatch"
        const val UPLOAD_INCOMPLETE = "upload_incomplete"
        const val CONFLICT = "conflict"

        /** 409: Sync-Cursor ungültig/aus der Zukunft → Cursor verwerfen, Erstsync. */
        const val CURSOR_INVALID = "cursor_invalid"
        const val PAYLOAD_TOO_LARGE = "payload_too_large"
        const val VALIDATION_FAILED = "validation_failed"
        const val HASH_MISMATCH = "hash_mismatch"
        const val RATE_LIMITED = "rate_limited"
        const val STORAGE_UNAVAILABLE = "storage_unavailable"
        const val INSUFFICIENT_STORAGE = "insufficient_storage"
        const val INTERNAL = "internal"

        /** 403: Backups durchsuchen – zuerst `POST /backup/unlock` mit dem Backup-Passwort. */
        const val BACKUP_LOCKED = "backup_locked"

        /** 403: Backup-Passwort falsch. */
        const val BACKUP_PASSWORD_WRONG = "backup_password_wrong"

        /** 409: Dateien – Name im Ordner schon vergeben. */
        const val NAME_EXISTS = "name_exists"
    }
}

/** Reine Auswertung eines Fehler-Bodys (unit-getestet). */
object ApiErrorParser {
    private val json = Json { ignoreUnknownKeys = true; isLenient = true }

    /** Standard-Code je HTTP-Status, falls der Body keinen liefert. */
    fun defaultCode(status: Int): String = when (status) {
        400 -> ApiException.BAD_REQUEST
        401 -> ApiException.UNAUTHORIZED
        // Nur ein ausdrückliches account_blocked/account_pending im Body sperrt (z. B. kein HTML-403 eines Proxys)
        403 -> ApiException.FORBIDDEN
        404 -> ApiException.NOT_FOUND
        409 -> ApiException.CONFLICT
        413 -> ApiException.PAYLOAD_TOO_LARGE
        422 -> ApiException.VALIDATION_FAILED
        429 -> ApiException.RATE_LIMITED
        503 -> ApiException.STORAGE_UNAVAILABLE
        507 -> ApiException.INSUFFICIENT_STORAGE
        else -> ApiException.INTERNAL
    }

    /**
     * Body `{ "error": { "code", "message", … }, … }` → [ApiException].
     * Zusatzfelder werden aus dem error-Objekt UND der Wurzel zusammengeführt (Server-Variante egal).
     */
    fun parse(status: Int, body: String?, retryAfterHeader: String? = null): ApiException {
        val retryAfter = retryAfterHeader?.trim()?.toLongOrNull()
        var code = defaultCode(status)
        var message = "HTTP $status"
        var extra: JsonObject? = null
        if (!body.isNullOrBlank()) {
            val root: JsonElement? = try {
                json.parseToJsonElement(body)
            } catch (_: Exception) {
                null
            }
            val rootObj = root as? JsonObject
            if (rootObj != null) {
                val err = rootObj["error"] as? JsonObject
                if (err != null) {
                    (err["code"] as? JsonPrimitive)?.contentOrNull?.let { code = it }
                    (err["message"] as? JsonPrimitive)?.contentOrNull?.let { message = it }
                }
                val merged = LinkedHashMap<String, JsonElement>()
                rootObj.forEach { (k, v) -> if (k != "error") merged[k] = v }
                err?.forEach { (k, v) -> if (k != "code" && k != "message") merged[k] = v }
                if (merged.isNotEmpty()) extra = JsonObject(merged)
            }
        }
        return ApiException(code, status, message, extra, retryAfter)
    }
}
