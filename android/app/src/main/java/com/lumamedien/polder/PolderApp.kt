package com.lumamedien.polder

import android.app.Application
import android.content.Context
import androidx.hilt.work.HiltWorkerFactory
import androidx.work.Configuration
import coil3.ImageLoader
import coil3.PlatformContext
import coil3.SingletonImageLoader
import com.lumamedien.polder.core.AppLanguage
import com.lumamedien.polder.core.AppStartup
import com.lumamedien.polder.data.push.FcmManager
import com.lumamedien.polder.data.push.NotificationChannels
import com.lumamedien.polder.data.remote.ServerAddress
import dagger.hilt.android.HiltAndroidApp
import javax.inject.Inject

@HiltAndroidApp
class PolderApp : Application(), Configuration.Provider, SingletonImageLoader.Factory {

    @Inject lateinit var workerFactory: HiltWorkerFactory

    @Inject lateinit var imageLoader: dagger.Lazy<ImageLoader>

    @Inject lateinit var startup: AppStartup

    /** WorkManager mit Hilt-Workern (Default-Initializer ist im Manifest entfernt). */
    override val workManagerConfiguration: Configuration
        get() = Configuration.Builder()
            .setWorkerFactory(workerFactory)
            .build()

    /** Coil nutzt überall denselben ImageLoader (Auth-OkHttp, eigene Fetcher). */
    override fun newImageLoader(context: PlatformContext): ImageLoader = imageLoader.get()

    override fun attachBaseContext(base: Context) {
        super.attachBaseContext(AppLanguage.wrap(base))
    }

    override fun onCreate() {
        super.onCreate()
        AppLanguage.applyStored(this)
        ServerAddress.init(this)
        NotificationChannels.createAll(this)
        FcmManager.initialize(this)
        startup.onAppCreate()
    }
}
