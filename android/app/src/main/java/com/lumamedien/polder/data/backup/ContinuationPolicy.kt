package com.lumamedien.polder.data.backup

/** Was nach einem Sicherungslauf passieren soll, damit offene Dateien zeitnah weiterlaufen. */
enum class FollowUp {
    /** Nichts zusätzlich (fertig, oder Retry/Stopp regeln WorkManager bzw. Retry-After). */
    NONE,

    /** Kurz danach einen weiteren Lauf einplanen (neue Dateien während des Laufs, Stapelgrenze). */
    SOON,

    /** Lauf wurde vom System gestoppt (Zeitlimit, Akku, Bedingungen): fortsetzen, sobald möglich. */
    RESUME,
}

/**
 * Fortsetzungsregeln der Hintergrund-Sicherung (rein, ohne Android – unit-getestet).
 *
 * - Gestoppt (Android-Zeitlimit für Hintergrundarbeit/dataSync, Samsung-Akkuverwaltung, wegfallende Bedingungen)
 *   und noch Dateien offen → [FollowUp.RESUME]. Vom App-Code abgebrochen (Abmelden, Sicherung aus) → nichts.
 * - Fertig (DONE), aber noch *jetzt* fällige Dateien übrig (z. B. während des Laufs neu hinzugekommen) → nur dann
 *   [FollowUp.SOON], wenn der Lauf vorangekommen ist. So kann eine Datei, die aus irgendeinem Grund fällig bleibt,
 *   keine Endlosschleife von Läufen auslösen (höchstens ein Folgelauf ohne Fortschritt).
 */
object ContinuationPolicy {
    fun after(
        outcome: BackupOutcome?,
        stopped: Boolean,
        cancelledByApp: Boolean,
        pendingRemaining: Int,
        readyRemaining: Boolean,
        progressed: Boolean,
    ): FollowUp = when {
        stopped -> if (!cancelledByApp && pendingRemaining > 0) FollowUp.RESUME else FollowUp.NONE
        outcome == BackupOutcome.DONE && readyRemaining && progressed -> FollowUp.SOON
        else -> FollowUp.NONE
    }

    /** Wartezeit bis zum Folgelauf (Sekunden): kurz nach einem fertigen Lauf, etwas länger nach einem Stopp. */
    fun delaySeconds(followUp: FollowUp): Long = when (followUp) {
        FollowUp.NONE -> 0L
        FollowUp.SOON -> 15L
        FollowUp.RESUME -> 60L
    }
}
