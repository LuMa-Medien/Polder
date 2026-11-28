package com.lumamedien.polder.core

import org.junit.Assert.assertEquals
import org.junit.Assert.assertNull
import org.junit.Test

class AppLanguageTest {
    @Test
    fun serverLocaleIsReadTolerantly() {
        assertEquals("de", AppLanguage.fromServer("de"))
        assertEquals("de", AppLanguage.fromServer("de-DE"))
        assertEquals("en", AppLanguage.fromServer(" EN_us "))
        assertNull(AppLanguage.fromServer("fr"))
        assertNull(AppLanguage.fromServer(""))
        assertNull(AppLanguage.fromServer(null))
    }
}
