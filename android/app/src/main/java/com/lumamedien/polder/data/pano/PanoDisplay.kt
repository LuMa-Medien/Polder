package com.lumamedien.polder.data.pano

/**
 * Darstellung der 360°-Ansicht (docs/API.md „Darstellungen“, nur clientseitig): umschaltbar während der Wiedergabe,
 * ohne Neuladen – es ändern sich nur Shader-Parameter ([shaderMode], PanoShaders). Die Wahl gilt für Fotos und
 * Videos und wird pro Gerät gemerkt ([id] im DataStore).
 */
enum class PanoDisplay(val id: String, val shaderMode: Int) {
    /** Drehbare Rundumsicht (Standard). */
    SPHERE("sphere", 0),

    /** Bild/Video wie gespeichert (z. B. zwei Linsenkreise nebeneinander), eingepasst. */
    RAW("raw", 1),

    /** Ganze Umgebung als entzerrtes 2:1-Panorama (equirektangular), eingepasst; Ziehen verschiebt waagerecht. */
    FLAT("flat", 2),

    /** Stereografische Projektion nach unten („Little Planet“). */
    PLANET("planet", 3),
    ;

    /** Ziehen dreht bzw. verschiebt die Ansicht (die Rohansicht steht still). */
    val draggable: Boolean get() = this != RAW

    /** Pinch zoomt (Flach und Rohansicht sind immer eingepasst). */
    val zoomable: Boolean get() = this == SPHERE || this == PLANET

    /** „Bewegen zum Umsehen“ nur in der Rundumsicht. */
    val gyro: Boolean get() = this == SPHERE

    companion object {
        val DEFAULT = SPHERE

        /** Gespeicherter Wert → Darstellung; unbekannt/fehlend → [DEFAULT]. */
        fun fromId(id: String?): PanoDisplay = entries.firstOrNull { it.id == id } ?: DEFAULT
    }
}
