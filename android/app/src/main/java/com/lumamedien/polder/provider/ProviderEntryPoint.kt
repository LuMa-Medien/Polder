package com.lumamedien.polder.provider

import android.content.Context
import dagger.hilt.EntryPoint
import dagger.hilt.InstallIn
import dagger.hilt.android.EntryPointAccessors
import dagger.hilt.components.SingletonComponent

/** Hilt-Zugang für ContentProvider (sie werden vor Application.onCreate erzeugt, daher kein @AndroidEntryPoint). */
@EntryPoint
@InstallIn(SingletonComponent::class)
interface ProviderEntryPoint {
    fun backend(): ProviderBackend
}

/** Erst bei der ersten Anfrage aufrufen, nicht in ContentProvider.onCreate. */
fun providerBackend(context: Context): ProviderBackend =
    EntryPointAccessors.fromApplication(context.applicationContext, ProviderEntryPoint::class.java).backend()
