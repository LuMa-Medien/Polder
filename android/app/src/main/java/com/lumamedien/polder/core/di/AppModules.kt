package com.lumamedien.polder.core.di

import android.content.Context
import androidx.datastore.core.DataStore
import androidx.datastore.preferences.core.PreferenceDataStoreFactory
import androidx.datastore.preferences.core.Preferences
import androidx.datastore.preferences.preferencesDataStoreFile
import androidx.room.Room
import coil3.ImageLoader
import com.lumamedien.polder.BuildConfig
import com.lumamedien.polder.core.ApplicationScope
import com.lumamedien.polder.core.SessionStore
import com.lumamedien.polder.core.SettingsStore
import com.lumamedien.polder.data.auth.TokenStore
import com.lumamedien.polder.data.db.PolderDatabase
import com.lumamedien.polder.data.db.PolderMigrations
import com.lumamedien.polder.data.preview.PreviewStore
import com.lumamedien.polder.data.preview.ThumbnailGenerator
import com.lumamedien.polder.data.preview.coil.PolderImageLoaderFactory
import com.lumamedien.polder.data.remote.ApiUrls
import com.lumamedien.polder.data.remote.AuthInterceptor
import com.lumamedien.polder.data.remote.BaseUrlInterceptor
import com.lumamedien.polder.data.remote.LanguageInterceptor
import com.lumamedien.polder.data.remote.ServerAddress
import com.lumamedien.polder.data.remote.PolderApi
import com.lumamedien.polder.data.remote.SessionEvents
import com.lumamedien.polder.data.remote.SessionGuardInterceptor
import com.lumamedien.polder.data.remote.TokenProvider
import com.lumamedien.polder.data.settings.SettingsRepository
import com.lumamedien.polder.data.share.FileProviderShareLauncher
import com.lumamedien.polder.data.share.ShareLauncher
import com.lumamedien.polder.data.transfer.TransferInterceptor
import com.lumamedien.polder.data.transfer.TransferMonitor
import dagger.Binds
import dagger.Module
import dagger.Provides
import dagger.hilt.InstallIn
import dagger.hilt.android.qualifiers.ApplicationContext
import dagger.hilt.components.SingletonComponent
import kotlinx.coroutines.CoroutineScope
import kotlinx.coroutines.Dispatchers
import kotlinx.coroutines.SupervisorJob
import kotlinx.coroutines.runBlocking
import kotlinx.serialization.json.Json
import okhttp3.ConnectionPool
import okhttp3.MediaType.Companion.toMediaType
import okhttp3.OkHttpClient
import okhttp3.logging.HttpLoggingInterceptor
import retrofit2.Retrofit
import retrofit2.converter.kotlinx.serialization.asConverterFactory
import java.util.concurrent.TimeUnit
import javax.inject.Singleton

@Module
@InstallIn(SingletonComponent::class)
object AppModule {

    @Provides
    @Singleton
    @ApplicationScope
    fun applicationScope(): CoroutineScope = CoroutineScope(SupervisorJob() + Dispatchers.Default)

    @Provides
    @Singleton
    fun json(): Json = Json {
        ignoreUnknownKeys = true
        explicitNulls = false
        coerceInputValues = true
        encodeDefaults = true
        isLenient = true
    }

    @Provides
    @Singleton
    @SessionStore
    fun sessionDataStore(@ApplicationContext context: Context): DataStore<Preferences> =
        PreferenceDataStoreFactory.create(produceFile = { context.preferencesDataStoreFile("session") })

    @Provides
    @Singleton
    @SettingsStore
    fun settingsDataStore(@ApplicationContext context: Context): DataStore<Preferences> =
        PreferenceDataStoreFactory.create(
            migrations = SettingsRepository.MIGRATIONS,
            produceFile = { context.preferencesDataStoreFile("settings") },
        )

    @Provides
    @Singleton
    fun database(@ApplicationContext context: Context): PolderDatabase {
        discardForeignDatabase(context)
        return Room.databaseBuilder(context, PolderDatabase::class.java, PolderDatabase.NAME)
            .addMigrations(*PolderMigrations.ALL)
            .addCallback(PolderMigrations.CALLBACK)
            .build()
    }

    /**
     * Stammt die Datenbank von einem anderen Gerät (Geräteübertragung trotz dataExtractionRules, z. B. ältere
     * Übertragungswerkzeuge), passen ihre MediaStore-IDs nicht zu diesem Gerät → verwerfen (H4).
     * Erkennung: Markerdatei in noBackupFilesDir, die nie übertragen wird. Fehlt sie bei vorhandener Datenbank,
     * ist das entweder ein App-Update von einer Version ohne Marker (Datenbank behalten) oder eine frische
     * Installation mit übertragenen Daten (firstInstallTime == lastUpdateTime → verwerfen).
     */
    private fun discardForeignDatabase(context: Context) {
        val marker = java.io.File(context.noBackupFilesDir, "polder_install_marker")
        if (marker.exists()) return
        if (context.getDatabasePath(PolderDatabase.NAME).exists()) {
            val freshInstall = try {
                val info = context.packageManager.getPackageInfo(context.packageName, 0)
                info.firstInstallTime == info.lastUpdateTime
            } catch (_: Exception) {
                false
            }
            if (freshInstall) context.deleteDatabase(PolderDatabase.NAME)
        }
        try {
            marker.parentFile?.mkdirs()
            marker.writeText("1")
        } catch (_: java.io.IOException) {
            // Ohne Marker wird beim nächsten Start erneut geprüft
        }
    }
}

@Module
@InstallIn(SingletonComponent::class)
object NetworkModule {

    @Provides
    @Singleton
    fun tokenProvider(store: TokenStore): TokenProvider = store

    /**
     * Ein gemeinsamer Client für Retrofit, Coil und Media3: großzügige Timeouts für Uploads,
     * Authorization nur für den API-Host, zentrale 401/403-Erkennung.
     */
    @Provides
    @Singleton
    fun okHttpClient(tokens: TokenProvider, events: SessionEvents, transfers: TransferMonitor): OkHttpClient {
        val builder = OkHttpClient.Builder()
            .connectTimeout(30, TimeUnit.SECONDS)
            .readTimeout(120, TimeUnit.SECONDS)
            // Kein Fortschritt beim Schreiben → Verbindung tot (z. B. Netzwechsel): früh abbrechen und neu ansetzen
            .writeTimeout(60, TimeUnit.SECONDS)
            .callTimeout(0, TimeUnit.SECONDS)
            .connectionPool(ConnectionPool(8, 5, TimeUnit.MINUTES))
            .retryOnConnectionFailure(true)
            // Zuerst: Platzhalter-Adresse von Retrofit → eingetragener Server (vor der Token-Prüfung des Hosts)
            .addInterceptor(BaseUrlInterceptor())
            .addInterceptor(LanguageInterceptor())
            .addInterceptor(AuthInterceptor(tokens))
            .addInterceptor(SessionGuardInterceptor(tokens, events))
            // Zählt die Bytes beobachteter Anfragen (Ladeanzeige der Einzelansicht)
            .addInterceptor(TransferInterceptor(transfers))
        if (BuildConfig.DEBUG) {
            builder.addInterceptor(
                HttpLoggingInterceptor().apply {
                    level = HttpLoggingInterceptor.Level.BASIC
                    redactHeader("Authorization")
                    redactHeader("X-Backup-Unlock")
                },
            )
        }
        return builder.build()
    }

    @Provides
    @Singleton
    fun retrofit(client: OkHttpClient, json: Json): Retrofit = Retrofit.Builder()
        .baseUrl(ServerAddress.PLACEHOLDER_BASE)
        .client(client)
        .addConverterFactory(json.asConverterFactory("application/json".toMediaType()))
        .build()

    @Provides
    @Singleton
    fun polderApi(retrofit: Retrofit): PolderApi = retrofit.create(PolderApi::class.java)
}

@Module
@InstallIn(SingletonComponent::class)
object ImageModule {

    /** App-weiter Coil-ImageLoader (auch als SingletonImageLoader registriert, siehe PolderApp). */
    @Provides
    @Singleton
    fun imageLoader(
        @ApplicationContext context: Context,
        client: OkHttpClient,
        previewStore: PreviewStore,
        generator: ThumbnailGenerator,
        settings: SettingsRepository,
    ): ImageLoader =
        // Die Cache-Größe wird erst gelesen, wenn Coil den Disk-Cache braucht (auf einem Hintergrund-Thread) –
        // der erste Coil-Aufruf aus der Composition blockiert damit nicht mehr den Main-Thread (N5).
        PolderImageLoaderFactory.create(context, client, previewStore, generator) {
            val totalMb = runBlocking { settings.current().cacheSizeMb }
            // 60 % des Cache-Budgets für große Vorschauen und Originale
            totalMb.toLong() * 1024 * 1024 * 6 / 10
        }
}

@Module
@InstallIn(SingletonComponent::class)
abstract class ShareModule {
    /** Teilen über FileProvider (lokale URI direkt, sonst Original in cacheDir/share/). */
    @Binds
    @Singleton
    abstract fun shareLauncher(impl: FileProviderShareLauncher): ShareLauncher
}
