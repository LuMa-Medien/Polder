package com.lumamedien.polder.data.backups

/** Eintrag einer `ls`-Antwort mit `depth > 1`: Ordner bringen ihren Inhalt mit ([children] fehlt bei [childrenTruncated]). */
data class BackupListingEntry(
    val entry: BackupEntry,
    val children: List<BackupListingEntry>? = null,
    val childrenTruncated: Boolean = false,
)

/** `ls`-Antwort: normalisierter Pfad, Einträge, `cached` des Servers (`null`: älterer Server ohne das Feld). */
data class BackupListing(
    val path: String,
    val entries: List<BackupListingEntry>,
    val cached: Boolean?,
)

/**
 * Ordnerbaum eines Snapshots im Arbeitsspeicher (docs/API.md „Schnelles Durchsuchen (Ordnerbaum-Zwischenspeicher)“):
 * aus `ls` mit `depth=2` und den `children` der Ordner, damit bekannte Unterordner sofort erscheinen. Nie auf der
 * Platte (kein Room, kein DataStore), nie in Logs. Gilt nur für einen Bereich aus Gerät, Snapshot und
 * Freischaltungs-Token: Ändert sich einer davon oder fehlt das Token (gesperrt, abgelaufen, abgemeldet), ist alles
 * verworfen. Die Einträge je Ordner sind wie in der Anzeige sortiert ([BackupBrowserRepository.sortEntries]).
 */
class BackupTreeCache(private val maxEntries: Int = MAX_ENTRIES) {
    private val dirs = LinkedHashMap<String, List<BackupEntry>>()
    private var count = 0

    /** Aktueller Bereich oder null (nichts gebunden). */
    var scope: String? = null
        @Synchronized get
        private set

    /** Letztes `cached` des Servers in diesem Bereich. */
    var serverCached: Boolean? = null
        @Synchronized get
        private set

    /**
     * Bereich festlegen; weicht er vom bisherigen ab oder fehlt das Token, wird alles verworfen. Liefert den Bereich
     * (für [ingest]) oder null ohne Freischaltung.
     */
    @Synchronized
    fun bind(deviceId: String, snapshotId: String, token: String?): String? {
        val next = if (token.isNullOrEmpty()) null else "$deviceId\n$snapshotId\n$token"
        if (next != scope) {
            clear()
            scope = next
        }
        return next
    }

    /** Alles verwerfen (Sperren, Abmelden, Ablauf der Freischaltung, Verlassen des Backup-Bereichs). */
    @Synchronized
    fun clear() {
        dirs.clear()
        count = 0
        scope = null
        serverCached = null
    }

    @Synchronized
    fun has(path: String): Boolean = dirs.containsKey(path)

    /** Bekannter Inhalt eines Ordners oder null. */
    @Synchronized
    fun get(path: String): List<BackupEntry>? = dirs[path]

    /**
     * Antwort übernehmen – nur, wenn [forScope] noch der aktuelle Bereich ist (späte Antworten nach dem Sperren oder
     * einem Wechsel des Stands fallen weg). Liefert den sortierten Inhalt des angefragten Ordners.
     */
    @Synchronized
    fun ingest(forScope: String?, path: String, listing: BackupListing): List<BackupEntry> {
        val entries = sorted(listing.entries)
        if (forScope == null || forScope != scope) return entries
        listing.cached?.let { serverCached = it }
        put(path, entries)
        if (listing.path.isNotEmpty() && listing.path != path) put(listing.path, entries)
        ingestChildren(listing.entries)
        return entries
    }

    private fun ingestChildren(list: List<BackupListingEntry>) {
        for (e in list) {
            val children = e.children ?: continue
            if (!e.entry.isDirectory || e.childrenTruncated || e.entry.path.isEmpty()) continue
            put(e.entry.path, sorted(children))
            ingestChildren(children)
        }
    }

    private fun put(path: String, entries: List<BackupEntry>) {
        dirs.remove(path)?.let { count -= it.size }
        dirs[path] = entries
        count += entries.size
        // Älteste zuerst verwerfen, den gerade gemerkten Ordner nie
        val it = dirs.entries.iterator()
        while (count > maxEntries && it.hasNext()) {
            val oldest = it.next()
            if (oldest.key == path) break
            count -= oldest.value.size
            it.remove()
        }
    }

    /** Vorausladen nur, wenn der Server aus seinem Zwischenspeicher antwortet (`cached: true`). */
    val prefetchAllowed: Boolean
        @Synchronized get() = scope != null && serverCached == true

    /**
     * Welche Unterordner des sichtbaren Ordners vorausgeladen werden ([dirPaths] in Anzeigereihenfolge): die, deren
     * Inhalt unbekannt ist oder die Unterordner mit unbekanntem Inhalt haben (`ls` mit depth=2 liefert beides).
     * Höchstens [limit]; ohne `cached: true` keine.
     */
    @Synchronized
    fun prefetchTargets(dirPaths: List<String>, limit: Int = PREFETCH_MAX): List<String> {
        if (!prefetchAllowed) return emptyList()
        val out = ArrayList<String>()
        for (p in dirPaths) {
            if (out.size >= limit) break
            val known = dirs[p]
            if (known == null || known.any { it.isDirectory && !dirs.containsKey(it.path) }) out += p
        }
        return out
    }

    private fun sorted(list: List<BackupListingEntry>): List<BackupEntry> = BackupBrowserRepository.sortEntries(list.map { it.entry })

    companion object {
        /** Angefragte Tiefe für `ls`. */
        const val LS_DEPTH = 2

        /** Höchstens so viele Anfragen gleichzeitig im Hintergrund. */
        const val PREFETCH_PARALLEL = 2

        /** Höchstens so viele Unterordner je sichtbarem Ordner vorausladen. */
        const val PREFETCH_MAX = 30

        /** Obergrenze gemerkter Einträge; darüber fallen die zuerst gemerkten Ordner heraus. */
        const val MAX_ENTRIES = 300_000
    }
}
