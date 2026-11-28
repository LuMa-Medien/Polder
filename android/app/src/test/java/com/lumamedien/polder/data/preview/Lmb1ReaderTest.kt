package com.lumamedien.polder.data.preview

import org.junit.Assert.assertArrayEquals
import org.junit.Assert.assertEquals
import org.junit.Assert.assertNull
import org.junit.Assert.assertTrue
import org.junit.Assert.fail
import org.junit.Test
import java.io.ByteArrayInputStream
import java.io.ByteArrayOutputStream
import java.io.DataOutputStream
import java.io.IOException

class Lmb1ReaderTest {

    private fun bundle(vararg entries: Triple<String, Int, ByteArray>, magic: String = "LMB1"): ByteArray {
        val bos = ByteArrayOutputStream()
        val out = DataOutputStream(bos)
        out.write(magic.toByteArray(Charsets.US_ASCII))
        for ((id, variant, data) in entries) {
            out.write(Lmb1Reader.uuidBytes(id))
            out.writeByte(variant)
            out.writeInt(data.size)
            out.write(data)
        }
        out.flush()
        return bos.toByteArray()
    }

    @Test
    fun parsesEntriesInOrder() {
        val a = "0b4a1c2e-1111-4a2b-9c3d-000000000001"
        val b = "fe000000-0000-4000-8000-0000000000ff"
        val bytes = bundle(
            Triple(a, 0, byteArrayOf(1, 2, 3)),
            Triple(b, 1, ByteArray(70_000) { (it % 251).toByte() }),
        )
        val reader = Lmb1Reader(ByteArrayInputStream(bytes))
        val first = reader.next()!!
        assertEquals(a, first.mediaId)
        assertEquals(0, first.variant)
        assertTrue(first.isThumb)
        assertArrayEquals(byteArrayOf(1, 2, 3), first.data)
        val second = reader.next()!!
        assertEquals(b, second.mediaId)
        assertEquals(Lmb1Entry.VARIANT_LARGE, second.variant)
        assertEquals(70_000, second.data.size)
        assertEquals((69_999 % 251).toByte(), second.data[69_999])
        assertNull(reader.next())
    }

    @Test
    fun emptyBundleHasNoEntries() {
        val count = Lmb1Reader(ByteArrayInputStream(bundle())).forEachEntry { fail("keine Einträge erwartet") }
        assertEquals(0, count)
    }

    @Test
    fun forEachCountsEntries() {
        val id = "00000000-0000-0000-0000-000000000000"
        val bytes = bundle(Triple(id, 0, ByteArray(0)), Triple(id, 0, byteArrayOf(9)))
        val seen = ArrayList<Int>()
        val count = Lmb1Reader(ByteArrayInputStream(bytes)).forEachEntry { seen.add(it.data.size) }
        assertEquals(2, count)
        assertEquals(listOf(0, 1), seen)
    }

    @Test(expected = Lmb1FormatException::class)
    fun rejectsWrongMagic() {
        Lmb1Reader(ByteArrayInputStream(bundle(magic = "LMP1"))).next()
    }

    @Test
    fun truncatedEntryThrows() {
        val id = "12345678-1234-1234-1234-123456789abc"
        val full = bundle(Triple(id, 0, ByteArray(100)))
        val truncated = full.copyOf(full.size - 10)
        try {
            Lmb1Reader(ByteArrayInputStream(truncated)).next()
            fail("IOException erwartet")
        } catch (_: IOException) {
            // erwartet
        }
    }

    @Test(expected = Lmb1FormatException::class)
    fun rejectsOversizedEntry() {
        val id = "12345678-1234-1234-1234-123456789abc"
        Lmb1Reader(ByteArrayInputStream(bundle(Triple(id, 0, ByteArray(2048)))), maxEntryBytes = 1024).next()
    }

    @Test
    fun uuidRoundTrip() {
        val id = "3f9c0000-aaaa-4bbb-8ccc-0123456789ab"
        assertEquals(id, Lmb1Reader.uuidString(Lmb1Reader.uuidBytes(id)))
    }
}
