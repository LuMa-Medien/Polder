package com.lumamedien.polder.util

import org.junit.Assert.assertEquals
import org.junit.Test

class ByteFormatTest {

    @Test
    fun sizeUsesGermanDecimalComma() {
        assertEquals("0 B", ByteFormat.size(0))
        assertEquals("512 B", ByteFormat.size(512))
        assertEquals("1,0 KB", ByteFormat.size(1024))
        assertEquals("12,4 MB", ByteFormat.size((12.4 * 1024 * 1024).toLong()))
        assertEquals("1,5 GB", ByteFormat.size((1.5 * 1024 * 1024 * 1024).toLong()))
    }

    @Test
    fun negativeSizeIsZero() {
        assertEquals("0 B", ByteFormat.size(-5))
    }

    @Test
    fun progressSharesTheUnitOfTheTotal() {
        val mb = 1024L * 1024
        assertEquals("4,1 von 12,4 MB", ByteFormat.progress((4.1 * mb).toLong(), (12.4 * mb).toLong()))
        assertEquals("0,3 von 12,4 MB", ByteFormat.progress(300L * 1024, (12.4 * mb).toLong()))
        assertEquals("12,4 von 12,4 MB", ByteFormat.progress(100 * mb, (12.4 * mb).toLong()))
    }

    @Test
    fun progressWithSmallOrUnknownTotal() {
        assertEquals("100 von 900 B", ByteFormat.progress(100, 900))
        assertEquals("4,1 MB", ByteFormat.progress((4.1 * 1024 * 1024).toLong(), 0))
    }

    @Test
    fun speedAppendsPerSecond() {
        assertEquals("3,2 MB/s", ByteFormat.speed((3.2 * 1024 * 1024).toLong()))
        assertEquals("800 B/s", ByteFormat.speed(800))
    }

    @Test
    fun englishUsesDecimalPointAndOf() {
        val en = java.util.Locale.ENGLISH
        assertEquals("12.4 MB", ByteFormat.size((12.4 * 1024 * 1024).toLong(), en))
        assertEquals("4.1 of 12.4 MB", ByteFormat.progress((4.1 * 1024 * 1024).toLong(), (12.4 * 1024 * 1024).toLong(), en))
        assertEquals("100 of 900 B", ByteFormat.progress(100, 900, en))
        assertEquals("3.2 MB/s", ByteFormat.speed((3.2 * 1024 * 1024).toLong(), en))
    }
}
