package com.lumamedien.polder.util

import org.junit.Assert.assertEquals
import org.junit.Assert.assertFalse
import org.junit.Assert.assertNull
import org.junit.Assert.assertTrue
import org.junit.Test
import java.time.Instant
import java.time.ZoneId

class MediaTimeTest {

    private val berlin = ZoneId.of("Europe/Berlin")
    private fun utc(iso: String) = Instant.parse(iso).toEpochMilli()

    @Test
    fun parseIsoVariants() {
        assertEquals(utc("2024-05-01T08:00:00Z"), MediaTime.parseIso("2024-05-01T08:00:00Z"))
        assertEquals(utc("2024-05-01T08:00:00Z"), MediaTime.parseIso("2024-05-01T10:00:00+02:00"))
        assertEquals(utc("2024-05-01T08:00:00.123Z"), MediaTime.parseIso("2024-05-01T08:00:00.123Z"))
        assertEquals(utc("2024-05-01T08:00:00Z"), MediaTime.parseIso("2024-05-01T08:00:00"))
        assertNull(MediaTime.parseIso(null))
        assertNull(MediaTime.parseIso("…"))
    }

    @Test
    fun formatIsoIsSecondPrecision() {
        assertEquals("2024-05-01T08:00:00Z", MediaTime.formatIso(utc("2024-05-01T08:00:00.999Z")))
    }

    @Test
    fun localMillisWithOffset() {
        val t = utc("2024-05-01T23:30:00Z")
        val local = MediaTime.localMillis(t, 120, berlin)
        // Ortszeit 01:30 am 2. Mai
        assertEquals(utc("2024-05-02T01:30:00Z"), local)
        assertEquals(java.time.LocalDate.of(2024, 5, 2).toEpochDay(), MediaTime.epochDay(local))
    }

    @Test
    fun localMillisWithoutOffsetUsesZone() {
        val winter = utc("2024-01-15T12:00:00Z")
        assertEquals(utc("2024-01-15T13:00:00Z"), MediaTime.localMillis(winter, null, berlin))
        val summer = utc("2024-07-15T12:00:00Z")
        assertEquals(utc("2024-07-15T14:00:00Z"), MediaTime.localMillis(summer, null, berlin))
    }

    @Test
    fun epochDayBeforeEpochFloors() {
        assertEquals(-1L, MediaTime.epochDay(-1L))
    }

    @Test
    fun periodLikeServer() {
        // Mit Offset: Ortszeit entscheidet
        assertEquals("2024-06", MediaTime.period(utc("2024-05-31T23:30:00Z"), 120))
        // Ohne Offset: UTC
        assertEquals("2024-05", MediaTime.period(utc("2024-05-31T23:30:00Z"), null))
        assertEquals("1999-12", MediaTime.period(utc("1999-12-31T23:59:59Z"), null))
        // Negativer Offset
        assertEquals("2023-12", MediaTime.period(utc("2024-01-01T02:00:00Z"), -300))
    }

    @Test
    fun exifOffsets() {
        assertEquals(120, MediaTime.parseExifOffset("+02:00"))
        assertEquals(-330, MediaTime.parseExifOffset("-05:30"))
        assertEquals(60, MediaTime.parseExifOffset("+0100"))
        assertEquals(0, MediaTime.parseExifOffset("Z"))
        assertNull(MediaTime.parseExifOffset("   :  "))
        assertEquals(840, MediaTime.parseExifOffset("+14:00"))
        assertNull(MediaTime.parseExifOffset("+15:00"))
        assertNull(MediaTime.parseExifOffset("-14:30"))
        assertNull(MediaTime.parseExifOffset(null))
    }

    @Test
    fun exifDateWithOffset() {
        val t = MediaTime.parseExifDateTime("2024:05:01 10:00:00", "+02:00", berlin)!!
        assertEquals(utc("2024-05-01T08:00:00Z"), t.utcMillis)
        assertEquals(120, t.offsetMin)
    }

    @Test
    fun exifDateWithoutOffsetUsesZoneAndUnknownOffset() {
        val t = MediaTime.parseExifDateTime("2024:01:15 13:00:00", null, berlin)!!
        assertEquals(utc("2024-01-15T12:00:00Z"), t.utcMillis)
        assertNull(t.offsetMin)
    }

    @Test
    fun exifDateInvalid() {
        assertNull(MediaTime.parseExifDateTime("0000:00:00 00:00:00", null, berlin))
        assertNull(MediaTime.parseExifDateTime("    :  :     :  :  ", null, berlin))
        assertNull(MediaTime.parseExifDateTime("2024:13:45 10:00:00", null, berlin))
        assertNull(MediaTime.parseExifDateTime(null, null, berlin))
    }

    @Test
    fun videoDates() {
        assertEquals(utc("2024-05-01T08:00:00Z"), MediaTime.parseVideoDate("20240501T080000.000Z"))
        assertEquals(utc("2024-05-01T08:00:00.500Z"), MediaTime.parseVideoDate("20240501T080000.5Z"))
        assertEquals(utc("2024-05-01T08:00:00Z"), MediaTime.parseVideoDate("20240501T080000Z"))
        assertNull(MediaTime.parseVideoDate("19040101T000000.000Z"))
        assertNull(MediaTime.parseVideoDate(""))
    }

    @Test
    fun iso6709() {
        val loc = MediaTime.parseIso6709("+48.1000+011.5000/")!!
        assertEquals(48.1, loc.first, 1e-9)
        assertEquals(11.5, loc.second, 1e-9)
        assertNull(loc.third)
        val withAlt = MediaTime.parseIso6709("-33.8688+151.2093+058.000/")!!
        assertEquals(-33.8688, withAlt.first, 1e-9)
        assertEquals(58.0, withAlt.third!!, 1e-9)
        assertNull(MediaTime.parseIso6709("+99.0+000.0/"))
        assertNull(MediaTime.parseIso6709(null))
    }

    @Test
    fun mediaTypes() {
        assertEquals("cr3", MediaTypes.ext("IMG_0001.CR3"))
        assertTrue(MediaTypes.isRaw("CR3"))
        assertTrue(MediaTypes.needsLargePreview("heic", "image/heic"))
        assertTrue(MediaTypes.needsLargePreview("jpg", "image/heif"))
        assertTrue(MediaTypes.needsLargePreview("nef", null))
        assertFalse(MediaTypes.needsLargePreview("jpg", "image/jpeg"))
        assertEquals("", MediaTypes.ext("noext"))
        assertTrue(MediaTypes.isDng("DNG", null))
    }
}
