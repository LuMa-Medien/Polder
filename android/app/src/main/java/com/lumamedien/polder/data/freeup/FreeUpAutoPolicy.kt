package com.lumamedien.polder.data.freeup

/**
 * Entscheidungslogik „Speicher freigeben automatisch“ (rein, unit-getestet).
 *
 * Mit „Zugriff auf alle Dateien“ (`MANAGE_EXTERNAL_STORAGE`, `Environment.isExternalStorageManager()`) darf die App
 * MediaStore-Einträge auch fremder Apps direkt löschen (`ContentResolver.delete`): der MediaProvider gewährt einem
 * „Speicher-Manager“ globalen Schreibzugriff (`checkCallingPermissionGlobal` → `isCallingPackageManager()`), es gibt
 * weder IntentSender noch Rückfrage – das geht also auch im Hintergrund. Gilt nur für „endgültig löschen“
 * ([com.lumamedien.polder.data.media.LocalRemoval.DELETE]) mit beantworteter Rückfrage
 * ([com.lumamedien.polder.data.settings.FreeUpPermanentConsent]); der Papierkorb (IS_TRASHED) bleibt bei der
 * MediaStore-Anfrage, weil Android das direkte Setzen nur der vorinstallierten Galerie des Herstellers zusagt.
 * Ohne die Voraussetzungen bleibt es bei der Aufforderung – höchstens alle [PROMPT_INTERVAL_MS].
 */
object FreeUpAutoPolicy {
    /** Aufforderungs-Benachrichtigung „N Originale … können entfernt werden“ höchstens einmal in 7 Tagen. */
    const val PROMPT_INTERVAL_MS = 7L * 24 * 60 * 60 * 1000

    /** Ob automatisch (ohne Rückfrage) freigegeben werden kann, bzw. was dafür fehlt. */
    enum class Status {
        /** Endgültig löschen gewählt und „Zugriff auf alle Dateien“ erteilt → automatisch. */
        ACTIVE,

        /** Endgültig löschen gewählt, „Zugriff auf alle Dateien“ fehlt. */
        NEEDS_ALL_FILES,

        /** „Zugriff auf alle Dateien“ erteilt, aber Papierkorb gewählt (oder Rückfrage offen). */
        NEEDS_PERMANENT,

        /** Beides fehlt. */
        NEEDS_BOTH,
    }

    /**
     * [permanent] = wirksame Einstellung „endgültig löschen statt Papierkorb“, [permanentAsk] = Rückfrage dazu noch
     * offen (dann nie automatisch), [allFilesAccess] = „Zugriff auf alle Dateien“ erteilt.
     */
    fun status(permanent: Boolean, permanentAsk: Boolean, allFilesAccess: Boolean): Status {
        val deleteChosen = permanent && !permanentAsk
        return when {
            deleteChosen && allFilesAccess -> Status.ACTIVE
            deleteChosen -> Status.NEEDS_ALL_FILES
            allFilesAccess -> Status.NEEDS_PERMANENT
            else -> Status.NEEDS_BOTH
        }
    }

    /** Darf ohne IntentSender direkt gelöscht werden? */
    fun canDeleteDirectly(permanent: Boolean, permanentAsk: Boolean, allFilesAccess: Boolean): Boolean =
        status(permanent, permanentAsk, allFilesAccess) == Status.ACTIVE

    /** Was der tägliche Prüflauf tut. */
    enum class Action {
        /** Nichts zu entfernen. */
        NOTHING,

        /** App sichtbar → die Oberfläche gibt frei (direkt oder über die MediaStore-Anfrage). */
        RUN_IN_APP,

        /** Im Hintergrund direkt löschen. */
        DELETE_IN_BACKGROUND,

        /** Aufforderungs-Benachrichtigung (gedrosselt, [promptDue]). */
        PROMPT,
    }

    /** [candidates] = Anzahl der Kandidaten, [appVisible] = Oberfläche sichtbar, [direct] = [canDeleteDirectly]. */
    fun decide(candidates: Int, appVisible: Boolean, direct: Boolean): Action = when {
        candidates <= 0 -> Action.NOTHING
        appVisible -> Action.RUN_IN_APP
        direct -> Action.DELETE_IN_BACKGROUND
        else -> Action.PROMPT
    }

    /**
     * Nach dem Lauf im Hintergrund: Aufforderung nötig? Nur wenn Dateien nicht direkt gelöscht werden konnten
     * ([failed], z. B. SecurityException) und nach dem Löschabgleich noch Kandidaten übrig sind ([remaining]).
     * Fehlender Serverstand ist kein Grund – der nächste Lauf versucht es erneut.
     */
    fun promptAfterBackground(failed: Int, remaining: Int): Boolean = failed > 0 && remaining > 0

    /**
     * Darf die Aufforderung jetzt (wieder) erscheinen? [lastAt] = letzte Aufforderung (ms, 0 = nie). Steht die Uhr
     * vor dem letzten Zeitpunkt (zurückgestellt), gilt sie als fällig.
     */
    fun promptDue(lastAt: Long, now: Long): Boolean = lastAt <= 0L || now < lastAt || now - lastAt >= PROMPT_INTERVAL_MS
}
