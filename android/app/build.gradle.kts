import java.net.URI
import java.util.Properties
import org.jetbrains.kotlin.gradle.dsl.JvmTarget

plugins {
    id("com.android.application")
    id("org.jetbrains.kotlin.android")
    id("org.jetbrains.kotlin.plugin.compose")
    id("io.sentry.android.gradle")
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
// Where the site's pictures are served (puzzle pictures, thumbnails): the image menu downloads from here besides the site.
// Debug: the local images-cache (IMAGES_CACHE_PORT) through `adb reverse tcp:19100 tcp:19100`
val debugImagesUrl = (findProperty("msp.imagesUrl") as String?) ?: "http://localhost:19100"
val releaseImagesUrl = (findProperty("msp.releaseImagesUrl") as String?) ?: "https://img.myspeedpuzzling.com"

// Store billing: the `store-subscription` bridge component (docs/features/mobile-apps/store-billing-bridge.md).
// -Pmsp.storeBilling=false builds the library-only bundle (V1-PLAN WP1): billing-ktx and its BILLING permission stay in,
// no component is registered (so the user agent does not advertise it) and nothing creates a BillingClient.
val storeBilling = ((findProperty("msp.storeBilling") as String?) ?: "true").toBoolean()

// The menu under the card (SideMenu.kt), from 1.4.0; the site's switch SIDE_MENU_ANDROID decides who sees it.
// -Pmsp.sideMenu=false builds without it: the app then does not name `side-menu` to the site and makes no sixth WebView
val sideMenu = ((findProperty("msp.sideMenu") as String?) ?: "true").toBoolean()

// The dark look (AppLook.kt, dark-mode.md), from 1.4.0; the site's switch DARK_MODE decides who sees it. -Pmsp.darkLook=false
// builds without it: the app then does not name `appearance` to the site, so no page turns dark, and it stays light
val darkLook = ((findProperty("msp.darkLook") as String?) ?: "true").toBoolean()

// Crash reporting (docs/features/mobile-apps/crash-reporting.md). A DSN only lets a build send events (it is inside
// every binary, not a secret): release builds carry the android project's key, debug builds none - they send nothing.
// -Pmsp.sentryDsn=<dsn> points any build at a DSN for a test (empty: a release build that sends nothing).
// -Pmsp.sentryTestHooks=true compiles in the test triggers (CrashReporting.testHook) - never in a store build
val releaseSentryDsn = "https://9401c4f153ed034a0484350b24fcd6c5@o4506172941991936.ingest.us.sentry.io/4512572737912832"
val sentryDsnOverride = findProperty("msp.sentryDsn") as String?
val sentryTestHooks = ((findProperty("msp.sentryTestHooks") as String?) ?: "false").toBoolean()
// Store screenshots (tools/store-assets/README.md "Take the screenshots"): -Pmsp.storeShots=true lets a script drive
// the pages of a release build through the WebView's DevTools port. Signed with the debug key and its crash reports off,
// so it can never be uploaded. -Pmsp.applicationId=<id> installs the sandbox's app next to production's
val storeShots = ((findProperty("msp.storeShots") as String?) ?: "false").toBoolean()
// The R8 mapping goes to Sentry only from a build with a token (the signed release job: repo secret SENTRY_AUTH_TOKEN).
// GitHub passes an unset secret as an empty string: blank = no token - local and PR builds upload nothing
val sentryAuthToken: String? = System.getenv("SENTRY_AUTH_TOKEN")?.takeIf { it.isNotBlank() }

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
        applicationId = (findProperty("msp.applicationId") as String?)?.takeIf { storeShots } ?: "com.myspeedpuzzling.app"
        minSdk = 28
        targetSdk = 36
        // CI passes -Pmsp.versionCode=<run number>; every Play upload needs a higher one
        versionCode = ((findProperty("msp.versionCode") as String?) ?: "1").toInt()
        // The same number as iOS (ios/project.yml) and the newest heading of docs/features/mobile-apps/CHANGELOG.md
        versionName = (findProperty("msp.versionName") as String?) ?: "1.6.0"
        testInstrumentationRunner = "androidx.test.runner.AndroidJUnitRunner"
        firebaseResources.forEach { (name, value) -> resValue("string", name, value) }
        buildConfigField("boolean", "STORE_BILLING", "$storeBilling")
        buildConfigField("boolean", "SIDE_MENU", "$sideMenu")
        buildConfigField("boolean", "DARK_LOOK", "$darkLook")
        buildConfigField("boolean", "SENTRY_TEST_HOOKS", "$sentryTestHooks")
        buildConfigField("boolean", "STORE_SHOTS", "$storeShots")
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

    // Every language on every phone: Play installs only the phone's own otherwise, and the app's language is chosen in its
    // menu (AppLanguage.kt)
    bundle {
        language { enableSplit = false }
    }

    buildTypes {
        debug {
            isDebuggable = true
            applicationIdSuffix = ".debug"
            buildConfigField("String", "BASE_URL", "\"$debugBaseUrl\"")
            buildConfigField("String", "SENTRY_DSN", "\"${sentryDsnOverride ?: ""}\"")
            buildConfigField("String", "LINK_HOST", "\"$debugLinkHost\"")
            buildConfigField("String", "IMAGES_URL", "\"$debugImagesUrl\"")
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
            buildConfigField("String", "SENTRY_DSN", "\"${sentryDsnOverride ?: if (storeShots) "" else releaseSentryDsn}\"")
            buildConfigField("String", "LINK_HOST", "\"$releaseLinkHost\"")
            buildConfigField("String", "IMAGES_URL", "\"$releaseImagesUrl\"")
            manifestPlaceholders["linkHost"] = releaseLinkHost
            if (storeShots) {
                signingConfig = signingConfigs.getByName("debug")
            } else if (signingValue("storeFile", "MSP_UPLOAD_KEYSTORE_PATH") != null) {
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
        named("main") {
            java { srcDirs("src/main/kotlin") }
            // The dark start picture: chosen by the phone's own look, so only a build with the dark look may carry it
            if (darkLook) res { srcDirs("src/main/res", "src/darkLook/res") }
        }
        named("test") { java { srcDirs("src/test/kotlin") } }
        named("androidTest") { java { srcDirs("src/androidTest/kotlin") } }
    }

    testOptions {
        unitTests.isReturnDefaultValues = true
    }
}

val hotwireLibrary: Configuration by configurations.creating { isTransitive = false }

// Some unit tests read the site's styles and the iPhone app's sources: a change there runs them again. Without this Gradle
// answers from its cache and a test that no longer fits stays green
tasks.withType<Test>().configureEach {
    inputs.dir(rootProject.file("../assets/styles")).withPropertyName("siteStyles").withPathSensitivity(PathSensitivity.RELATIVE)
    inputs.dir(rootProject.file("../ios/MySpeedPuzzling")).withPropertyName("iosSources").withPathSensitivity(PathSensitivity.RELATIVE)
    // The lock screen card's example, the manifest and the texts (LiveCardTest)
    inputs.file(rootProject.file("../docs/features/mobile-apps/lock-screen.md")).withPropertyName("liveCardContract").withPathSensitivity(PathSensitivity.RELATIVE)
    inputs.file("src/main/AndroidManifest.xml").withPropertyName("ownManifest").withPathSensitivity(PathSensitivity.RELATIVE)
    inputs.dir("src/main/res").withPropertyName("ownResources").withPathSensitivity(PathSensitivity.RELATIVE)
    // Hotwire's library as it is packed: AnswerStaysInPageTest reads the script we add to
    val library = hotwireLibrary
    inputs.files(library).withPropertyName("hotwireLibrary").withPathSensitivity(PathSensitivity.NAME_ONLY)
    doFirst { systemProperty("hotwire.library", library.singleFile.path) }
}

kotlin {
    compilerOptions {
        jvmTarget.set(JvmTarget.JVM_17)
    }
}

// The Sentry Gradle plugin only for the R8 mapping of release builds (docs/features/mobile-apps/crash-reporting.md
// "Symbols"): every release build gets a mapping id (the SDK sends it with each event), and the mapping is uploaded when
// a token is there. Everything else it can do is off: no auto-installed integrations (OkHttp, navigation, fragment,
// Compose, SQLite - they would add HTTP and screen breadcrumbs with full URLs), no bytecode instrumentation (tracing,
// logcat), no source upload, no dependency report, no telemetry to Sentry about our builds
sentry {
    org.set("speedpuzzling")
    projectName.set("android")
    authToken.set(sentryAuthToken)
    includeProguardMapping.set(true)
    autoUploadProguardMapping.set(sentryAuthToken != null)
    uploadNativeSymbols.set(false)
    includeSourceContext.set(false)
    includeDependenciesReport.set(false)
    telemetry.set(false)
    ignoredBuildTypes.set(setOf("debug"))
    autoInstallation {
        enabled.set(false)
    }
    tracingInstrumentation {
        enabled.set(false)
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
    hotwireLibrary("dev.hotwire:core:1.4.1@aar")
    // The version Hotwire brings; the error screen asks whether it is being pulled down (ErrorScreen.kt)
    implementation("androidx.swiperefreshlayout:swiperefreshlayout:1.1.0")
    // The version Hotwire brings; a script before the page's own (ScreenReader.kt)
    implementation("androidx.webkit:webkit:1.13.0")
    // Live Updates and the progress bar of the lock screen cards (docs/features/mobile-apps/lock-screen.md): from 1.17.0 on.
    // 1.18.0 wants compileSdk 36.1
    implementation("androidx.core:core-ktx:1.17.0")
    // Auth Tab for social sign-in (docs/features/mobile-apps/social-sign-in.md)
    implementation("androidx.browser:browser:1.9.0")
    // Launch splash (Android 12+ API, backported below 12): tools/store-assets/icon/build_splash.py
    implementation("androidx.core:core-splashscreen:1.2.0")
    // Push notifications: Firebase Cloud Messaging only - no Analytics (docs/features/mobile-apps/push-notifications.md)
    implementation(platform("com.google.firebase:firebase-bom:34.0.0"))
    implementation("com.google.firebase:firebase-messaging")

    // Google Play's own rating window (docs/features/mobile-apps/review-prompt.md)
    implementation("com.google.android.play:review:2.0.2")

    // The home-screen widget and its 30-minute refresh (docs/features/mobile-apps/widget.md)
    implementation("androidx.glance:glance-appwidget:1.2.0")
    implementation("androidx.work:work-runtime-ktx:2.12.0")

    // Store billing (docs/features/mobile-apps/store-billing-bridge.md). Always in the bundle, also in a library-only
    // build (-Pmsp.storeBilling=false): Play creates subscription products only after a build with the library is
    // published to a track (H section 4)
    implementation("com.android.billingclient:billing-ktx:9.1.0")
    implementation("org.jetbrains.kotlinx:kotlinx-coroutines-android:1.10.2")

    // Crash, ANR and stuck-screen reporting (docs/features/mobile-apps/crash-reporting.md): the Android SDK with its NDK
    // part for native crashes - no other integration (the Gradle plugin's auto-installation is off: an OkHttp or
    // navigation integration would put full URLs into breadcrumbs)
    implementation("io.sentry:sentry-android-core:8.67.0")
    implementation("io.sentry:sentry-android-ndk:8.67.0")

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
