import java.util.Properties

plugins {
    id("com.android.application")
    id("org.jetbrains.kotlin.android")
}

// The panel gives the version with a hash of the source, so it knows which phones are out of date.
val release = rootProject.file("VERSION").readText().trim()
val version = (findProperty("spherealm.version") as String?) ?: release

// Every version has to be signed with the same key. The panel makes one and passes it in the
// environment; by hand: keystore.properties with storeFile, storePassword, keyAlias, keyPassword.
val signing = Properties().apply {
    rootProject.file("keystore.properties").takeIf { it.exists() }?.inputStream()?.use { load(it) }
    System.getenv("SPHEREALM_KEYSTORE")?.let {
        val password = System.getenv("SPHEREALM_KEY_PASSWORD")
        setProperty("storeFile", it)
        setProperty("storePassword", password)
        setProperty("keyAlias", "spherealm")
        setProperty("keyPassword", password)
    }
}

android {
    namespace = "app.spherealm.agent"
    compileSdk = 35

    defaultConfig {
        applicationId = "app.spherealm.agent"
        minSdk = 26
        targetSdk = 35
        versionName = version
        versionCode = release.split(".").map { it.toInt() }.let { (major, minor, patch) -> major * 10000 + minor * 100 + patch }
    }
    signingConfigs {
        if (!signing.isEmpty) create("release") {
            storeFile = rootProject.file(signing.getProperty("storeFile"))
            storePassword = signing.getProperty("storePassword")
            keyAlias = signing.getProperty("keyAlias")
            keyPassword = signing.getProperty("keyPassword")
        }
    }
    buildTypes {
        release { signingConfig = signingConfigs.findByName("release") }
    }
    buildFeatures { buildConfig = true }
    compileOptions {
        sourceCompatibility = JavaVersion.VERSION_17
        targetCompatibility = JavaVersion.VERSION_17
    }
    kotlinOptions { jvmTarget = "17" }
}

dependencies {
    implementation("com.squareup.okhttp3:okhttp:4.12.0")
    testImplementation("junit:junit:4.13.2")
    testImplementation("org.json:json:20240303") // Android only has stubs of it in unit tests
}
