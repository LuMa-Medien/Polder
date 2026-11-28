import java.util.Properties

plugins {
    alias(libs.plugins.android.application)
    alias(libs.plugins.kotlin.android)
    alias(libs.plugins.kotlin.compose)
    alias(libs.plugins.kotlin.serialization)
    alias(libs.plugins.ksp)
    alias(libs.plugins.hilt)
    alias(libs.plugins.androidx.room)
}

// Konfiguration aus local.properties (lokal), Gradle-Properties oder Umgebungsvariablen (CI)
val localProps = Properties().apply {
    val f = rootProject.file("local.properties")
    if (f.exists()) f.inputStream().use { load(it) }
}
fun cfg(key: String, default: String = ""): String =
    listOf(localProps.getProperty(key), project.findProperty(key) as String?, System.getenv(key))
        .firstOrNull { !it.isNullOrBlank() } ?: default

val keystoreProps = Properties().apply {
    val f = rootProject.file("keystore.properties")
    if (f.exists()) f.inputStream().use { load(it) }
}

android {
    namespace = "com.lumamedien.polder"
    compileSdk = 36

    defaultConfig {
        applicationId = "com.lumamedien.polder"
        minSdk = 30
        targetSdk = 36
        // Fortlaufende Versionsnummer (polder-build-clients setzt sie je Build), Name aus der Produktversion
        versionCode = cfg("POLDER_VERSION_CODE", "1").trim().toIntOrNull() ?: 1
        versionName = cfg("POLDER_VERSION_NAME", "0.1.0").trim().ifEmpty { "0.1.0" }

        // Keine fest eingebauten Server, Google- oder Firebase-Werte: Die App fragt nach der Server-Adresse und holt
        // Anmeldewege und Push-Werte vom Server (GET /auth/config). Baut eine Installation die App selbst, kann sie
        // ihre Adresse als Vorschlag mitgeben.
        buildConfigField("String", "DEFAULT_SERVER_URL", "\"${cfg("POLDER_SERVER_URL", "")}\"")
    }

    signingConfigs {
        if (keystoreProps.getProperty("storeFile") != null) {
            create("release") {
                storeFile = rootProject.file(keystoreProps.getProperty("storeFile"))
                storePassword = keystoreProps.getProperty("storePassword")
                keyAlias = keystoreProps.getProperty("keyAlias")
                keyPassword = keystoreProps.getProperty("keyPassword")
            }
        }
    }

    buildTypes {
        debug {
            applicationIdSuffix = ".debug"
            versionNameSuffix = "-debug"
            resValue("string", "app_name", "Polder (Debug)")
        }
        release {
            // R8 (Verkleinern/Optimieren) braucht viel Arbeitsspeicher: polder-build-clients baut auf Servern mit wenig
            // RAM mit -Ppolder.minify=false (größere APK, sonst gleich)
            val minify = providers.gradleProperty("polder.minify").orNull != "false"
            isMinifyEnabled = minify
            isShrinkResources = minify
            proguardFiles(getDefaultProguardFile("proguard-android-optimize.txt"), "proguard-rules.pro")
            signingConfig = signingConfigs.findByName("release")
            resValue("string", "app_name", "Polder")
        }
    }

    compileOptions {
        sourceCompatibility = JavaVersion.VERSION_17
        targetCompatibility = JavaVersion.VERSION_17
    }
    kotlinOptions {
        jvmTarget = "17"
        // Experimentelle APIs bewusst freigeschaltet (Material3, Foundation, Coroutines-Flow, Serialization)
        freeCompilerArgs += listOf(
            "-opt-in=androidx.compose.material3.ExperimentalMaterial3Api",
            "-opt-in=androidx.compose.foundation.ExperimentalFoundationApi",
            "-opt-in=kotlinx.coroutines.ExperimentalCoroutinesApi",
            "-opt-in=kotlinx.coroutines.FlowPreview",
            "-opt-in=kotlinx.serialization.ExperimentalSerializationApi",
        )
    }
    testOptions {
        unitTests.isReturnDefaultValues = true
    }
    // Lint-Prüfung beim Release-Build: auf dem Server abschaltbar (-Ppolder.releaseLint=false, spart Zeit und Speicher;
    // die Prüfungen laufen in der CI)
    lint {
        checkReleaseBuilds = providers.gradleProperty("polder.releaseLint").orNull != "false"
    }

    buildFeatures {
        compose = true
        buildConfig = true
    }
    packaging {
        resources.excludes += "/META-INF/{AL2.0,LGPL2.1}"
    }
}

// Room-Gradle-Plugin: Schema je Variante, kein Wettlauf zwischen kspDebug und kspRelease
room {
    schemaDirectory("$projectDir/schemas")
}

// PolderMigrationTest liest schemas/com.lumamedien.polder.data.db.PolderDatabase/<n>.json → Tests nach dem Kopieren
// der Schemas ausführen (nur Reihenfolge, keine Abhängigkeit; Task-Namen des Room-Plugins per Präfix)
tasks.withType<Test>().configureEach {
    mustRunAfter(tasks.matching { it.name.startsWith("copyRoomSchemas") })
    // Die Unit-Tests prüfen die deutschen Texte (Locale.getDefault() = de); englische Fälle übergeben ihr Locale ausdrücklich
    systemProperty("user.language", "de")
    systemProperty("user.country", "DE")
}

dependencies {
    implementation(libs.androidx.core.ktx)
    implementation(libs.androidx.appcompat)
    implementation(libs.androidx.lifecycle.runtime)
    implementation(libs.androidx.lifecycle.runtime.compose)
    implementation(libs.androidx.lifecycle.viewmodel.compose)
    implementation(libs.androidx.lifecycle.process)
    implementation(libs.androidx.activity.compose)
    implementation(platform(libs.compose.bom))
    implementation(libs.compose.ui)
    implementation(libs.compose.ui.graphics)
    implementation(libs.compose.ui.tooling.preview)
    implementation(libs.compose.foundation)
    implementation(libs.compose.material3)
    implementation(libs.compose.material.icons)
    debugImplementation(libs.compose.ui.tooling)
    implementation(libs.androidx.navigation.compose)

    implementation(libs.hilt.android)
    ksp(libs.hilt.compiler)
    implementation(libs.hilt.navigation.compose)
    implementation(libs.hilt.work)
    ksp(libs.hilt.work.compiler)

    implementation(libs.room.runtime)
    implementation(libs.room.ktx)
    implementation(libs.room.paging)
    ksp(libs.room.compiler)
    implementation(libs.work.runtime)
    implementation(libs.paging.runtime)
    implementation(libs.paging.compose)
    implementation(libs.datastore.preferences)

    implementation(libs.okhttp)
    implementation(libs.okhttp.logging)
    implementation(libs.retrofit)
    implementation(libs.retrofit.serialization)
    implementation(libs.kotlinx.serialization.json)
    implementation(libs.kotlinx.coroutines.android)

    implementation(libs.coil.compose)
    implementation(libs.coil.network.okhttp)
    implementation(libs.coil.video)

    implementation(libs.media3.exoplayer)
    implementation(libs.media3.ui)
    implementation(libs.media3.datasource.okhttp)
    implementation(libs.media3.database)

    implementation(libs.credentials)
    implementation(libs.credentials.play.services)
    implementation(libs.googleid)
    implementation(libs.exifinterface)

    implementation(platform(libs.firebase.bom))
    implementation(libs.firebase.messaging)

    testImplementation(libs.junit)
    testImplementation(libs.kotlinx.coroutines.test)
    testImplementation(libs.okhttp.mockwebserver)
    // Migrations-/SQL-Tests gegen echtes SQLite auf der JVM (PolderMigrationTest, BackupSqlTest)
    testImplementation(libs.sqlite.jdbc)
}
