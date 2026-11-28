package com.lumamedien.polder.data.media

/**
 * Art der MediaStore-Anfrage, mit der lokale Kopien vom Gerät verschwinden.
 *
 * - [TRASH]: `MediaStore.createTrashRequest(…, true)` – System-Papierkorb (IS_TRASHED, auf Samsung auch im
 *   Galerie-Papierkorb sichtbar), 30 Tage rückholbar, belegt so lange weiter Speicher.
 * - [DELETE]: `MediaStore.createDeleteRequest(…)` – der MediaProvider löscht Datei und Zeile sofort; der Speicher ist
 *   gleich frei. Auch auf Samsung landet die Datei NICHT im Papierkorb der Galerie: deren Papierkorb fängt nur
 *   Löschungen aus der Galerie selbst (eigener Papierkorb-Ordner) und als IS_TRASHED markierte Einträge ab, eine
 *   Löschung über den MediaProvider entfernt die Datei endgültig. Kein Wiederherstellen möglich.
 *
 * Beide Anfragen liefern einen IntentSender; mit „Medien verwalten“ (MANAGE_MEDIA, Android 12+) schließt Android ihn
 * ohne Systemdialog ab, sonst bestätigt der Nutzer im Systemdialog. Ausnahme „Speicher freigeben“ mit [DELETE] und
 * „Zugriff auf alle Dateien“: direkt per `ContentResolver.delete` ohne IntentSender (`FreeUpAutoPolicy`).
 */
enum class LocalRemoval { TRASH, DELETE }

/** Ein Block (≤ [LocalRemovalPolicy.MAX_BATCH] URIs) gleicher Anfrageart; [items] = Element mit seinen lokalen URIs. */
data class LocalRemovalBatch<T, U>(val removal: LocalRemoval, val items: List<Pair<T, List<U>>>) {
    val uris: List<U> get() = items.flatMap { it.second }
}

/**
 * Ergebnis für einen Stapel von „Speicher freigeben“ ([LocalRemovalPolicy.planFreeUp]); [K] = MediaStore-ID.
 */
sealed interface FreeUpPlan<out K> {
    /** Anfrage der Art [removal] für diese Dateien (≤ [LocalRemovalPolicy.MAX_BATCH]). */
    data class Remove<K>(val removal: LocalRemoval, val ids: List<K>) : FreeUpPlan<K>

    /** Bei der erneuten Prüfung nichts mehr sicher zu entfernen → nächster Stapel. */
    data object NothingSafe : FreeUpPlan<Nothing>

    /** Endgültig gewünscht, aber der Serverstand ist nicht abrufbar → Durchgang beenden, nichts entfernen. */
    data object ServerUnavailable : FreeUpPlan<Nothing>
}

/**
 * Entscheidungslogik „Papierkorb oder endgültig“ für lokale Kopien (rein, unit-getestet).
 *
 * Sicherheitsregel für [LocalRemoval.DELETE]: nur Dateien mit geprüfter Cloud-Kopie (verified, nicht im
 * Cloud-Papierkorb, gleiche Prüfsumme, seit dem Hashen unverändert – `PolderSchemaSql.VERIFIED_LOCAL_IDS`), und das
 * unmittelbar vor der Anfrage erneut geprüft – auf einem soeben mit dem Server abgeglichenen Stand
 * (`ServerStateRefresher`, [recheckWithServer], [planFreeUp]). Ohne frischen Serverstand nie endgültig: beim Löschen
 * geht alles in den Papierkorb, beim Freigeben wird nichts entfernt.
 */
object LocalRemovalPolicy {
    /** URIs je MediaStore-Anfrage (Binder-Limit der IntentSender-Extras). */
    const val MAX_BATCH = 500

    /**
     * „Speicher freigeben“: die Kandidaten sind per Abfrage geprüft gesichert, also entscheidet nur die Einstellung
     * „endgültig löschen statt Papierkorb“ (Standard an).
     */
    fun forFreeUp(permanentSetting: Boolean): LocalRemoval =
        if (permanentSetting) LocalRemoval.DELETE else LocalRemoval.TRASH

    /**
     * „Löschen“ eines Mediums mit lokaler Kopie: endgültig nur bei eingeschalteter Einstellung „Lokale Kopien beim
     * Löschen endgültig entfernen“ (Standard aus) UND geprüfter Cloud-Kopie aller lokalen Dateien des Elements.
     */
    fun forDelete(permanentSetting: Boolean, verifiedCloudCopy: Boolean): LocalRemoval =
        if (permanentSetting && verifiedCloudCopy) LocalRemoval.DELETE else LocalRemoval.TRASH

    /**
     * Packt Elemente samt ihren URIs der Reihe nach in Blöcke mit höchstens [max] URIs. Ein Element wird nie geteilt;
     * eines mit mehr als [max] URIs bildet allein einen Block. Elemente ohne URIs entfallen.
     */
    fun <T, U> batches(items: List<Pair<T, List<U>>>, max: Int = MAX_BATCH): List<List<Pair<T, List<U>>>> {
        require(max > 0)
        val out = ArrayList<List<Pair<T, List<U>>>>()
        var current = ArrayList<Pair<T, List<U>>>()
        var count = 0
        for (item in items) {
            val n = item.second.size
            if (n == 0) continue
            if (current.isNotEmpty() && count + n > max) {
                out.add(current)
                current = ArrayList()
                count = 0
            }
            current.add(item)
            count += n
        }
        if (current.isNotEmpty()) out.add(current)
        return out
    }

    /**
     * Plan für „Löschen“: Elemente je Anfrageart ([forDelete]) in Blöcke (≤ [max] URIs) – erst die endgültigen, dann
     * die Papierkorb-Blöcke. [isVerified] = geprüfte Cloud-Kopie (frisch aus der Datenbank).
     */
    fun <T, U> planDelete(
        items: List<Pair<T, List<U>>>,
        permanentSetting: Boolean,
        isVerified: (Pair<T, List<U>>) -> Boolean,
        max: Int = MAX_BATCH,
    ): List<LocalRemovalBatch<T, U>> {
        val (delete, trash) = items.filter { it.second.isNotEmpty() }
            .partition { forDelete(permanentSetting, isVerified(it)) == LocalRemoval.DELETE }
        return batches(delete, max).map { LocalRemovalBatch(LocalRemoval.DELETE, it) } +
            batches(trash, max).map { LocalRemovalBatch(LocalRemoval.TRASH, it) }
    }

    /**
     * Erneute Prüfung unmittelbar vor einer endgültigen Anfrage: liefert (weiter endgültig, zurück in den Papierkorb).
     * Ein Element bleibt nur endgültig, wenn alle seine URIs in [stillSafe] stehen.
     */
    fun <T, U> recheck(items: List<Pair<T, List<U>>>, stillSafe: Set<U>): Pair<List<Pair<T, List<U>>>, List<Pair<T, List<U>>>> =
        items.partition { (_, uris) -> uris.isNotEmpty() && uris.all { it in stillSafe } }

    /**
     * Erneute Prüfung vor einer endgültigen Anfrage beim „Löschen“: [serverFresh] = Serverstand soeben abgeglichen,
     * [stillSafe] = Sicherheitsregel auf diesem Stand. Ohne frischen Serverstand geht alles in den Papierkorb.
     */
    fun <T, U> recheckWithServer(
        items: List<Pair<T, List<U>>>,
        serverFresh: Boolean,
        stillSafe: Set<U>,
    ): Pair<List<Pair<T, List<U>>>, List<Pair<T, List<U>>>> =
        if (serverFresh) recheck(items, stillSafe) else Pair(emptyList(), items)

    /**
     * „Speicher freigeben“ für einen Stapel [ids] mit Anfrageart [removal] ([forFreeUp]): [safe] = Sicherheitsregel,
     * unmittelbar davor geprüft; für [LocalRemoval.DELETE] muss der Serverstand soeben abgeglichen sein
     * ([serverFresh]), sonst [FreeUpPlan.ServerUnavailable] (kein Ausweichen auf den Papierkorb – Freigeben ist
     * aufschiebbar). Nicht mehr Sicheres fällt aus dem Stapel.
     */
    fun <K> planFreeUp(
        ids: List<K>,
        removal: LocalRemoval,
        safe: Set<K>,
        serverFresh: Boolean,
        max: Int = MAX_BATCH,
    ): FreeUpPlan<K> {
        if (removal == LocalRemoval.DELETE && !serverFresh) return FreeUpPlan.ServerUnavailable
        val keep = ids.filter { it in safe }.distinct().take(max)
        return if (keep.isEmpty()) FreeUpPlan.NothingSafe else FreeUpPlan.Remove(removal, keep)
    }
}
