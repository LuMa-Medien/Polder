package com.lumamedien.polder.data.share

import org.junit.Assert.assertEquals
import org.junit.Test

class ShareMimeTest {

    @Test
    fun normalize() {
        assertEquals("image/jpeg", ShareMime.normalize("Image/JPEG", false))
        assertEquals("video/mp4", ShareMime.normalize("video/mp4; codecs=avc1", true))
        assertEquals("image/*", ShareMime.normalize(null, false))
        assertEquals("video/*", ShareMime.normalize("", true))
        assertEquals("video/*", ShareMime.normalize("application/octet-stream", true))
        assertEquals("image/*", ShareMime.normalize("jpeg", false))
        assertEquals("image/*", ShareMime.normalize("/", false))
    }

    @Test
    fun singleFileKeepsItsType() {
        assertEquals("image/png", ShareMime.commonOf(listOf("image/png" to false)))
    }

    @Test
    fun identicalTypes() {
        assertEquals("image/jpeg", ShareMime.commonOf(listOf("image/jpeg" to false, "image/jpeg" to false)))
    }

    @Test
    fun sameMajorGivesWildcard() {
        assertEquals("image/*", ShareMime.commonOf(listOf("image/jpeg" to false, "image/heic" to false)))
        assertEquals("video/*", ShareMime.commonOf(listOf("video/mp4" to true, null to true)))
    }

    @Test
    fun mixedGivesAll() {
        assertEquals("*/*", ShareMime.commonOf(listOf("image/jpeg" to false, "video/mp4" to true)))
    }

    @Test
    fun emptyGivesAll() {
        assertEquals("*/*", ShareMime.commonOf(emptyList()))
    }
}
