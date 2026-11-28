package com.lumamedien.polder.data.settings

import androidx.datastore.core.DataMigration
import androidx.datastore.core.DataStore
import androidx.datastore.preferences.core.Preferences
import androidx.datastore.preferences.core.booleanPreferencesKey
import androidx.datastore.preferences.core.edit
import androidx.datastore.preferences.core.intPreferencesKey
import androidx.datastore.preferences.core.longPreferencesKey
import androidx.datastore.preferences.core.stringPreferencesKey
import com.lumamedien.polder.core.SettingsStore
import com.lumamedien.polder.data.files.FolderBackupRules
import com.lumamedien.polder.data.pano.PanoDisplay
import kotlinx.coroutines.flow.Flow
import kotlinx.coroutines.flow.distinctUntilChanged
import kotlinx.coroutines.flow.first
import kotlinx.coroutines.flow.map
import javax.inject.Inject
import javax.inject.Singleton

/** Alle Einstellungen der App. */
data class AppSettings(
    val backupEnabled: Boolean = true,
    /** Sicherung nur im WLAN (unbegrenztes Netz). */
    val wifiOnly: Boolean = true,
    /** Videos nur beim Laden sichern (Bilder laufen weiter). */
    val videosOnlyWhileCharging: Boolean = true,
    /** Cache für große Vorschauen, Originale und Videos (MB). Wirksam ab nächstem App-Start. */
    val cacheSizeMb: Int = DEFAULT_CACHE_MB,
    /** Spaltenzahl der Zeitleiste (vom UI gemerkt). */
    val timelineColumns: Int = DEFAULT_COLUMNS,
    /** Berechtigungsabfrage beim ersten Start bereits gezeigt. */
    val permissionsAsked: Boolean = false,
    /** Darstellung der Alben-Übersicht: 1 = Liste, 2 oder 3 Spalten. */
    val albumColumns: Int = DEFAULT_ALBUM_COLUMNS,
    /**
     * „Speicher freigeben“: Originale auf dem Gerät entfernen, deren Cloud-Kopie geprüft ist und deren Aufnahme
     * älter als so viele Tage ist. [FREE_UP_NEVER] = aus (Standard), 0 = sofort.
     */
    val freeUpAfterDays: Int = FREE_UP_NEVER,
    /** Favoriten auch entfernen (Standard: Favoriten bleiben immer auf dem Gerät). */
    val freeUpFavorites: Boolean = false,
    /**
     * „Speicher freigeben“: endgültig löschen (MediaStore.createDeleteRequest) statt System-Papierkorb. Standard an –
     * die Cloud-Kopie ist geprüft und der Zweck ist Speicherplatz (der Papierkorb belegt ihn sonst noch 30 Tage).
     * Wirksamer Wert: bei Bestandsinstallationen bis zur Antwort auf die Rückfrage aus ([FreeUpPermanentConsent]).
     */
    val freeUpPermanent: Boolean = true,
    /** Bestandsinstallation: Rückfrage „Endgültig löschen statt Papierkorb?“ noch offen ([FreeUpPermanentConsent]). */
    val freeUpPermanentAsk: Boolean = false,
    /**
     * „Löschen“ eines Mediums: lokale Kopien mit geprüfter Cloud-Kopie endgültig vom Gerät entfernen statt in den
     * System-Papierkorb (Standard aus; die Cloud-Kopie geht wie immer in den Polder-Papierkorb).
     */
    val deleteLocalPermanent: Boolean = false,
    /** Ordnersicherung: Archive und Programme erst sichern, wenn sie so viele Tage alt sind (0 = sofort). */
    val folderBackupMinAgeDays: Int = FolderBackupRules.DEFAULT_MIN_AGE_DAYS,
) {
    companion object {
        const val DEFAULT_CACHE_MB = 2048
        const val DEFAULT_COLUMNS = 4
        /** Alben: 1 = Liste, 2 oder 3 = Raster (Standard wie Samsung: 3). */
        const val DEFAULT_ALBUM_COLUMNS = 3
        const val FREE_UP_NEVER = -1

        /** Stufen von „Speicher freigeben“: Nie, Sofort, 30 … 365 Tage. */
        val FREE_UP_LEVELS = listOf(FREE_UP_NEVER, 0, 30, 60, 90, 180, 365)
        const val MIN_COLUMNS = 1
        const val MAX_COLUMNS = 20
    }
}

@Singleton
class SettingsRepository @Inject constructor(
    @SettingsStore private val dataStore: DataStore<Preferences>,
) {
    val settings: Flow<AppSettings> = dataStore.data.map { p ->
        AppSettings(
            backupEnabled = p[BACKUP_ENABLED] ?: true,
            wifiOnly = p[WIFI_ONLY] ?: true,
            videosOnlyWhileCharging = p[VIDEOS_CHARGING] ?: true,
            cacheSizeMb = p[CACHE_MB] ?: AppSettings.DEFAULT_CACHE_MB,
            timelineColumns = p[COLUMNS] ?: AppSettings.DEFAULT_COLUMNS,
            permissionsAsked = p[PERMISSIONS_ASKED] ?: false,
            albumColumns = p[ALBUM_COLUMNS] ?: AppSettings.DEFAULT_ALBUM_COLUMNS,
            freeUpAfterDays = p[FREE_UP_DAYS] ?: AppSettings.FREE_UP_NEVER,
            freeUpFavorites = p[FREE_UP_FAVORITES] ?: false,
            freeUpPermanent = FreeUpPermanentConsent.effective(p[FREE_UP_PERMANENT], p[FREE_UP_PERMANENT_ASK] ?: false),
            freeUpPermanentAsk = FreeUpPermanentConsent.askOpen(p[FREE_UP_PERMANENT], p[FREE_UP_PERMANENT_ASK] ?: false),
            deleteLocalPermanent = p[DELETE_LOCAL_PERMANENT] ?: false,
            folderBackupMinAgeDays = FolderBackupRules.normalizeAgeDays(p[FOLDER_AGE_DAYS] ?: FolderBackupRules.DEFAULT_MIN_AGE_DAYS),
        )
    }.distinctUntilChanged()

    suspend fun current(): AppSettings = settings.first()

    /** Bereich „Dateien“: Raster mit Vorschaubildern statt Liste. */
    val filesGrid: Flow<Boolean> = dataStore.data.map { it[FILES_GRID] ?: false }.distinctUntilChanged()

    suspend fun setFilesGrid(value: Boolean) = dataStore.edit { it[FILES_GRID] = value }

    /** Darstellung der 360°-Ansicht (Rundumsicht, Rohansicht, Flach, Little Planet) – pro Gerät gemerkt. */
    val panoDisplay: Flow<PanoDisplay> = dataStore.data.map { PanoDisplay.fromId(it[PANO_DISPLAY]) }.distinctUntilChanged()

    suspend fun setPanoDisplay(value: PanoDisplay) = dataStore.edit { it[PANO_DISPLAY] = value.id }

    suspend fun setBackupEnabled(value: Boolean) = dataStore.edit { it[BACKUP_ENABLED] = value }
    suspend fun setWifiOnly(value: Boolean) = dataStore.edit { it[WIFI_ONLY] = value }
    suspend fun setVideosOnlyWhileCharging(value: Boolean) = dataStore.edit { it[VIDEOS_CHARGING] = value }
    suspend fun setCacheSizeMb(value: Int) = dataStore.edit { it[CACHE_MB] = value.coerceIn(256, 65536) }
    suspend fun setTimelineColumns(value: Int) =
        dataStore.edit { it[COLUMNS] = value.coerceIn(AppSettings.MIN_COLUMNS, AppSettings.MAX_COLUMNS) }
    suspend fun setPermissionsAsked(value: Boolean) = dataStore.edit { it[PERMISSIONS_ASKED] = value }
    suspend fun setAlbumColumns(value: Int) = dataStore.edit { it[ALBUM_COLUMNS] = value.coerceIn(1, 3) }
    suspend fun setFreeUpAfterDays(value: Int) =
        dataStore.edit { it[FREE_UP_DAYS] = if (value in AppSettings.FREE_UP_LEVELS) value else AppSettings.FREE_UP_NEVER }
    suspend fun setFreeUpFavorites(value: Boolean) = dataStore.edit { it[FREE_UP_FAVORITES] = value }
    /** Entscheidung speichern (Schalter oder Antwort auf die Rückfrage); beendet die Rückfrage. */
    suspend fun setFreeUpPermanent(value: Boolean) = dataStore.edit {
        it[FREE_UP_PERMANENT] = value
        it.remove(FREE_UP_PERMANENT_ASK)
    }
    suspend fun setDeleteLocalPermanent(value: Boolean) = dataStore.edit { it[DELETE_LOCAL_PERMANENT] = value }
    suspend fun setFolderBackupMinAgeDays(value: Int) =
        dataStore.edit { it[FOLDER_AGE_DAYS] = FolderBackupRules.normalizeAgeDays(value) }

    /** Zeitpunkt (ms) des letzten Hinweises „Medien verwalten fehlt“ (0 = noch nie); drosselt auf 1× pro Tag. */
    suspend fun manageMediaReminderAt(): Long = dataStore.data.first()[MANAGE_MEDIA_REMINDER_AT] ?: 0L
    suspend fun setManageMediaReminderAt(value: Long) = dataStore.edit { it[MANAGE_MEDIA_REMINDER_AT] = value }

    /** Zeitpunkt (ms) der letzten Aufforderung „Speicher freigeben“ (0 = noch nie); drosselt auf 1× in 7 Tagen. */
    suspend fun freeUpPromptAt(): Long = dataStore.data.first()[FREE_UP_PROMPT_AT] ?: 0L
    suspend fun setFreeUpPromptAt(value: Long) = dataStore.edit { it[FREE_UP_PROMPT_AT] = value }

    companion object {
        private val BACKUP_ENABLED = booleanPreferencesKey("backup_enabled")
        private val WIFI_ONLY = booleanPreferencesKey("wifi_only")
        private val VIDEOS_CHARGING = booleanPreferencesKey("videos_only_while_charging")
        private val CACHE_MB = intPreferencesKey("cache_size_mb")
        private val COLUMNS = intPreferencesKey("timeline_columns")
        private val PERMISSIONS_ASKED = booleanPreferencesKey("permissions_asked")
        private val ALBUM_COLUMNS = intPreferencesKey("album_columns")
        private val FREE_UP_DAYS = intPreferencesKey("free_up_after_days")
        private val FREE_UP_FAVORITES = booleanPreferencesKey("free_up_favorites")
        private val FREE_UP_PERMANENT = booleanPreferencesKey("free_up_permanent")
        private val FREE_UP_PERMANENT_ASK = booleanPreferencesKey("free_up_permanent_ask")
        private val DELETE_LOCAL_PERMANENT = booleanPreferencesKey("delete_local_permanent")
        private val FOLDER_AGE_DAYS = intPreferencesKey("folder_backup_min_age_days")
        private val MANAGE_MEDIA_REMINDER_AT = longPreferencesKey("manage_media_reminder_at")
        private val FREE_UP_PROMPT_AT = longPreferencesKey("free_up_prompt_at")
        private val FILES_GRID = booleanPreferencesKey("files_grid")
        private val PANO_DISPLAY = stringPreferencesKey("pano_display")

        /**
         * Einmalig beim ersten Lesen nach dem Update (vor jedem Zugriff, auch vor Schreibzugriffen): noch keine
         * Entscheidung zu „endgültig löschen statt Papierkorb“ → Neuinstallation (keine Einstellungen) bekommt den
         * Standard an, Bestandsinstallation die offene Rückfrage ([FreeUpPermanentConsent.initial]).
         */
        private val FREE_UP_PERMANENT_MIGRATION = object : DataMigration<Preferences> {
            override suspend fun shouldMigrate(currentData: Preferences): Boolean =
                currentData[FREE_UP_PERMANENT] == null && currentData[FREE_UP_PERMANENT_ASK] == null

            override suspend fun migrate(currentData: Preferences): Preferences {
                val out = currentData.toMutablePreferences()
                when (FreeUpPermanentConsent.initial(hasExistingSettings = currentData.asMap().isNotEmpty())) {
                    FreeUpPermanentConsent.Initial.DEFAULT_ON -> out[FREE_UP_PERMANENT] = true
                    FreeUpPermanentConsent.Initial.ASK -> out[FREE_UP_PERMANENT_ASK] = true
                }
                return out.toPreferences()
            }

            override suspend fun cleanUp() = Unit
        }

        /** Migrationen des Einstellungs-DataStores (`AppModules.settingsDataStore`). */
        val MIGRATIONS: List<DataMigration<Preferences>> = listOf(FREE_UP_PERMANENT_MIGRATION)
    }
}
