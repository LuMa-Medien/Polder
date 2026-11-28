package com.lumamedien.polder.util

import org.junit.Assert.assertEquals
import org.junit.Test

class TextShorteningTest {
    @Test
    fun kurzeTexteBleiben() {
        assertEquals("a.jpg", middleEllipsis("a.jpg", 10))
    }

    @Test
    fun langeTexteWerdenInDerMitteGekuerzt() {
        val out = middleEllipsis("IMG_20261016_123456789_HDR.jpg", 15)
        assertEquals(15, out.length)
        assertEquals("IMG_202…HDR.jpg", out)
    }
}
