package com.lumamedien.polder.data.auth

import android.content.Context
import dagger.hilt.android.qualifiers.ApplicationContext
import kotlinx.coroutines.flow.MutableStateFlow
import kotlinx.coroutines.flow.StateFlow
import kotlinx.coroutines.flow.asStateFlow
import javax.inject.Inject
import javax.inject.Singleton

/**
 * Aktive Module der Instanz (docs/API.md „Module“): backup, dashboard, photos, drive. Der Server nennt sie in
 * GET /auth/config; fehlt die Angabe (älterer Server), gelten alle als aktiv ([enabled] = null).
 *
 * Fotos: Foto-Backup, Galerie. Drive: Dateien, Freigaben, Workspaces, Ordnersicherung. Backups: Sicherungen der
 * Computer und Server durchsuchen, Geräte koppeln. Abgeschaltete Bereiche blenden die App und ihre Hintergrundarbeiten
 * aus; die Daten auf dem Server bleiben erhalten.
 */
data class ServerModules(
    val enabled: Set<String>? = null,
    /** Wirksame Rechte des Kontos aus GET /me; null = unbekannt (älterer Server, noch nicht geladen): alles erlaubt. */
    val permissions: Set<String>? = null,
) {
    private fun on(module: String): Boolean = enabled?.contains(module) ?: true

    /** Hat das Konto das Recht? Unbekannt (null) = ja, damit ältere Server und der erste Start nichts verstecken. */
    fun can(permission: String): Boolean = permissions?.contains(permission) ?: true

    // Ein Bereich erscheint nur, wenn das Modul aktiv ist UND das Konto das Recht dazu hat
    val backup: Boolean get() = on(BACKUP) && can("backup.view")
    val dashboard: Boolean get() = on(DASHBOARD) && can("dashboard.view")
    val photos: Boolean get() = on(PHOTOS) && can("photos.use")
    val drive: Boolean get() = on(DRIVE) && can("drive.use")

    /** Basis „Geräte“ (Kopplung): aktiv, sobald Backups oder Dashboard aktiv ist. */
    val devices: Boolean get() = backup || dashboard

    /** Neue Geräte koppeln: Basis aktiv und Recht devices.pair. */
    val canPair: Boolean get() = devices && can("devices.pair")

    /** Für die Ablage: kommagetrennt, null = unbekannt (alle). */
    fun encode(): String? = enabled?.sorted()?.joinToString(",")

    /** Rechte für die Ablage: kommagetrennt, null = unbekannt. */
    fun encodePermissions(): String? = permissions?.sorted()?.joinToString(",")

    companion object {
        const val BACKUP = "backup"
        const val DASHBOARD = "dashboard"
        const val PHOTOS = "photos"
        const val DRIVE = "drive"

        /** Angabe des Servers (Liste) → Modulauswahl; null = unbekannt. Unbekannte Namen werden ignoriert. */
        fun of(list: List<String>?): ServerModules =
            ServerModules(list?.map { it.trim().lowercase() }?.filter { it in KNOWN }?.toSet())

        /** Umkehrung von [encode]. */
        fun parse(raw: String?): ServerModules =
            if (raw == null) ServerModules() else of(raw.split(',').filter { it.isNotBlank() })

        /** Umkehrung von [encodePermissions]. */
        fun parse(raw: String?, rawPermissions: String?): ServerModules =
            parse(raw).copy(permissions = rawPermissions?.split(',')?.filter { it.isNotBlank() }?.toSet())

        private val KNOWN = setOf(BACKUP, DASHBOARD, PHOTOS, DRIVE)
    }
}

/**
 * Letzte bekannte Modulauswahl des Servers: im Speicher als Flow für die Oberfläche, dauerhaft in den
 * SharedPreferences (damit die Hintergrundarbeiten sie auch ohne Netz und nach einem Neustart kennen). Aktualisiert
 * von [AuthRepository.loadServerConfig] (Anmeldung, App-Start im Vordergrund).
 */
@Singleton
class ServerModulesStore @Inject constructor(@ApplicationContext private val context: Context) {
    private val prefs by lazy { context.getSharedPreferences(PREFS, Context.MODE_PRIVATE) }
    private val _modules = MutableStateFlow(
        ServerModules.parse(prefs.getString(KEY, null), prefs.getString(KEY_PERMISSIONS, null)),
    )

    val modules: StateFlow<ServerModules> = _modules.asStateFlow()

    val current: ServerModules get() = _modules.value

    /** Neue Angabe des Servers übernehmen (null = ältere Server ohne die Angabe: alle Module). */
    fun update(list: List<String>?) {
        val next = ServerModules.of(list).copy(permissions = _modules.value.permissions)
        _modules.value = next
        persist(next)
    }

    /** Rechte des Kontos aus GET /me übernehmen (null = ältere Server ohne die Angabe: alles erlaubt). */
    fun updatePermissions(list: List<String>?) {
        val next = _modules.value.copy(permissions = list?.toSet())
        _modules.value = next
        persist(next)
    }

    /** Beim Abmelden: Rechte vergessen (das nächste Konto lädt seine eigenen). */
    fun clearPermissions() = updatePermissions(null)

    private fun persist(m: ServerModules) {
        prefs.edit().apply {
            val enc = m.encode()
            if (enc == null) remove(KEY) else putString(KEY, enc)
            val perms = m.encodePermissions()
            if (perms == null) remove(KEY_PERMISSIONS) else putString(KEY_PERMISSIONS, perms)
        }.apply()
    }

    private companion object {
        const val PREFS = "polder_server_modules"
        const val KEY = "enabled"
        const val KEY_PERMISSIONS = "permissions"
    }
}
