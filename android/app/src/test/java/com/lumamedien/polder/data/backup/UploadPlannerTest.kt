package com.lumamedien.polder.data.backup

import org.junit.Assert.assertEquals
import org.junit.Assert.assertNull
import org.junit.Test
import java.io.ByteArrayInputStream

class UploadPlannerTest {

    private val mib = 1024L * 1024

    @Test
    fun chunkSizeDefaultsAndBounds() {
        assertEquals(8 * mib, UploadPlanner.effectiveChunkSize(null))
        assertEquals(8 * mib, UploadPlanner.effectiveChunkSize(0))
        assertEquals(16 * mib, UploadPlanner.effectiveChunkSize(64 * mib))
        assertEquals(256 * 1024L, UploadPlanner.effectiveChunkSize(1))
        assertEquals(4 * mib, UploadPlanner.effectiveChunkSize(4 * mib))
    }

    @Test
    fun chunksCoverFileExactly() {
        val size = 20 * mib + 5
        var offset = 0L
        val plans = ArrayList<ChunkPlan>()
        while (true) {
            val p = UploadPlanner.nextChunk(offset, size, 8 * mib) ?: break
            plans.add(p)
            offset = p.offset + p.length
        }
        assertEquals(listOf(ChunkPlan(0, 8 * mib), ChunkPlan(8 * mib, 8 * mib), ChunkPlan(16 * mib, 4 * mib + 5)), plans)
        assertEquals(size, offset)
    }

    @Test
    fun resumeFromServerOffset() {
        assertEquals(ChunkPlan(3 * mib, 7 * mib), UploadPlanner.nextChunk(3 * mib, 10 * mib, 8 * mib))
        assertNull(UploadPlanner.nextChunk(10 * mib, 10 * mib, 8 * mib))
    }

    @Test
    fun emptyFileHasNoChunks() {
        assertNull(UploadPlanner.nextChunk(0, 0, 8 * mib))
    }

    @Test
    fun patchSuccessUsesHeaderOffset() {
        val plan = ChunkPlan(0, 8 * mib)
        assertEquals(PatchDecision.Advance(8 * mib), UploadPlanner.afterPatch(plan, 20 * mib, 204, 8 * mib, null, null))
        // ohne Header: Offset + Länge
        assertEquals(PatchDecision.Advance(8 * mib), UploadPlanner.afterPatch(plan, 20 * mib, 204, null, null, null))
        // Server meldet weniger als gesendet → dort weitermachen
        assertEquals(PatchDecision.Advance(5 * mib), UploadPlanner.afterPatch(plan, 20 * mib, 204, 5 * mib, null, null))
    }

    @Test
    fun patchSuccessWithImplausibleOffsetQueriesStatus() {
        val plan = ChunkPlan(0, 8 * mib)
        assertEquals(PatchDecision.QueryStatus, UploadPlanner.afterPatch(plan, 4 * mib, 204, 99 * mib, null, null))
    }

    @Test
    fun offsetMismatchResyncs() {
        val plan = ChunkPlan(8 * mib, 8 * mib)
        assertEquals(PatchDecision.Resync(3 * mib), UploadPlanner.afterPatch(plan, 20 * mib, 409, null, "offset_mismatch", 3 * mib))
        assertEquals(PatchDecision.QueryStatus, UploadPlanner.afterPatch(plan, 20 * mib, 409, null, "offset_mismatch", null))
    }

    @Test
    fun busyUploadWaitsInsteadOfLooping() {
        val plan = ChunkPlan(88 * mib, 8 * mib)
        // Server: 409 mit genau dem gesendeten Offset = Upload gerade von anderer Verbindung gesperrt
        assertEquals(PatchDecision.Busy, UploadPlanner.afterPatch(plan, 200 * mib, 409, null, "offset_mismatch", 88 * mib))
        assertEquals(5_000L, UploadPlanner.busyDelayMillis(0))
        assertEquals(10_000L, UploadPlanner.busyDelayMillis(1))
        assertEquals(30_000L, UploadPlanner.busyDelayMillis(5))
    }

    @Test
    fun goneUploadRestarts() {
        assertEquals(PatchDecision.Restart, UploadPlanner.afterPatch(ChunkPlan(0, 1), 1, 404, null, "not_found", null))
    }

    @Test
    fun otherErrorsFail() {
        assertEquals(PatchDecision.Fail, UploadPlanner.afterPatch(ChunkPlan(0, 1), 1, 413, null, "payload_too_large", null))
        assertEquals(PatchDecision.Fail, UploadPlanner.afterPatch(ChunkPlan(0, 1), 1, 409, null, "conflict", null))
    }

    @Test
    fun backoffGrowsAndIsCapped() {
        assertEquals(120_000L, UploadPlanner.backoffMillis(1))
        assertEquals(240_000L, UploadPlanner.backoffMillis(2))
        assertEquals(6L * 60 * 60 * 1000, UploadPlanner.backoffMillis(50))
    }

    @Test
    fun sha256OfKnownValues() {
        assertEquals(
            "e3b0c44298fc1c149afbf4c8996fb92427ae41e4649b934ca495991b7852b855",
            Sha256.hex(ByteArrayInputStream(ByteArray(0))),
        )
        var counted = 0L
        assertEquals(
            "ba7816bf8f01cfea414140de5dae2223b00361a396177a9cb410ff61f20015ad",
            Sha256.hex(ByteArrayInputStream("abc".toByteArray())) { counted += it },
        )
        assertEquals(3L, counted)
    }
}
