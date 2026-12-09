plugins {
    id("com.android.application") version "8.13.2" apply false
    id("org.jetbrains.kotlin.android") version "2.3.0" apply false
    // Compose compiler for the Glance home-screen widget; its version is the Kotlin version
    id("org.jetbrains.kotlin.plugin.compose") version "2.3.0" apply false
    // Crash reporting (docs/features/mobile-apps/crash-reporting.md): uploads the R8 mapping of a signed release build
    id("io.sentry.android.gradle") version "6.28.0" apply false
}
