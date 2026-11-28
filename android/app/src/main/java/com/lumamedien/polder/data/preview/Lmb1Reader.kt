package com.lumamedien.polder.data.preview

import java.io.DataInputStream
import java.io.IOException
import java.io.InputStream
import java.nio.ByteBuffer
import java.util.UUID

/** Ein Eintrag eines LMB1-Pakets. variant: 0 = thumb, 1 = large. */
class Lmb1Entry(val mediaId: String, val variant: Int, val data: ByteArray) {
    val isThumb: Boolean get() = variant == VARIANT_THUMB

    companion object {
        const val VARIANT_THUMB = 0
        const val VARIANT_LARGE = 1
    }
}

class Lmb1FormatException(message: String) : IOException(message)

/**
 * Streamender Parser für LMB1 (docs/FORMATE.md):
 * "LMB1" ‖ wiederholt { Medien-ID (16 Byte UUID) ‖ Variante (u8) ‖ Länge (u32 BE) ‖ Bilddaten }.
 * Reine Klasse ohne Android-Abhängigkeiten (unit-getestet).
 */
class Lmb1Reader(input: InputStream, private val maxEntryBytes: Int = DEFAULT_MAX_ENTRY) {
    private val din = DataInputStream(input)
    private var headerRead = false

    @Throws(IOException::class)
    private fun readHeader() {
        val magic = ByteArray(4)
        try {
            din.readFully(magic)
        } catch (e: java.io.EOFException) {
            throw Lmb1FormatException("Empty stream")
        }
        if (!magic.contentEquals(MAGIC)) throw Lmb1FormatException("Not LMB1 format")
        headerRead = true
    }

    /** Nächster Eintrag oder null am sauberen Ende. Abgeschnittene Einträge → IOException. */
    @Throws(IOException::class)
    fun next(): Lmb1Entry? {
        if (!headerRead) readHeader()
        val first = din.read()
        if (first < 0) return null
        val id = ByteArray(16)
        id[0] = first.toByte()
        din.readFully(id, 1, 15)
        val variant = din.readUnsignedByte()
        val length = din.readInt().toLong() and 0xFFFFFFFFL
        if (length > maxEntryBytes) throw Lmb1FormatException("Entry too large: $length")
        val data = ByteArray(length.toInt())
        din.readFully(data)
        return Lmb1Entry(uuidString(id), variant, data)
    }

    /** Alle Einträge nacheinander verarbeiten; liefert die Anzahl. */
    @Throws(IOException::class)
    fun forEachEntry(block: (Lmb1Entry) -> Unit): Int {
        var count = 0
        while (true) {
            val entry = next() ?: break
            block(entry)
            count++
        }
        return count
    }

    companion object {
        val MAGIC: ByteArray = byteArrayOf('L'.code.toByte(), 'M'.code.toByte(), 'B'.code.toByte(), '1'.code.toByte())
        const val DEFAULT_MAX_ENTRY = 16 * 1024 * 1024

        fun uuidString(bytes: ByteArray): String {
            require(bytes.size == 16)
            val bb = ByteBuffer.wrap(bytes)
            return UUID(bb.long, bb.long).toString()
        }

        fun uuidBytes(uuid: String): ByteArray {
            val u = UUID.fromString(uuid)
            return ByteBuffer.allocate(16).putLong(u.mostSignificantBits).putLong(u.leastSignificantBits).array()
        }
    }
}
