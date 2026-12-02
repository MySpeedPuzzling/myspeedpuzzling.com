import java.net.URI
import java.util.Properties
import org.jetbrains.kotlin.gradle.dsl.JvmTarget

plugins {
    id("com.android.application")
    id("org.jetbrains.kotlin.android")
    id("org.jetbrains.kotlin.plugin.compose")
}

// Which site the app shows. Debug: the local Docker stack through `adb reverse tcp:8080 tcp:8080`
// (docs/features/mobile-apps/development.md); release: production. Override with -Pmsp.baseUrl=...
val debugBaseUrl = (findProperty("msp.baseUrl") as String?) ?: "http://localhost:8080"
val releaseBaseUrl = (findProperty("msp.releaseBaseUrl") as String?) ?: "https://myspeedpuzzling.com"
// The host whose links open the app (App Links) and that receives the social sign-in's https callback: the release
// site's host. A debug build claims production links too (unverified - approve by hand: development.md) and opens them
// on its own base URL
val releaseLinkHost: String = URI(releaseBaseUrl).host
val debugLinkHost = (findProperty("msp.linkHost") as String?) ?: "myspeedpuzzling.com"

// Store billing: the `store-subscription` bridge component (docs/features/mobile-apps/store-billing-bridge.md).
// -Pmsp.storeBilling=false builds the library-only bundle (V1-PLAN WP1): billing-ktx and its BILLING permission stay in,
// no component is registered (so the user agent does not advertise it) and nothing creates a BillingClient.
val storeBilling = ((findProperty("msp.storeBilling") as String?) ?: "true").toBoolean()

// Release signing: android/keystore.properties locally, environment variables in CI. Never in git.
val keystoreProperties = Properties().apply {
    val file = rootProject.file("keystore.properties")
    if (file.exists()) file.inputStream().use { load(it) }
}
fun signingValue(key: String, env: String): String? = keystoreProperties.getProperty(key) ?: System.getenv(env)

// Firebase (FCM only - docs/features/mobile-apps/push-notifications.md): the client config android/app/google-services.json
// is not in git (gitignored; CI writes it from the GOOGLE_SERVICES_JSON secret). Read here instead of the Google services
// plugin: the four string resources Firebase's init provider looks for. Without the file the app builds and simply does
// not offer push. The Debug build (.debug) uses the release client's ids.
val firebaseResources: Map<String, String> = rootProject.file("app/google-services.json").let { file ->
    if (!file.exists()) return@let emptyMap()
    @Suppress("UNCHECKED_CAST")
    val json = groovy.json.JsonSlurper().parse(file) as Map<String, Any?>
    val project = json["project_info"] as Map<String, Any?>
    val clients = json["client"] as List<Map<String, Any?>>
    val client = clients.firstOrNull {
        ((it["client_info"] as Map<String, Any?>)["android_client_info"] as Map<String, Any?>)["package_name"] == "com.myspeedpuzzling.app"
    } ?: clients.first()
    val apiKey = ((client["api_key"] as List<Map<String, Any?>>).first())["current_key"] as String
    mapOf(
        "google_app_id" to ((client["client_info"] as Map<String, Any?>)["mobilesdk_app_id"] as String),
        "gcm_defaultSenderId" to (project["project_number"] as String),
        "google_api_key" to apiKey,
        "project_id" to (project["project_id"] as String),
    )
}

android {
    namespace = "com.myspeedpuzzling.app"
    compileSdk = 36

    defaultConfig {
        applicationId = "com.myspeedpuzzling.app"
        minSdk = 28
        targetSdk = 36
        // CI passes -Pmsp.versionCode=<run number>; every Play upload needs a higher one
        versionCode = ((findProperty("msp.versionCode") as String?) ?: "1").toInt()
        versionName = (findProperty("msp.versionName") as String?) ?: "1.0.0"
        testInstrumentationRunner = "androidx.test.runner.AndroidJUnitRunner"
        firebaseResources.forEach { (name, value) -> resValue("string", name, value) }
        buildConfigField("boolean", "STORE_BILLING", "$storeBilling")
    }

    signingConfigs {
        create("release") {
            val storePath = signingValue("storeFile", "MSP_UPLOAD_KEYSTORE_PATH")
            if (storePath != null) {
                storeFile = file(storePath)
                storePassword = signingValue("storePassword", "MSP_UPLOAD_KEYSTORE_PASSWORD")
                keyAlias = signingValue("keyAlias", "MSP_UPLOAD_KEY_ALIAS")
                keyPassword = signingValue("keyPassword", "MSP_UPLOAD_KEY_PASSWORD")
            }
        }
    }

    buildTypes {
        debug {
            isDebuggable = true
            applicationIdSuffix = ".debug"
            buildConfigField("String", "BASE_URL", "\"$debugBaseUrl\"")
            buildConfigField("String", "LINK_HOST", "\"$debugLinkHost\"")
            manifestPlaceholders["linkHost"] = debugLinkHost
        }
        release {
            // R8: shrink, optimise and obfuscate (Play "DEX code optimisation"). Keep rules: proguard-rules.pro; the
            // mapping (app/build/outputs/mapping/release/mapping.txt) goes into the bundle and to Play with every
            // upload - without it Play's crash stack traces are unreadable (docs/features/mobile-apps/releasing.md)
            isMinifyEnabled = true
            isShrinkResources = true
            proguardFiles(getDefaultProguardFile("proguard-android-optimize.txt"), "proguard-rules.pro")
            // Native symbol tables into the bundle's metadata for Play. Today the only native code is androidx.datastore's
            // libdatastore_shared_counter.so, which ships already stripped - nothing to extract, so Play's "no debug
            // symbols" note stays (docs/features/mobile-apps/android-quality.md); this picks up any future library that
            // ships symbols (needs an NDK: CI has one)
            ndk { debugSymbolLevel = "SYMBOL_TABLE" }
            buildConfigField("String", "BASE_URL", "\"$releaseBaseUrl\"")
            buildConfigField("String", "LINK_HOST", "\"$releaseLinkHost\"")
            manifestPlaceholders["linkHost"] = releaseLinkHost
            if (signingValue("storeFile", "MSP_UPLOAD_KEYSTORE_PATH") != null) {
                signingConfig = signingConfigs.getByName("release")
            }
        }
    }

    buildFeatures {
        buildConfig = true
        // The Glance home-screen widget (docs/features/mobile-apps/widget.md)
        compose = true
    }

    compileOptions {
        sourceCompatibility = JavaVersion.VERSION_17
        targetCompatibility = JavaVersion.VERSION_17
    }

    sourceSets {
        named("main") { java { srcDirs("src/main/kotlin") } }
        named("test") { java { srcDirs("src/test/kotlin") } }
        named("androidTest") { java { srcDirs("src/androidTest/kotlin") } }
    }

    testOptions {
        unitTests.isReturnDefaultValues = true
    }
}

kotlin {
    compilerOptions {
        jvmTarget.set(JvmTarget.JVM_17)
    }
}

// Compose (pulled in by Glance) still names kotlin-stdlib-common, which ends at Kotlin 1.9 - its classes are in
// kotlin-stdlib since then; without the exclusion a clean cache cannot resolve kotlin-stdlib-common:2.3.0
configurations.configureEach {
    exclude(group = "org.jetbrains.kotlin", module = "kotlin-stdlib-common")
}

dependencies {
    implementation("dev.hotwire:core:1.4.1")
    implementation("dev.hotwire:navigation-fragments:1.4.1")
    // Auth Tab for social sign-in (docs/features/mobile-apps/social-sign-in.md)
    implementation("androidx.browser:browser:1.9.0")
    // Launch splash (Android 12+ API, backported below 12): tools/store-assets/icon/build_splash.py
    implementation("androidx.core:core-splashscreen:1.2.0")
    // Push notifications: Firebase Cloud Messaging only - no Analytics (docs/features/mobile-apps/push-notifications.md)
    implementation(platform("com.google.firebase:firebase-bom:34.0.0"))
    implementation("com.google.firebase:firebase-messaging")

    // The home-screen widget and its 30-minute refresh (docs/features/mobile-apps/widget.md)
    implementation("androidx.glance:glance-appwidget:1.2.0")
    implementation("androidx.work:work-runtime-ktx:2.12.0")

    // Store billing (docs/features/mobile-apps/store-billing-bridge.md). Always in the bundle, also in a library-only
    // build (-Pmsp.storeBilling=false): Play creates subscription products only after a build with the library is
    // published to a track (H section 4)
    implementation("com.android.billingclient:billing-ktx:9.1.0")
    implementation("org.jetbrains.kotlinx:kotlinx-coroutines-android:1.10.2")

    implementation("com.google.android.material:material:1.12.0")
    implementation("androidx.constraintlayout:constraintlayout:2.2.1")

    testImplementation("junit:junit:4.13.2")
    // The real org.json (android.jar only has stubs that return defaults in JVM tests) and runTest
    testImplementation("org.json:json:20250517")
    testImplementation("org.jetbrains.kotlinx:kotlinx-coroutines-test:1.10.2")
    androidTestImplementation("androidx.test.ext:junit:1.2.1")
    androidTestImplementation("androidx.test:runner:1.6.2")
    androidTestImplementation("androidx.test.espresso:espresso-core:3.6.1")
}
