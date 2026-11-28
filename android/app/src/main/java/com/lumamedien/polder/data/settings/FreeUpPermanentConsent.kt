package com.lumamedien.polder.data.settings

/**
 * Einstellung „Speicher freigeben: endgültig löschen statt Papierkorb“ bei Neu- und Bestandsinstallationen (rein,
 * unit-getestet).
 *
 * Neuinstallation: Standard an. Bestandsinstallation (beim ersten Lesen nach dem Update ist keine Entscheidung
 * gespeichert, aber es gibt schon Einstellungen): einmalige Rückfrage „Endgültig löschen statt Papierkorb?“, bis zur
 * Antwort Papierkorb – sonst würden Nutzer mit eingeschaltetem „Speicher freigeben“ und „Medienverwaltung“ nach dem
 * Update ohne Rückfrage endgültig löschen. Die Rückfrage erscheint, sobald „Speicher freigeben“ aktiv ist (beim
 * Öffnen der App bzw. vor dem nächsten Freigabe-Lauf); jede Entscheidung (Antwort oder Schalter in den Einstellungen)
 * beendet sie.
 */
object FreeUpPermanentConsent {
    /** Startzustand, wenn beim ersten Lesen nach dem Update noch nichts entschieden ist. */
    enum class Initial {
        /** Neuinstallation: endgültig löschen (Standard an) wird gespeichert. */
        DEFAULT_ON,

        /** Bestandsinstallation: Rückfrage offen, bis dahin Papierkorb. */
        ASK,
    }

    /** [hasExistingSettings] = die App hat schon Einstellungen gespeichert (also vor dem Update benutzt). */
    fun initial(hasExistingSettings: Boolean): Initial = if (hasExistingSettings) Initial.ASK else Initial.DEFAULT_ON

    /** Rückfrage noch offen: Merker gesetzt und noch keine Entscheidung gespeichert. */
    fun askOpen(stored: Boolean?, askFlag: Boolean): Boolean = stored == null && askFlag

    /** Wirksame Einstellung: gespeicherte Entscheidung; offene Rückfrage = Papierkorb; sonst Standard an. */
    fun effective(stored: Boolean?, askFlag: Boolean): Boolean = stored ?: !askFlag

    /** Rückfrage jetzt zeigen? Nur solange offen und „Speicher freigeben“ aktiv ist ([freeUpAfterDays] ≥ 0). */
    fun needsQuestion(askOpen: Boolean, freeUpAfterDays: Int): Boolean = askOpen && freeUpAfterDays >= 0
}
