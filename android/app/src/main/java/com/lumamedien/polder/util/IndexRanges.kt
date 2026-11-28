package com.lumamedien.polder.util

/**
 * Teile von [a], die nicht in [b] liegen (höchstens zwei Bereiche). Grundlage der Drag-Auswahl:
 * bei jeder Fingerbewegung werden nur die neu hinzugekommenen bzw. weggefallenen Indizes angefasst.
 * Beide Bereiche dürfen null oder leer sein.
 */
fun rangeMinus(a: IntRange?, b: IntRange?): List<IntRange> {
    if (a == null || a.isEmpty()) return emptyList()
    if (b == null || b.isEmpty()) return listOf(a)
    val parts = ArrayList<IntRange>(2)
    if (a.first < b.first) parts.add(a.first..minOf(a.last, b.first - 1))
    if (a.last > b.last) parts.add(maxOf(a.first, b.last + 1)..a.last)
    return parts
}

/**
 * Index → Monats-Beschriftung für Sprünge in nicht geladene Bereiche (Schnell-Scrollleiste).
 * [startIndices] sind die kumulierten Anfangsindizes der Monate (aufsteigend, erster = 0), [epochDays] ein Tag
 * je Monat; die Zuordnung ist eine Näherung (Überschriften zählen nicht mit), reicht aber für die Beschriftung.
 */
class MonthDirectory(private val startIndices: IntArray, private val epochDays: LongArray) {
    val isEmpty: Boolean get() = startIndices.isEmpty()

    /** Kalendertag eines Elements im Monat des Index oder null (leer). */
    fun epochDayAt(index: Int): Long? {
        if (startIndices.isEmpty()) return null
        var lo = 0
        var hi = startIndices.size - 1
        while (lo < hi) {
            val mid = (lo + hi + 1) ushr 1
            if (startIndices[mid] <= index) lo = mid else hi = mid - 1
        }
        return epochDays[lo]
    }

    companion object {
        val EMPTY = MonthDirectory(IntArray(0), LongArray(0))

        /** Aus Zählungen je Monat, neueste zuerst. */
        fun of(counts: List<Int>, epochDays: List<Long>): MonthDirectory {
            val starts = IntArray(counts.size)
            var sum = 0
            for (i in counts.indices) {
                starts[i] = sum
                sum += counts[i]
            }
            return MonthDirectory(starts, epochDays.toLongArray())
        }
    }
}
