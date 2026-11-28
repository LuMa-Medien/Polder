package com.lumamedien.polder.data.permission

import org.junit.Assert.assertEquals
import org.junit.Assert.assertFalse
import org.junit.Assert.assertTrue
import org.junit.Test

class MediaManageGateTest {

    private val sdks = listOf(26, 29, 30, 31, 33, 34, 35)

    @Test
    fun belowAndroid12ThereIsNoGate() {
        for (sdk in listOf(26, 29, 30)) {
            assertFalse(MediaManageGate.applies(sdk))
            for (signedIn in listOf(true, false)) {
                for (granted in listOf(true, false)) {
                    assertFalse("sdk=$sdk in=$signedIn granted=$granted", MediaManageGate.blocks(signedIn, sdk, granted))
                }
            }
        }
    }

    @Test
    fun android12AndUpBlocksSignedInUserWithoutPermission() {
        for (sdk in listOf(31, 33, 34, 35)) {
            assertTrue(MediaManageGate.applies(sdk))
            assertTrue("sdk=$sdk", MediaManageGate.blocks(signedIn = true, sdkInt = sdk, granted = false))
        }
    }

    @Test
    fun grantedPermissionNeverBlocks() {
        for (sdk in sdks) {
            assertFalse(MediaManageGate.blocks(signedIn = true, sdkInt = sdk, granted = true))
            assertTrue(MediaManageGate.satisfied(sdk, granted = true))
        }
    }

    @Test
    fun signedOutUserIsNeverBlocked() {
        for (sdk in sdks) {
            for (granted in listOf(true, false)) {
                assertFalse(MediaManageGate.blocks(signedIn = false, sdkInt = sdk, granted = granted))
            }
        }
    }

    @Test
    fun satisfiedMeansNotNeededOrGranted() {
        assertTrue(MediaManageGate.satisfied(30, granted = false))
        assertFalse(MediaManageGate.satisfied(31, granted = false))
        assertTrue(MediaManageGate.satisfied(31, granted = true))
    }

    @Test
    fun boundaryIsApi31() {
        assertEquals(31, MediaManageGate.MIN_SDK)
        assertFalse(MediaManageGate.applies(30))
        assertTrue(MediaManageGate.applies(31))
    }
}
