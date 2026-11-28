package com.lumamedien.polder.provider

import java.util.concurrent.locks.ReentrantLock
import kotlin.concurrent.withLock

/**
 * Pro Schlüssel läuft höchstens ein Block gleichzeitig; weitere Aufrufer mit demselben Schlüssel warten und
 * prüfen danach selbst, ob die Arbeit inzwischen erledigt ist (rein, unit-getestet). Die Sperre eines Schlüssels
 * wird freigegeben, sobald kein Aufrufer mehr wartet oder arbeitet (kein Speicherwachstum).
 */
class SingleFlight<K : Any> {

    private class Entry {
        val lock = ReentrantLock()
        var users = 0
    }

    private val entries = HashMap<K, Entry>()

    fun <T> run(key: K, block: () -> T): T {
        val entry = synchronized(entries) { entries.getOrPut(key) { Entry() }.also { it.users++ } }
        try {
            return entry.lock.withLock(block)
        } finally {
            synchronized(entries) {
                entry.users--
                if (entry.users == 0) entries.remove(key)
            }
        }
    }

    /** Anzahl aktuell gehaltener Schlüssel (für Tests). */
    fun activeKeys(): Int = synchronized(entries) { entries.size }
}
