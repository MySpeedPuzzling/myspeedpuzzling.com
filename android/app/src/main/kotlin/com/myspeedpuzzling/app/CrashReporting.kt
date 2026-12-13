package com.myspeedpuzzling.app

import android.app.Activity
import android.app.Application
import android.content.Intent
import android.os.Handler
import android.os.Looper
import android.provider.Settings
import android.util.Log
import io.sentry.Breadcrumb
import io.sentry.Sentry
import io.sentry.SentryEvent
import io.sentry.SentryLevel
import io.sentry.SentryOptions
import io.sentry.android.core.SentryAndroid
import io.sentry.protocol.Geo
import io.sentry.protocol.User

/**
 * Crash, ANR and stuck-screen reporting with the Sentry SDK (docs/features/mobile-apps/crash-reporting.md, #708).
 *
 * Started first in MspApplication.onCreate, only when the build has a DSN (release builds; a debug build only with
 * `-Pmsp.sentryDsn`). The SDK's auto-init is off (AndroidManifest `io.sentry.auto-init`). What is on: Java/Kotlin
 * crashes, NDK native crashes, ANRs (5 s), sessions (crash-free users), the SDK's lifecycle / memory / connectivity /
 * system breadcrumbs and the shell's own (ShellTrail). What is off: screenshots, view hierarchy, session replay, tracing,
 * profiling, logs, personal data. Every breadcrumb and event goes through ReportScrubber (ReportScrubbing).
 */
object CrashReporting {
    private const val TAG = "CrashReporting"

    /** Who sees the event in Sentry: the site the build shows (BuildConfig.BASE_URL) */
    fun environment(baseUrl: String): String {
        val host = baseUrl.substringAfter("://", "").substringBefore('/').substringBefore(':').lowercase()
        return when (host) {
            "myspeedpuzzling.com", "www.myspeedpuzzling.com" -> "production"
            "sandbox.myspeedpuzzling.com" -> "sandbox"
            else -> "development"
        }
    }

    /**
     * Google Play's pre-launch report robot runs the app on Firebase Test Lab devices, which set this system setting.
     * Its slow virtual phones leave pages half loaded (ANDROID-A: "Screen stuck without a page" on the welcome page,
     * two "devices" with one OS build QKR1.191246.002, a 288x448 screen and a clock in 2027): nothing a player feels.
     * The Play Console's pre-launch report already lists the robot's crashes and ANRs.
     */
    fun isTestLab(firebaseTestLabSetting: String?): Boolean = firebaseTestLabSetting == "true"

    fun start(application: Application) {
        val dsn = BuildConfig.SENTRY_DSN
        if (dsn.isBlank()) return
        // Diagnostics never throw into the app's start: a phone that refuses the read is a phone, not the robot
        val testLabSetting = runCatching { Settings.System.getString(application.contentResolver, "firebase.test.lab") }.getOrNull()
        if (isTestLab(testLabSetting)) {
            Log.d(TAG, "Not started: Firebase Test Lab (Play pre-launch report)")
            return
        }

        SentryAndroid.init(application) { options ->
            options.dsn = dsn
            // Release stays the SDK's default: com.myspeedpuzzling.app@<versionName>+<versionCode>
            options.environment = environment(BuildConfig.BASE_URL)
            // The same tag names the server's NativeAppSentryTagger puts on web events from the apps
            options.setTag("app.platform", "android")
            options.setTag("app.build", BuildConfig.VERSION_CODE.toString())

            // No personal data: no IP, no account. The SDK's random installation id stays as the user id (users
            // affected, crash-free users) - ReportScrubbing.event keeps nothing else of the user
            options.isSendDefaultPii = false
            // The pages show other players' data: no pictures of the screen, no view tree, no replay
            options.isAttachScreenshot = false
            options.isAttachViewHierarchy = false
            options.sessionReplay.sessionSampleRate = null
            options.sessionReplay.onErrorSampleRate = null
            // No tracing or profiling (not needed to fix crashes)
            options.tracesSampleRate = null
            options.profilesSampleRate = null
            options.profileSessionSampleRate = null
            options.isEnableAutoActivityLifecycleTracing = false
            options.isEnableUserInteractionTracing = false
            options.isEnableFramesTracking = false
            options.logs.isEnabled = false

            // Crashes (Java/Kotlin + native), ANRs: the main thread blocked 5 s
            options.isEnableNdk = true
            options.isAnrEnabled = true
            options.anrTimeoutIntervalMillis = 5_000

            // The one sanitizer for all that leaves the app; the SDK's HTTP breadcrumbs are dropped there too (no HTTP
            // integration is installed - build.gradle.kts `sentry { autoInstallation }`)
            options.beforeBreadcrumb = SentryOptions.BeforeBreadcrumbCallback { breadcrumb, _ -> ReportScrubbing.breadcrumb(breadcrumb) }
            options.beforeSend = SentryOptions.BeforeSendCallback { event, _ -> ReportScrubbing.event(event) }
        }
        // Native crashes skip beforeSend: the scope's user already carries the empty geo for them
        Sentry.setUser(ReportScrubbing.noLocation(null))
        Log.d(TAG, "Started (${environment(BuildConfig.BASE_URL)})")
    }

    /**
     * Test triggers, compiled in only with `-Pmsp.sentryTestHooks=true` (never a store build; R8 drops this code
     * otherwise): `adb shell am start -n <package>/com.myspeedpuzzling.app.MainActivity --es msp_sentry_test <what>` with
     * `crash` (an uncaught exception in the app's code), `anr` (the main thread blocked 10 s - touch the screen meanwhile)
     * or `message` (a plain event). crash-reporting.md "As built → Android".
     */
    fun testHook(activity: Activity, intent: Intent?) {
        if (!BuildConfig.SENTRY_TEST_HOOKS) return
        val what = intent?.getStringExtra(TEST_EXTRA) ?: return
        intent.removeExtra(TEST_EXTRA)
        Log.w(TAG, "Test trigger: $what")
        val main = Handler(Looper.getMainLooper())
        when (what) {
            "crash" -> main.postDelayed({ throw TestCrash("Test crash from the MySpeedPuzzling shell (${activity.javaClass.simpleName})") }, 500)
            "anr" -> main.postDelayed({ Thread.sleep(10_000) }, 500)
            "message" -> Sentry.captureMessage("Test event from the MySpeedPuzzling shell", SentryLevel.INFO)
        }
    }

    private const val TEST_EXTRA = "msp_sentry_test"

    /** The test crash's own type: its frames are the app's, so the R8 mapping is what makes them readable */
    class TestCrash(message: String) : RuntimeException(message)
}

/**
 * Sentry's beforeBreadcrumb / beforeSend: every text that can carry a URL, a token or an e-mail address goes through
 * ReportScrubber, the user keeps only the installation id. Pure (no Android), JVM-tested with a marker secret in every
 * field (ReportScrubbingTest). Native crash events (NDK) are not passed through beforeSend by the SDK: they carry the
 * scope as it was - breadcrumbs and tags that already passed beforeBreadcrumb / were set by us - and the native stack.
 */
object ReportScrubbing {
    /** null drops the breadcrumb: HTTP breadcrumbs carry full URLs and are never wanted */
    fun breadcrumb(breadcrumb: Breadcrumb): Breadcrumb? {
        if (breadcrumb.type == "http" || breadcrumb.category == "http" || breadcrumb.category?.startsWith("http.") == true) return null
        breadcrumb.message = ReportScrubber.scrub(breadcrumb.message)
        breadcrumb.data.keys.toList().forEach { key -> breadcrumb.setData(key, ReportScrubber.scrubValue(breadcrumb.getData(key))) }
        return breadcrumb
    }

    fun event(event: SentryEvent): SentryEvent {
        event.message?.let { message ->
            message.message = ReportScrubber.scrub(message.message)
            message.formatted = ReportScrubber.scrub(message.formatted)
            message.params = message.params?.map { ReportScrubber.scrub(it) ?: "" }
        }
        event.exceptions?.forEach { it.value = ReportScrubber.scrub(it.value) }
        event.threads?.forEach { it.name = ReportScrubber.scrub(it.name) }
        event.transaction = ReportScrubber.scrub(event.transaction)
        event.fingerprints = event.fingerprints?.map { ReportScrubber.scrub(it) ?: "" }
        event.tags?.toMap()?.forEach { (key, value) -> event.setTag(key, ReportScrubber.scrub(value) ?: "") }
        event.extras?.toMap()?.forEach { (key, value) -> event.setExtra(key, ReportScrubber.scrubValue(value)) }
        // Our own contexts are maps (StuckScreen); the SDK's typed ones (device, os, app) carry no URL
        event.contexts.entrySet().map { it.key to it.value }.forEach { (key, value) ->
            if (value is Map<*, *> || value is String || value is Iterable<*>) event.contexts.put(key, ReportScrubber.scrubValue(value))
        }
        event.request = null
        event.serverName = null
        event.breadcrumbs = event.breadcrumbs?.mapNotNull { breadcrumb(it) }
        // The installation id only - never an IP, a name, an e-mail or the account. An empty geo, because Sentry
        // otherwise looks the city up from the connection's IP even with IP storage off (checked 2026-12-09)
        event.user = noLocation(event.user?.id)
        return event
    }

    /** A user with only the installation id (null: the SDK fills it in) and an empty geo, so Sentry never adds a location */
    fun noLocation(id: String?): User = User().apply {
        this.id = id
        geo = Geo()
    }
}
