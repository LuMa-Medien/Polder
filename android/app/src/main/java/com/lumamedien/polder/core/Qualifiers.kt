package com.lumamedien.polder.core

import javax.inject.Qualifier

/** App-weiter CoroutineScope (SupervisorJob, lebt so lange wie der Prozess). */
@Qualifier
@Retention(AnnotationRetention.BINARY)
annotation class ApplicationScope

/** DataStore für Sitzung/Token. */
@Qualifier
@Retention(AnnotationRetention.BINARY)
annotation class SessionStore

/** DataStore für Einstellungen. */
@Qualifier
@Retention(AnnotationRetention.BINARY)
annotation class SettingsStore
