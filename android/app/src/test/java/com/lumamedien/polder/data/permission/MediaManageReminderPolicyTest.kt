package com.lumamedien.polder.data.permission

import org.junit.Assert.assertFalse
import org.junit.Assert.assertTrue
import org.junit.Test

class MediaManageReminderPolicyTest {
    private val day = MediaManageReminderPolicy.INTERVAL_MS

    @Test
    fun firstReminderIsDue() {
        assertTrue(MediaManageReminderPolicy.due(lastAt = 0L, now = 1_000L))
    }

    @Test
    fun atMostOncePerDay() {
        val last = 10_000_000L
        assertFalse(MediaManageReminderPolicy.due(last, last + 1))
        assertFalse(MediaManageReminderPolicy.due(last, last + day - 1))
        assertTrue(MediaManageReminderPolicy.due(last, last + day))
        assertTrue(MediaManageReminderPolicy.due(last, last + 3 * day))
    }

    @Test
    fun clockSetBackCountsAsDue() {
        assertTrue(MediaManageReminderPolicy.due(lastAt = 5_000_000L, now = 1_000L))
    }
}
