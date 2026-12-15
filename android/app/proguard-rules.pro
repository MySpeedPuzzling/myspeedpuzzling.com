# R8 keep rules for the release build (isMinifyEnabled). Most libraries ship their own consumer rules (Hotwire Native,
# AndroidX, WorkManager, Glance, Play Billing, Firebase, OkHttp, Gson, kotlinx.serialization); this file holds only
# what is specific to the app. docs/features/mobile-apps/releasing.md "R8".

# Readable crash stack traces in Play Console / logcat once retraced with the mapping file
-keepattributes SourceFile,LineNumberTable
-renamesourcefileattribute SourceFile

# Hotwire Native finds a screen class by its @HotwireDestinationDeepLink annotation (MspWebFragments.kt, registered by
# KClass in MspApplication) through kotlin-reflect: the annotation, the Kotlin metadata and the no-argument constructor
# the fragment factory calls must survive
-keepattributes RuntimeVisibleAnnotations,AnnotationDefault
-keep @dev.hotwire.navigation.destinations.HotwireDestinationDeepLink class * {
    public <init>();
}

# Glance remembers each widget's class per receiver: an update that renamed one would orphan the placed widgets. (The
# refresh worker's name, which WorkManager persists, is kept by WorkManager's own rule for every ListenableWorker.)
-keepnames class * extends androidx.glance.appwidget.GlanceAppWidget
