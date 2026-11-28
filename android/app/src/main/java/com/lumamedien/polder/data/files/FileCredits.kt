package com.lumamedien.polder.data.files

import com.lumamedien.polder.data.workspaces.CreatorHandle
import com.lumamedien.polder.data.workspaces.CreatorNetwork

// Kennzeichnung „Urhebernennung erforderlich“ in Dateiliste, Raster und Einzelansicht (docs/API.md „Urhebernennung
// und Nutzungsrechte bei Link-Uploads“): Angaben kommen aus `FileNode.workspaceUpload` (attribution + uploaderName).
// Namen stammen von Fremden – die Oberfläche setzt sie nur als Text ein, Profil-Links nur aus geprüften Namen
// ([CreatorHandle.url]).

/** Angaben zur Urhebernennung einer Datei. */
data class FileCredit(
    /** „Veröffentlichung nur mit Urhebernennung“ angekreuzt. */
    val required: Boolean,
    /** Name der hochladenden Person (optional). */
    val name: String?,
    /** Benutzernamen in fester Reihenfolge Instagram, TikTok, weitere Plattform. */
    val handles: List<CreatorHandle>,
)

/** Kennzeichen in Liste und Raster: [required] deutlich („Nennung: @max.mtb“), sonst dezent („von Max“). */
data class FileCreditMark(
    val required: Boolean,
    /** Angezeigter Name: bei Pflicht der erste Benutzername (sonst der Name), sonst der Name (sonst der erste Benutzername); null = keiner. */
    val primary: String?,
)

/** Regeln der Kennzeichnung (rein, unit-getestet). */
object FileCredits {

    /** Markenname eines Netzwerks (wird nicht übersetzt). */
    fun networkName(network: CreatorNetwork, locale: java.util.Locale = java.util.Locale.getDefault()): String = when (network) {
        CreatorNetwork.INSTAGRAM -> "Instagram"
        CreatorNetwork.TIKTOK -> "TikTok"
        CreatorNetwork.OTHER -> if (locale.language == "de") "Weitere Plattform" else "Other platform"
    }

    /** Angaben einer Datei oder null (Ordner, kein Link-Upload, weder Pflicht noch Name noch Benutzername). */
    fun of(item: FileItem): FileCredit? {
        if (item.isFolder) return null
        val upload = item.workspaceUpload ?: return null
        val name = upload.uploaderName?.filterNot { Character.isISOControl(it) }?.trim()?.takeIf { it.isNotEmpty() }
        val attribution = upload.attribution
        val credit = FileCredit(required = attribution?.creditRequired == true, name = name, handles = attribution?.handles.orEmpty())
        return if (!credit.required && credit.name == null && credit.handles.isEmpty()) null else credit
    }

    /** Kennzeichen für Liste/Raster oder null. */
    fun mark(credit: FileCredit?): FileCreditMark? {
        credit ?: return null
        val handle = credit.handles.firstOrNull()?.display
        return if (credit.required) FileCreditMark(true, handle ?: credit.name) else FileCreditMark(false, credit.name ?: handle)
    }

    /**
     * Vollständige Angaben für Tooltip/Screenreader und die Leiste: „Max · Instagram @max.mtb · TikTok @max“
     * (Name zuerst, dann die Benutzernamen); leer, wenn nichts angegeben ist.
     */
    fun who(credit: FileCredit): String =
        (listOfNotNull(credit.name) + credit.handles.map { "${networkName(it.network)} ${it.display}" }).joinToString(" · ")

    /**
     * Text für „Credit kopieren“: „📷 @max.mtb (Instagram) · @max (TikTok) · Max (Weitere Plattform)“ – nur angegebene
     * Benutzernamen; ohne Benutzernamen der Name („📷 Max“), ohne alles null.
     */
    fun copyText(credit: FileCredit?): String? {
        credit ?: return null
        val parts = credit.handles.map { "${it.display} (${networkName(it.network)})" }.ifEmpty { listOfNotNull(credit.name) }
        return if (parts.isEmpty()) null else "📷 " + parts.joinToString(" · ")
    }

    /** Gibt es unter den Einträgen eine Datei mit Pflicht zur Urhebernennung? */
    fun anyRequired(items: List<FileItem>): Boolean = items.any { of(it)?.required == true }

    /** Filter „Nur mit Urhebernennung“: nur Dateien mit Pflicht (Ordner fallen weg), Reihenfolge bleibt. */
    fun filterRequired(items: List<FileItem>): List<FileItem> = items.filter { of(it)?.required == true }
}
