package com.lumamedien.polder.data.auth

import android.security.keystore.KeyGenParameterSpec
import android.security.keystore.KeyProperties
import android.util.Base64
import androidx.datastore.core.DataStore
import androidx.datastore.preferences.core.Preferences
import androidx.datastore.preferences.core.edit
import androidx.datastore.preferences.core.stringPreferencesKey
import com.lumamedien.polder.core.SessionStore
import com.lumamedien.polder.data.remote.TokenProvider
import com.lumamedien.polder.data.remote.dto.UserDto
import kotlinx.coroutines.flow.Flow
import kotlinx.coroutines.flow.first
import kotlinx.coroutines.flow.map
import kotlinx.coroutines.runBlocking
import kotlinx.serialization.json.Json
import java.security.GeneralSecurityException
import java.security.KeyStore
import javax.crypto.Cipher
import javax.crypto.KeyGenerator
import javax.crypto.SecretKey
import javax.crypto.spec.GCMParameterSpec
import javax.inject.Inject
import javax.inject.Singleton

/** AES-256-GCM mit Schlüssel im Android Keystore (nicht exportierbar). */
internal object TokenCipher {
    private const val KEYSTORE = "AndroidKeyStore"
    private const val ALIAS = "polder_session_token_key"
    private const val TRANSFORMATION = "AES/GCM/NoPadding"
    private const val IV_LENGTH = 12
    private const val TAG_BITS = 128

    private fun key(): SecretKey {
        val ks = KeyStore.getInstance(KEYSTORE).apply { load(null) }
        (ks.getEntry(ALIAS, null) as? KeyStore.SecretKeyEntry)?.let { return it.secretKey }
        val generator = KeyGenerator.getInstance(KeyProperties.KEY_ALGORITHM_AES, KEYSTORE)
        generator.init(
            KeyGenParameterSpec.Builder(ALIAS, KeyProperties.PURPOSE_ENCRYPT or KeyProperties.PURPOSE_DECRYPT)
                .setBlockModes(KeyProperties.BLOCK_MODE_GCM)
                .setEncryptionPaddings(KeyProperties.ENCRYPTION_PADDING_NONE)
                .setKeySize(256)
                .build(),
        )
        return generator.generateKey()
    }

    fun encrypt(plain: String): String {
        val cipher = Cipher.getInstance(TRANSFORMATION)
        cipher.init(Cipher.ENCRYPT_MODE, key())
        val iv = cipher.iv
        val ct = cipher.doFinal(plain.toByteArray(Charsets.UTF_8))
        return Base64.encodeToString(iv + ct, Base64.NO_WRAP)
    }

    /** null, wenn nicht entschlüsselbar (z. B. Schlüssel nach Neuinstallation weg). */
    fun decrypt(encoded: String): String? = try {
        val all = Base64.decode(encoded, Base64.NO_WRAP)
        if (all.size <= IV_LENGTH) {
            null
        } else {
            val cipher = Cipher.getInstance(TRANSFORMATION)
            cipher.init(Cipher.DECRYPT_MODE, key(), GCMParameterSpec(TAG_BITS, all.copyOfRange(0, IV_LENGTH)))
            String(cipher.doFinal(all.copyOfRange(IV_LENGTH, all.size)), Charsets.UTF_8)
        }
    } catch (_: GeneralSecurityException) {
        null
    } catch (_: IllegalArgumentException) {
        null
    }
}

/** Kontostatus ohne gültige Sitzung (Server hat 403 geliefert). */
enum class AccountStatus { NONE, PENDING, BLOCKED }

/**
 * Speichert das Sitzungs-Token AES-GCM-verschlüsselt (Keystore) in DataStore, dazu das User-Objekt
 * und den letzten Kontostatus (wartend/gesperrt).
 */
@Singleton
class TokenStore @Inject constructor(
    @SessionStore private val dataStore: DataStore<Preferences>,
    private val json: Json,
) : TokenProvider {

    @Volatile private var cached: String? = null
    @Volatile private var loaded = false
    private val lock = Any()

    /** Blockierend (einmalig) – für Interceptoren auf OkHttp-Threads. */
    override fun currentToken(): String? {
        if (!loaded) {
            synchronized(lock) {
                if (!loaded) {
                    cached = runBlocking { readToken() }
                    loaded = true
                }
            }
        }
        return cached
    }

    private suspend fun readToken(): String? {
        val enc = dataStore.data.first()[KEY_TOKEN] ?: return null
        return TokenCipher.decrypt(enc)
    }

    val user: Flow<UserDto?> = dataStore.data.map { prefs ->
        prefs[KEY_USER]?.let { runCatching { json.decodeFromString(UserDto.serializer(), it) }.getOrNull() }
    }

    /** Snapshot für die Zustandsberechnung. */
    data class Snapshot(val hasToken: Boolean, val user: UserDto?, val status: AccountStatus, val email: String?)

    /**
     * „Angemeldet“ nur, wenn das Token auch entschlüsselbar ist: Nach einer Geräteübertragung (D2D) oder einem
     * Keystore-Verlust steht das Chiffrat noch da, der Schlüssel aber nicht – dann gilt die App als abgemeldet
     * (statt „angemeldet ohne Token“, in dem still nichts gesichert würde, H4).
     */
    val snapshot: Flow<Snapshot> = dataStore.data.map { prefs ->
        val token = prefs[KEY_TOKEN]
        Snapshot(
            hasToken = token != null && TokenCipher.decrypt(token) != null,
            user = prefs[KEY_USER]?.let { runCatching { json.decodeFromString(UserDto.serializer(), it) }.getOrNull() },
            status = prefs[KEY_STATUS]?.let { runCatching { AccountStatus.valueOf(it) }.getOrNull() } ?: AccountStatus.NONE,
            email = prefs[KEY_EMAIL],
        )
    }

    suspend fun saveSession(token: String, user: UserDto, expiresAt: String?) {
        val enc = TokenCipher.encrypt(token)
        dataStore.edit { prefs ->
            prefs[KEY_TOKEN] = enc
            prefs[KEY_USER] = json.encodeToString(UserDto.serializer(), user)
            prefs[KEY_EMAIL] = user.email
            prefs[KEY_STATUS] = AccountStatus.NONE.name
            if (expiresAt != null) prefs[KEY_EXPIRES] = expiresAt else prefs.remove(KEY_EXPIRES)
        }
        synchronized(lock) {
            cached = token
            loaded = true
        }
    }

    suspend fun updateUser(user: UserDto) {
        dataStore.edit { it[KEY_USER] = json.encodeToString(UserDto.serializer(), user) }
    }

    /** Token löschen; optional Kontostatus (wartend/gesperrt) merken. */
    suspend fun clearSession(status: AccountStatus = AccountStatus.NONE, email: String? = null) {
        synchronized(lock) {
            cached = null
            loaded = true
        }
        dataStore.edit { prefs ->
            prefs.remove(KEY_TOKEN)
            prefs.remove(KEY_EXPIRES)
            prefs[KEY_STATUS] = status.name
            if (status == AccountStatus.NONE) prefs.remove(KEY_USER)
            if (email != null) prefs[KEY_EMAIL] = email
        }
    }

    suspend fun lastEmail(): String? = dataStore.data.first()[KEY_EMAIL]

    companion object {
        private val KEY_TOKEN = stringPreferencesKey("token_enc")
        private val KEY_USER = stringPreferencesKey("user_json")
        private val KEY_EXPIRES = stringPreferencesKey("expires_at")
        private val KEY_STATUS = stringPreferencesKey("account_status")
        private val KEY_EMAIL = stringPreferencesKey("last_email")
    }
}
