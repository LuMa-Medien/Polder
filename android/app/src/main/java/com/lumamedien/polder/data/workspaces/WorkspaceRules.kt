package com.lumamedien.polder.data.workspaces

import com.lumamedien.polder.util.ByteFormat
import com.lumamedien.polder.util.MediaTime
import kotlinx.serialization.json.JsonNull
import kotlinx.serialization.json.JsonObject
import kotlinx.serialization.json.JsonPrimitive
import kotlinx.serialization.json.buildJsonObject
import kotlinx.serialization.json.put
import java.time.Instant
import java.time.LocalDate
import java.time.LocalTime
import java.time.ZoneId
import java.time.ZoneOffset

/** Fehler einer Eingabe (Name, Bezeichnung, Passwort) – die Oberfläche macht daraus einen Text. */
enum class InputProblem { EMPTY, TOO_LONG, TOO_SHORT, CONTROL_CHARS }

/**
 * Regeln der Workspace-Verwaltung nach docs/API.md (rein, unit-getestet): Namen und Bezeichnungen 1…100 Zeichen ohne
 * Steuerzeichen, Passwort 8…200 Zeichen, max. Dateigröße 1 MiB … 50 GiB (Standard 5 GiB), Ablauf in der Zukunft.
 */
object WorkspaceRules {
    const val MAX_NAME_LENGTH = 100
    const val MIN_PASSWORD_LENGTH = 8
    const val MAX_PASSWORD_LENGTH = 200

    private const val MIB = 1024L * 1024L
    private const val GIB = 1024L * MIB

    const val MIN_FILE_BYTES = MIB
    const val MAX_FILE_BYTES = 50 * GIB
    const val DEFAULT_MAX_FILE_BYTES = 5 * GIB

    /** Auswahl „max. Dateigröße“: 100 MB · 1 GB · 5 GB · 10 GB · 50 GB (binär, wie der Standard 5368709120). */
    val MAX_FILE_SIZE_OPTIONS: List<Long> = listOf(100 * MIB, 1 * GIB, 5 * GIB, 10 * GIB, 50 * GIB)

    /** Name eines Workspace bzw. Bezeichnung eines Links (getrimmt prüfen); null = in Ordnung. */
    fun checkName(value: String): InputProblem? {
        val text = value.trim()
        return when {
            text.isEmpty() -> InputProblem.EMPTY
            text.codePointCount(0, text.length) > MAX_NAME_LENGTH -> InputProblem.TOO_LONG
            text.any { Character.getType(it) == Character.CONTROL.toInt() } -> InputProblem.CONTROL_CHARS
            else -> null
        }
    }

    /** Passwort eines Links (nicht getrimmt – Leerzeichen zählen mit); null = in Ordnung. */
    fun checkPassword(value: String): InputProblem? {
        val length = value.codePointCount(0, value.length)
        return when {
            value.isEmpty() -> InputProblem.EMPTY
            length < MIN_PASSWORD_LENGTH -> InputProblem.TOO_SHORT
            length > MAX_PASSWORD_LENGTH -> InputProblem.TOO_LONG
            else -> null
        }
    }

    /** Mindestens eines von Hochladen/Ansehen muss erlaubt sein. */
    fun isValidAccess(canUpload: Boolean, canView: Boolean): Boolean = canUpload || canView

    fun isValidMaxFileBytes(bytes: Long): Boolean = bytes in MIN_FILE_BYTES..MAX_FILE_BYTES

    /** Ablauf muss in der Zukunft liegen (sonst `422`). */
    fun isValidExpiry(expiresAt: Long, now: Long): Boolean = expiresAt > now

    /** „100 MB“, „5 GB“ für glatte Werte, sonst „2,5 GB“ ([ByteFormat]). */
    fun sizeLabel(bytes: Long): String = when {
        bytes >= GIB && bytes % GIB == 0L -> "${bytes / GIB} GB"
        bytes >= MIB && bytes < GIB && bytes % MIB == 0L -> "${bytes / MIB} MB"
        else -> ByteFormat.size(bytes)
    }

    // ---- Ablaufdatum aus der Datumsauswahl ----

    /**
     * Der Material-Datumsauswähler liefert Mitternacht UTC des gewählten Tages. Ein Link gilt bis zum Ende dieses
     * Tages in der Zeitzone des Geräts (23:59:59) → UTC-Millis.
     */
    fun expiryFromPicker(pickerUtcMillis: Long, zone: ZoneId = ZoneId.systemDefault()): Long {
        val day = Instant.ofEpochMilli(pickerUtcMillis).atZone(ZoneOffset.UTC).toLocalDate()
        return day.atTime(LocalTime.of(23, 59, 59)).atZone(zone).toInstant().toEpochMilli()
    }

    /** Umgekehrt: gespeicherter Ablauf → Vorauswahl im Datumsauswähler (Mitternacht UTC des lokalen Tages). */
    fun pickerMillisFor(expiresAt: Long, zone: ZoneId = ZoneId.systemDefault()): Long {
        val day = Instant.ofEpochMilli(expiresAt).atZone(zone).toLocalDate()
        return day.atStartOfDay(ZoneOffset.UTC).toInstant().toEpochMilli()
    }

    /** Wählbar sind heute und spätere Tage (lokales Datum [today]). */
    fun isSelectableDay(pickerUtcMillis: Long, today: LocalDate): Boolean =
        !Instant.ofEpochMilli(pickerUtcMillis).atZone(ZoneOffset.UTC).toLocalDate().isBefore(today)
}

/**
 * Anfrage-Bodies mit ausdrücklichem `null` (der Json-Konverter der App lässt `null`-Felder von DTOs weg) – rein,
 * unit-getestet. Jede PATCH-Anfrage enthält nur die zu ändernden Felder.
 */
object WorkspaceBodies {

    /** `POST /workspaces`: [folderId] = null → neuer Ordner unter „/Workspaces/<name>“. */
    fun create(name: String, folderId: String?): JsonObject = buildJsonObject {
        put("name", name.trim())
        put("folderId", folderId?.let { JsonPrimitive(it) } ?: JsonNull)
    }

    fun rename(name: String): JsonObject = buildJsonObject { put("name", name.trim()) }

    fun linkLabel(label: String): JsonObject = buildJsonObject { put("label", label.trim()) }

    fun linkAccess(canUpload: Boolean, canView: Boolean): JsonObject = buildJsonObject {
        put("canUpload", canUpload)
        put("canView", canView)
    }

    /** [password] = null → Passwortschutz entfernen. */
    fun linkPassword(password: String?): JsonObject = buildJsonObject {
        put("password", password?.let { JsonPrimitive(it) } ?: JsonNull)
    }

    /** [expiresAt] (UTC-Millis) = null → läuft nie ab. */
    fun linkExpiry(expiresAt: Long?): JsonObject = buildJsonObject {
        put("expiresAt", expiresAt?.let { JsonPrimitive(MediaTime.formatIso(it)) } ?: JsonNull)
    }

    fun linkMaxFileBytes(bytes: Long): JsonObject = buildJsonObject { put("maxFileBytes", bytes) }

    fun linkAttribution(enabled: Boolean): JsonObject = buildJsonObject { put("attributionEnabled", enabled) }

    /**
     * Nutzungsrecht ein- oder ausschalten. Eingeschaltet geht [text] (normalisiert) immer mit. Beim Ausschalten wird
     * ein vorhandener Text unverändert mitgeschickt (er bleibt gespeichert und wird beim Wiedereinschalten
     * vorgeschlagen); ohne Text fehlt das Feld – ein ausdrückliches `null` wird nie gesendet.
     */
    fun linkUsageRights(enabled: Boolean, text: String?): JsonObject = buildJsonObject {
        put("usageRights", usageRights(enabled, text))
    }

    private fun usageRights(enabled: Boolean, text: String?): JsonObject = buildJsonObject {
        put("enabled", enabled)
        val value = text?.let { AttributionRules.normalizeText(it) }?.takeIf { it.isNotEmpty() }
        require(!enabled || value != null) { "Nutzungsrecht ohne Text" }
        value?.let { put("text", it) }
    }
}
