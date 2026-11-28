package com.lumamedien.polder.data.auth

import com.lumamedien.polder.data.remote.dto.AuthConfigDto
import kotlinx.serialization.json.Json
import org.junit.Assert.assertEquals
import org.junit.Assert.assertFalse
import org.junit.Assert.assertNull
import org.junit.Assert.assertTrue
import org.junit.Test

/** Module des Servers (GET /auth/config → modules): ohne Angabe alles aktiv, sonst nur die genannten. */
class ServerModulesTest {

    // Gleiche Konfiguration wie AppModule.json()
    private val json = Json {
        ignoreUnknownKeys = true
        explicitNulls = false
        coerceInputValues = true
        encodeDefaults = true
        isLenient = true
    }

    @Test
    fun ohneAngabeIstAllesAktiv() {
        val m = ServerModules()
        assertTrue(m.backup && m.dashboard && m.photos && m.drive && m.devices)
        assertNull(m.encode())
    }

    @Test
    fun nurGenannteModuleSindAktiv() {
        val m = ServerModules.of(listOf("photos", "drive"))
        assertTrue(m.photos)
        assertTrue(m.drive)
        assertFalse(m.backup)
        assertFalse(m.dashboard)
        assertFalse("Geräte-Basis braucht backup oder dashboard", m.devices)
    }

    @Test
    fun geraeteBasisGiltBeiBackupOderDashboard() {
        assertTrue(ServerModules.of(listOf("backup")).devices)
        assertTrue(ServerModules.of(listOf("dashboard")).devices)
        assertFalse(ServerModules.of(listOf("photos")).devices)
    }

    @Test
    fun unbekannteNamenUndGrossschreibungWerdenBehandelt() {
        val m = ServerModules.of(listOf(" Photos ", "xyz", "DRIVE"))
        assertEquals(setOf("photos", "drive"), m.enabled)
    }

    @Test
    fun leereListeBedeutetNichtsAktiv() {
        val m = ServerModules.of(emptyList())
        assertFalse(m.photos || m.drive || m.backup || m.dashboard)
    }

    @Test
    fun ablageUndWiederherstellung() {
        val m = ServerModules.of(listOf("drive", "backup"))
        assertEquals("backup,drive", m.encode())
        assertEquals(m, ServerModules.parse(m.encode()))
        assertEquals(ServerModules(), ServerModules.parse(null))
        assertEquals(ServerModules.of(emptyList()), ServerModules.parse(""))
    }

    @Test
    fun authConfigMitUndOhneModules() {
        val withModules = json.decodeFromString(
            AuthConfigDto.serializer(),
            """{"instanceName":"Archiv","setupRequired":false,"login":{"password":true,"registration":"closed"},"push":{"fcm":null},"modules":["backup","photos"]}""",
        )
        assertEquals(listOf("backup", "photos"), withModules.modules)
        val older = json.decodeFromString(
            AuthConfigDto.serializer(),
            """{"instanceName":"Archiv","setupRequired":false,"login":{"password":true,"registration":"closed"},"push":{"fcm":null}}""",
        )
        assertNull(older.modules)
        assertTrue("älterer Server: alle Module", ServerModules.of(older.modules).photos)
    }

    @Test
    fun rechteBlendenBereicheAus() {
        val m = ServerModules.of(listOf("backup", "dashboard", "photos", "drive"))
        assertTrue("ohne Angabe: alles erlaubt", m.photos && m.drive && m.backup && m.dashboard && m.canPair)
        val viewer = m.copy(permissions = setOf("devices.view", "backup.view", "dashboard.view"))
        assertTrue(viewer.backup && viewer.dashboard && viewer.devices)
        assertFalse("kein Recht photos.use", viewer.photos)
        assertFalse("kein Recht drive.use", viewer.drive)
        assertFalse("kein Recht devices.pair", viewer.canPair)
        assertTrue(viewer.can("backup.view"))
        assertFalse(viewer.can("backup.configure"))
    }

    @Test
    fun rechteUndModuleWirkenZusammen() {
        // Recht vorhanden, Modul aber abgeschaltet: Bereich bleibt aus
        val m = ServerModules(setOf("drive"), setOf("photos.use", "drive.use", "devices.pair"))
        assertTrue(m.drive)
        assertFalse(m.photos)
        assertFalse("Geräte-Basis braucht backup oder dashboard", m.canPair)
        // keine Rechte: nichts
        assertFalse(ServerModules(null, emptySet()).drive)
    }

    @Test
    fun rechteAblageUndWiederherstellung() {
        val m = ServerModules.of(listOf("drive", "backup")).copy(permissions = setOf("drive.use", "backup.view"))
        assertEquals("backup.view,drive.use", m.encodePermissions())
        assertEquals(m, ServerModules.parse(m.encode(), m.encodePermissions()))
        assertEquals(ServerModules(), ServerModules.parse(null, null))
        assertEquals(setOf("a"), ServerModules.parse(null, "a").permissions)
    }

    @Test
    fun meMitUndOhneRechte() {
        val withPerms = json.decodeFromString(
            com.lumamedien.polder.data.remote.dto.UserDto.serializer(),
            """{"id":1,"email":"a@example.org","isAdmin":false,"status":"active","permissions":["photos.use","drive.use"],"role":{"id":1,"key":"standard"},"limits":{}}""",
        )
        assertEquals(listOf("photos.use", "drive.use"), withPerms.permissions)
        val older = json.decodeFromString(
            com.lumamedien.polder.data.remote.dto.UserDto.serializer(),
            """{"id":1,"email":"a@example.org","isAdmin":false,"status":"active"}""",
        )
        assertNull(older.permissions)
    }
}
