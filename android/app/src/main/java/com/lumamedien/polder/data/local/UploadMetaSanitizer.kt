package com.lumamedien.polder.data.local

import com.lumamedien.polder.data.remote.dto.UploadMetaDto

/**
 * Begrenzt Metadaten vor dem Senden an POST /uploads auf gültige Bereiche (rein, unit-getestet).
 * Unplausible Werte (defekte EXIF/ISO-6709-Angaben) werden weggelassen statt die Datei mit
 * 422 validation_failed dauerhaft scheitern zu lassen.
 */
object UploadMetaSanitizer {
    const val MAX_OFFSET_MIN = 14 * 60
    const val MIN_ALTITUDE = -500.0
    const val MAX_ALTITUDE = 10_000.0

    fun sanitize(m: UploadMetaDto): UploadMetaDto {
        val lat = m.latitude?.takeIf { it.isFinite() && it in -90.0..90.0 }
        val lon = m.longitude?.takeIf { it.isFinite() && it in -180.0..180.0 }
        // Ort nur vollständig (beide Koordinaten gültig), Höhe nur mit Ort
        val hasPosition = lat != null && lon != null
        val alt = if (hasPosition) m.altitude?.takeIf { it.isFinite() && it in MIN_ALTITUDE..MAX_ALTITUDE } else null
        return m.copy(
            latitude = if (hasPosition) lat else null,
            longitude = if (hasPosition) lon else null,
            altitude = alt,
            takenAtOffsetMin = m.takenAtOffsetMin?.takeIf { it in -MAX_OFFSET_MIN..MAX_OFFSET_MIN },
            durationMs = m.durationMs?.takeIf { it >= 0 },
            width = m.width?.takeIf { it > 0 },
            height = m.height?.takeIf { it > 0 },
        )
    }

    /** Rückfall nach 422 validation_failed: nur Pflichtfelder und Aufnahmezeit. */
    fun minimal(m: UploadMetaDto): UploadMetaDto = UploadMetaDto(
        mediaType = m.mediaType,
        mimeType = m.mimeType,
        takenAt = m.takenAt,
    )
}
