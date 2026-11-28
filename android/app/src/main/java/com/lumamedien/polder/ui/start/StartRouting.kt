package com.lumamedien.polder.ui.start

/** Routing nach erfolgreicher Anmeldung (Android-frei, JVM-testbar). */
object StartRouting {
    /**
     * Zuerst die einmalige Abfrage der Laufzeit-Berechtigungen (Medien, Akku), danach – solange „Medien verwalten“
     * fehlt ([manageMediaBlocks]) – der blockierende Bildschirm; erst dann der Hauptbereich.
     */
    fun signedInDestination(permissionsAsked: Boolean, manageMediaBlocks: Boolean): StartDestination = when {
        !permissionsAsked -> StartDestination.PERMISSIONS
        manageMediaBlocks -> StartDestination.MANAGE_MEDIA_REQUIRED
        else -> StartDestination.MAIN
    }
}
