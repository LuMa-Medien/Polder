package com.lumamedien.polder.data.media

import org.junit.Assert.assertEquals
import org.junit.Assert.assertTrue
import org.junit.Test

/** Entscheidung „Papierkorb oder endgültig“ und Blockbildung für lokale Kopien. */
class LocalRemovalPolicyTest {

    @Test
    fun speicherFreigebenFolgtNurDerEinstellung() {
        assertEquals(LocalRemoval.DELETE, LocalRemovalPolicy.forFreeUp(permanentSetting = true))
        assertEquals(LocalRemoval.TRASH, LocalRemovalPolicy.forFreeUp(permanentSetting = false))
    }

    @Test
    fun loeschenEndgueltigNurMitEinstellungUndGepruefterKopie() {
        assertEquals(LocalRemoval.DELETE, LocalRemovalPolicy.forDelete(permanentSetting = true, verifiedCloudCopy = true))
        assertEquals(LocalRemoval.TRASH, LocalRemovalPolicy.forDelete(permanentSetting = true, verifiedCloudCopy = false))
        assertEquals(LocalRemoval.TRASH, LocalRemovalPolicy.forDelete(permanentSetting = false, verifiedCloudCopy = true))
        assertEquals(LocalRemoval.TRASH, LocalRemovalPolicy.forDelete(permanentSetting = false, verifiedCloudCopy = false))
    }

    @Test
    fun bloeckeHoechstens500UrisUndElementeBleibenZusammen() {
        val items = (1..1203).map { "e$it" to listOf("u$it") }
        val batches = LocalRemovalPolicy.batches(items)
        assertEquals(listOf(500, 500, 203), batches.map { b -> b.sumOf { it.second.size } })
        assertEquals(items, batches.flatten())

        // Element mit zwei URIs passt nicht mehr in den Rest des Blocks → kommt in den nächsten
        val mixed = listOf("a" to listOf(1, 2), "b" to listOf(3, 4), "c" to listOf(5))
        assertEquals(
            listOf(listOf("a"), listOf("b", "c")),
            LocalRemovalPolicy.batches(mixed, max = 3).map { b -> b.map { it.first } },
        )
    }

    @Test
    fun elementOhneUrisEntfaelltUndUebergrossesStehtAllein() {
        val items = listOf("leer" to emptyList(), "gross" to listOf(1, 2, 3, 4), "klein" to listOf(5))
        val batches = LocalRemovalPolicy.batches(items, max = 2)
        assertEquals(listOf(listOf("gross"), listOf("klein")), batches.map { b -> b.map { it.first } })
    }

    @Test
    fun planTrenntEndgueltigUndPapierkorb() {
        val items = listOf(
            "gesichert1" to listOf("u1"),
            "lokal" to listOf("u2"),
            "gesichert2" to listOf("u3", "u4"),
            "ohneUri" to emptyList(),
        )
        val verified = setOf("gesichert1", "gesichert2")
        val plan = LocalRemovalPolicy.planDelete(items, permanentSetting = true, isVerified = { it.first in verified })
        assertEquals(listOf(LocalRemoval.DELETE, LocalRemoval.TRASH), plan.map { it.removal })
        assertEquals(listOf("u1", "u3", "u4"), plan[0].uris)
        assertEquals(listOf("u2"), plan[1].uris)

        // Einstellung aus → alles in den Papierkorb, auch Gesichertes
        val off = LocalRemovalPolicy.planDelete(items, permanentSetting = false, isVerified = { true })
        assertTrue(off.all { it.removal == LocalRemoval.TRASH })
        assertEquals(listOf("u1", "u2", "u3", "u4"), off.flatMap { it.uris })
    }

    @Test
    fun planBildetBloeckeJeArt() {
        val items = (1..700).map { it to listOf(it) }
        val plan = LocalRemovalPolicy.planDelete(items, permanentSetting = true, isVerified = { it.first % 2 == 0 }, max = 200)
        // 350 gerade (endgültig) → 200 + 150; 350 ungerade (Papierkorb) → 200 + 150
        assertEquals(
            listOf(LocalRemoval.DELETE to 200, LocalRemoval.DELETE to 150, LocalRemoval.TRASH to 200, LocalRemoval.TRASH to 150),
            plan.map { it.removal to it.uris.size },
        )
    }

    @Test
    fun erneutePruefungSchicktNichtMehrSicheresInDenPapierkorb() {
        val batch = listOf("a" to listOf(1), "b" to listOf(2, 3), "c" to listOf(4))
        // b hat eine Datei verloren (z. B. Cloud-Kopie inzwischen im Papierkorb oder Datei geändert)
        val (keep, fallback) = LocalRemovalPolicy.recheck(batch, stillSafe = setOf(1, 2, 4))
        assertEquals(listOf("a", "c"), keep.map { it.first })
        assertEquals(listOf("b"), fallback.map { it.first })

        val (none, all) = LocalRemovalPolicy.recheck(batch, stillSafe = emptySet())
        assertTrue(none.isEmpty())
        assertEquals(batch, all)
    }

    @Test
    fun ohneFrischenServerstandBeimLoeschenAllesInDenPapierkorb() {
        val batch = listOf("a" to listOf(1), "b" to listOf(2, 3))
        // Lokal wäre alles sicher – aber ohne Netz/bei Fehler kein endgültiges Löschen
        val (keep, fallback) = LocalRemovalPolicy.recheckWithServer(batch, serverFresh = false, stillSafe = setOf(1, 2, 3))
        assertTrue(keep.isEmpty())
        assertEquals(batch, fallback)
    }

    @Test
    fun mitFrischemServerstandNurBestaetigtesEndgueltig() {
        val batch = listOf("a" to listOf(1), "b" to listOf(2, 3), "c" to listOf(4))
        // Nach dem Abgleich: b im Web in den Papierkorb (eine Datei nicht mehr sicher), c endgültig gelöscht
        val (keep, fallback) = LocalRemovalPolicy.recheckWithServer(batch, serverFresh = true, stillSafe = setOf(1, 2))
        assertEquals(listOf("a"), keep.map { it.first })
        assertEquals(listOf("b", "c"), fallback.map { it.first })
    }

    @Test
    fun freigebenEndgueltigNurMitFrischemServerstand() {
        val ids = listOf(1L, 2L, 3L)
        assertEquals(
            FreeUpPlan.ServerUnavailable,
            LocalRemovalPolicy.planFreeUp(ids, LocalRemoval.DELETE, safe = ids.toSet(), serverFresh = false),
        )
        // Nicht mehr Sicheres fällt aus dem Stapel (kein Ausweichen auf den Papierkorb)
        assertEquals(
            FreeUpPlan.Remove(LocalRemoval.DELETE, listOf(1L, 3L)),
            LocalRemovalPolicy.planFreeUp(ids, LocalRemoval.DELETE, safe = setOf(1L, 3L), serverFresh = true),
        )
        assertEquals(
            FreeUpPlan.NothingSafe,
            LocalRemovalPolicy.planFreeUp(ids, LocalRemoval.DELETE, safe = emptySet(), serverFresh = true),
        )
    }

    @Test
    fun freigebenInDenPapierkorbBrauchtKeinenServerstand() {
        val ids = (1L..600L).toList()
        val plan = LocalRemovalPolicy.planFreeUp(ids, LocalRemoval.TRASH, safe = ids.toSet(), serverFresh = false)
        assertEquals(FreeUpPlan.Remove(LocalRemoval.TRASH, (1L..500L).toList()), plan)
        assertEquals(
            FreeUpPlan.NothingSafe,
            LocalRemovalPolicy.planFreeUp(ids, LocalRemoval.TRASH, safe = setOf(9999L), serverFresh = false),
        )
    }
}
