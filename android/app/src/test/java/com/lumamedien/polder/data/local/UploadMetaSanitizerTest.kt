package com.lumamedien.polder.data.local

import com.lumamedien.polder.data.remote.dto.UploadMetaDto
import org.junit.Assert.assertEquals
import org.junit.Assert.assertNull
import org.junit.Test

class UploadMetaSanitizerTest {

    private fun meta(
        lat: Double? = 48.1,
        lon: Double? = 11.5,
        alt: Double? = 520.0,
        offset: Int? = 120,
        duration: Long? = 1000,
        width: Int? = 4000,
    ) = UploadMetaDto(
        mediaType = "image", mimeType = "image/jpeg", width = width, height = 3000, durationMs = duration,
        takenAt = "2024-05-01T08:00:00Z", takenAtOffsetMin = offset, takenAtSource = "exif",
        latitude = lat, longitude = lon, altitude = alt, isFavorite = true,
    )

    @Test
    fun validValuesStay() {
        assertEquals(meta(), UploadMetaSanitizer.sanitize(meta()))
        assertEquals(meta(lat = -90.0, lon = 180.0, alt = -500.0, offset = -840), UploadMetaSanitizer.sanitize(meta(lat = -90.0, lon = 180.0, alt = -500.0, offset = -840)))
    }

    @Test
    fun invalidPositionDropsWholeLocation() {
        val s = UploadMetaSanitizer.sanitize(meta(lat = 91.0))
        assertNull(s.latitude)
        assertNull(s.longitude)
        assertNull(s.altitude)
        assertNull(UploadMetaSanitizer.sanitize(meta(lon = Double.NaN)).latitude)
        assertNull(UploadMetaSanitizer.sanitize(meta(lon = -180.5)).longitude)
    }

    @Test
    fun outOfRangeFieldsAreOmitted() {
        assertNull(UploadMetaSanitizer.sanitize(meta(alt = 10_000.5)).altitude)
        assertEquals(48.1, UploadMetaSanitizer.sanitize(meta(alt = 10_000.5)).latitude!!, 0.0)
        assertNull(UploadMetaSanitizer.sanitize(meta(offset = 841)).takenAtOffsetMin)
        assertNull(UploadMetaSanitizer.sanitize(meta(duration = -1)).durationMs)
        assertNull(UploadMetaSanitizer.sanitize(meta(width = 0)).width)
    }

    @Test
    fun minimalKeepsOnlyRequiredFieldsAndTakenAt() {
        val m = UploadMetaSanitizer.minimal(meta())
        assertEquals(UploadMetaDto(mediaType = "image", mimeType = "image/jpeg", takenAt = "2024-05-01T08:00:00Z"), m)
    }
}
