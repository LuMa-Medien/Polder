package com.lumamedien.polder.ui.start

import org.junit.Assert.assertEquals
import org.junit.Test

class StartRoutingTest {

    @Test
    fun firstStartAsksRuntimePermissionsBeforeTheGate() {
        assertEquals(StartDestination.PERMISSIONS, StartRouting.signedInDestination(permissionsAsked = false, manageMediaBlocks = true))
        assertEquals(StartDestination.PERMISSIONS, StartRouting.signedInDestination(permissionsAsked = false, manageMediaBlocks = false))
    }

    @Test
    fun missingManageMediaBlocksTheApp() {
        assertEquals(StartDestination.MANAGE_MEDIA_REQUIRED, StartRouting.signedInDestination(permissionsAsked = true, manageMediaBlocks = true))
    }

    @Test
    fun grantedManageMediaLeadsToMain() {
        assertEquals(StartDestination.MAIN, StartRouting.signedInDestination(permissionsAsked = true, manageMediaBlocks = false))
    }
}
