package com.lumamedien.polder.data.workspaces

import com.lumamedien.polder.data.remote.dto.AttributionDto
import com.lumamedien.polder.data.remote.dto.UsageRightsDto
import com.lumamedien.polder.data.remote.dto.WorkspaceUploadDto
import com.lumamedien.polder.util.MediaTime

// Urhebernennung und Nutzungsrechte bei Link-Uploads (docs/API.md „Urhebernennung und Nutzungsrechte bei
// Link-Uploads“): Einstellungen je Link, Angaben der Hochladenden und der Nachweis je Datei. Die öffentliche
// Upload-Seite ist Web – die App verwaltet die Einstellungen und zeigt den Nachweis.

/** Nutzungsrecht eines Links: Gäste müssen [text] vor dem Upload bestätigen, wenn [enabled]. */
data class UsageRights(val enabled: Boolean, val text: String?) {
    companion object {
        val OFF = UsageRights(enabled = false, text = null)
    }
}

/** Netzwerk eines angegebenen Benutzernamens. */
enum class CreatorNetwork { INSTAGRAM, TIKTOK, OTHER }

/** Ein angegebener Benutzername ([name] ohne führendes `@`). */
data class CreatorHandle(val network: CreatorNetwork, val name: String) {
    /** „@max.mtb“ für Instagram/TikTok, bei der weiteren Plattform der Name, wie angegeben. */
    val display: String get() = if (network == CreatorNetwork.OTHER) name else "@$name"

    /** Profil-Link (nur Instagram/TikTok und nur für gültige Benutzernamen), sonst null. */
    val url: String? get() = AttributionRules.profileUrl(network, name)
}

/** Angaben der Hochladenden zur Urhebernennung. */
data class Attribution(
    /** „Veröffentlichung nur mit Urhebernennung“ angekreuzt. */
    val creditRequired: Boolean,
    val instagram: String?,
    val tiktok: String?,
    val other: String?,
) {
    /** Angegebene Benutzernamen in fester Reihenfolge Instagram, TikTok, weitere Plattform. */
    val handles: List<CreatorHandle>
        get() = listOfNotNull(
            instagram?.let { CreatorHandle(CreatorNetwork.INSTAGRAM, it) },
            tiktok?.let { CreatorHandle(CreatorNetwork.TIKTOK, it) },
            other?.let { CreatorHandle(CreatorNetwork.OTHER, it) },
        )
}

/** Nachweis einer über einen Workspace-Link hochgeladenen Datei (`FileNode.workspaceUpload`). */
data class WorkspaceUpload(
    /** Zeitpunkt des Uploads (UTC-Millis). */
    val at: Long?,
    val workspaceId: String?,
    val linkLabel: String?,
    val uploaderName: String?,
    /** null = nicht abgefragt bzw. nichts angegeben. */
    val attribution: Attribution?,
    val usageRightsAccepted: Boolean,
    val usageTextId: String?,
    /** Volltext des bestätigten Nutzungsrechts – nur aus `GET /files/nodes/{id}/workspace-upload`. */
    val usageText: String?,
)

/** Fehler im Text des Nutzungsrechts – die Oberfläche macht daraus einen Text. */
enum class UsageTextProblem { TOO_SHORT, TOO_LONG, HTML, CONTROL_CHARS }

/** Regeln für Nutzungsrecht und Benutzernamen (rein, unit-getestet). */
object AttributionRules {
    const val MIN_TEXT_LENGTH = 20
    const val MAX_TEXT_LENGTH = 4000

    private val INSTAGRAM = Regex("^[A-Za-z0-9._]{1,30}$")
    private val TIKTOK = Regex("^[A-Za-z0-9._]{2,24}$")

    /** Beginn eines HTML-Tags oder -Kommentars („<b“, „</“, „<!--“) – „a < b“ oder „<3“ bleiben erlaubt. */
    private val HTML_TAG = Regex("<(?:/?[A-Za-z]|!)")

    /** Platzhalter im Vorgabetext des Vertrags. */
    private const val OWNER_PLACEHOLDER = "<Anzeigename des Eigentümers>"

    /** Vorgabetext aus docs/API.md (wörtlich); [OWNER_PLACEHOLDER] wird durch den Eigentümer ersetzt. */
    private const val DEFAULT_TEXT =
        "Ich bestätige, dass ich die hochgeladenen Inhalte selbst erstellt habe oder zur Weitergabe berechtigt bin. " +
            "Ich räume $OWNER_PLACEHOLDER unentgeltlich ein einfaches, zeitlich und räumlich unbeschränktes Recht ein, " +
            "die Inhalte für eigene Kanäle und Veröffentlichungen zu nutzen, insbesondere zu veröffentlichen, " +
            "zu vervielfältigen und für die Veröffentlichung zu bearbeiten (z. B. Zuschnitt, Farbkorrektur, Kürzung). " +
            "Abgebildete Personen sind mit der Veröffentlichung einverstanden."

    /** Englische Fassung des Vorgabetexts (App-Sprache Englisch). */
    private const val DEFAULT_TEXT_EN =
        "I confirm that I created the uploaded content myself or am entitled to share it. " +
            "I grant $OWNER_PLACEHOLDER a non-exclusive, royalty-free right, unlimited in time and territory, " +
            "to use the content for their own channels and publications, in particular to publish it, " +
            "reproduce it and edit it for publication (e.g. cropping, color correction, shortening). " +
            "Any people shown agree to its publication."

    /**
     * Vorgabetext mit dem Anzeigenamen des Kontos. Ohne Anzeigename die E-Mail-Adresse, ohne beides
     * [fallbackOwner] (z. B. „dem Inhaber dieses Links“) – der Eigentümer kann den Text danach frei ändern.
     */
    fun defaultText(displayName: String?, email: String?, fallbackOwner: String, locale: java.util.Locale = java.util.Locale.getDefault()): String {
        val owner = displayName?.trim()?.takeIf { it.isNotEmpty() }
            ?: email?.trim()?.takeIf { it.isNotEmpty() }
            ?: fallbackOwner
        return (if (locale.language == "de") DEFAULT_TEXT else DEFAULT_TEXT_EN).replace(OWNER_PLACEHOLDER, owner)
    }

    /** So wird der Text gespeichert: Zeilenenden vereinheitlicht, Leerraum am Rand entfernt. */
    fun normalizeText(value: String): String = value.replace("\r\n", "\n").replace('\r', '\n').trim()

    /** Text des Nutzungsrechts (nach [normalizeText]) 20…4000 Zeichen, Klartext; null = in Ordnung. */
    fun checkText(value: String): UsageTextProblem? {
        val text = normalizeText(value)
        val length = text.codePointCount(0, text.length)
        return when {
            length < MIN_TEXT_LENGTH -> UsageTextProblem.TOO_SHORT
            length > MAX_TEXT_LENGTH -> UsageTextProblem.TOO_LONG
            text.any { it != '\n' && it != '\t' && Character.getType(it) == Character.CONTROL.toInt() } ->
                UsageTextProblem.CONTROL_CHARS
            HTML_TAG.containsMatchIn(text) -> UsageTextProblem.HTML
            else -> null
        }
    }

    /** Länge für den Zeichenzähler (wie [checkText] gezählt). */
    fun textLength(value: String): Int = normalizeText(value).let { it.codePointCount(0, it.length) }

    /** Benutzername ohne führendes `@` und Leerraum; leer → null. */
    fun normalizeHandle(value: String?): String? = value?.trim()?.removePrefix("@")?.trim()?.takeIf { it.isNotEmpty() }

    /**
     * Profil-Link zu einem Benutzernamen: Instagram `https://www.instagram.com/<name>/`, TikTok
     * `https://www.tiktok.com/@<name>`. Nur für Namen, die den Regeln des Vertrags entsprechen (damit nie ein
     * fremder Pfad oder eine andere Adresse entsteht); die weitere Plattform hat keinen Profil-Link → null.
     */
    fun profileUrl(network: CreatorNetwork, handle: String?): String? {
        val name = normalizeHandle(handle) ?: return null
        return when (network) {
            CreatorNetwork.INSTAGRAM -> if (INSTAGRAM.matches(name)) "https://www.instagram.com/$name/" else null
            CreatorNetwork.TIKTOK -> if (TIKTOK.matches(name)) "https://www.tiktok.com/@$name" else null
            CreatorNetwork.OTHER -> null
        }
    }
}

fun UsageRightsDto?.toUsageRights(): UsageRights =
    if (this == null) UsageRights.OFF else UsageRights(enabled, text?.takeIf { it.isNotBlank() })

/** Ohne angekreuzte Nennung und ohne Benutzernamen → null (nichts anzuzeigen). */
fun AttributionDto.toAttribution(): Attribution? {
    val result = Attribution(
        creditRequired = creditRequired,
        instagram = AttributionRules.normalizeHandle(instagram),
        tiktok = AttributionRules.normalizeHandle(tiktok),
        other = AttributionRules.normalizeHandle(other),
    )
    return if (!result.creditRequired && result.handles.isEmpty()) null else result
}

fun WorkspaceUploadDto.toWorkspaceUpload(): WorkspaceUpload = WorkspaceUpload(
    at = MediaTime.parseIso(at),
    workspaceId = workspaceId,
    linkLabel = linkLabel?.takeIf { it.isNotBlank() },
    uploaderName = uploaderName?.takeIf { it.isNotBlank() },
    attribution = attribution?.toAttribution(),
    usageRightsAccepted = usageRights?.accepted == true,
    usageTextId = usageRights?.textId?.takeIf { it.isNotBlank() },
    usageText = usageRights?.text?.takeIf { it.isNotBlank() },
)
