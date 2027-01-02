import Foundation
import Sentry
import UIKit

/// Crash and stuck-screen reports to Sentry (docs/features/mobile-apps/crash-reporting.md, #708) - project
/// `speedpuzzling/ios`. Only a build with a DSN sends anything: `MSP_SENTRY_DSN` is set for Release in
/// Config/Release.xcconfig and empty for Debug (a developer sets it in Local.xcconfig for a test). Never while hosting
/// the unit tests.
///
/// What it sends: crashes (signals, Mach exceptions, uncaught NSExceptions), watchdog and out-of-memory terminations, the web
/// content process terminating, and our stuck-screen watchdog (StuckScreen.swift) - each with the trail of the shell's own
/// breadcrumbs (visits, tabs, sheets, bridge messages).
/// What it never sends: the account, an e-mail, a name, the IP (`sendDefaultPii` off, the project drops IPs), screenshots,
/// the view hierarchy, session replays, traces, profiles, network breadcrumbs, a full URL. Every breadcrumb and event
/// passes DiagnosticsScrubber. The only id is the SDK's own random installation id (users affected, crash-free users) -
/// never the app's push InstallationId, which the server keeps next to the account.
enum CrashReporting {
    /// Info.plist key filled from `MSP_SENTRY_DSN` (Config/*.xcconfig)
    static let dsnInfoKey = "MSPSentryDSN"

    // MARK: Configuration (pure - CrashReportingTests)

    /// `production` against myspeedpuzzling.com, `sandbox` against sandbox.myspeedpuzzling.com (a sandbox TestFlight
    /// build overrides MSP_BASE_URL - ios.yml), `development` for anything else (the local Docker stack, a tunnel)
    static func environment(baseURL: URL) -> String {
        switch baseURL.host?.lowercased() {
        case "myspeedpuzzling.com", "www.myspeedpuzzling.com": return "production"
        case "sandbox.myspeedpuzzling.com": return "sandbox"
        default: return "development"
        }
    }

    /// The DSN from Info.plist: nil when empty (Debug) or not an https URL (an unexpanded build setting)
    static func dsn(from value: Any?) -> String? {
        guard let value = (value as? String)?.trimmingCharacters(in: .whitespacesAndNewlines),
              value.hasPrefix("https://"), value.contains("@") else { return nil }
        return value
    }

    // MARK: Start

    static func start(bundle: Bundle = .main) {
        guard ProcessInfo.processInfo.environment["XCTestConfigurationFilePath"] == nil,
              let dsn = dsn(from: bundle.object(forInfoDictionaryKey: dsnInfoKey)) else { return }

        SentrySDK.start { options in
            options.dsn = dsn
            // release stays the SDK's default `<bundle id>@<version>+<build>` (the build in the menu)
            options.environment = environment(baseURL: Environment.baseURL)
            options.sendDefaultPii = false

            // Crashes, watchdog and out-of-memory terminations - the SDK's defaults, said out loud. No app hangs: all 30 of
            // the first weeks (Sentry IOS-B) were an idle app or Apple's own code, and the SDK drops the feature in 10 for its
            // false positives. A main thread blocked for good still ends as a watchdog termination
            options.enableCrashHandler = true
            options.enableAppHangTracking = false
            options.enableWatchdogTerminationTracking = true
            options.enableAutoSessionTracking = true

            // No swizzling at all: it only feeds what we do not want - network breadcrumbs and failed-request events
            // (full URLs: `/native/browser/t/{ticket}`, `/native-auth?token=`), touch and screen breadcrumbs (page
            // titles carry player names), automatic performance spans. Crash, hang and watchdog tracking need none.
            options.enableSwizzling = false
            options.enableNetworkBreadcrumbs = false
            options.enableCaptureFailedRequests = false
            options.enableNetworkTracking = false
            options.enableAutoPerformanceTracing = false
            options.enableUIViewControllerTracing = false
            options.enableUserInteractionTracing = false
            options.enableFileIOTracing = false
            options.enableCoreDataTracing = false
            options.tracesSampleRate = nil

            // The pages show other players' data: no pictures of them
            options.attachScreenshot = false
            options.attachViewHierarchy = false
            options.sessionReplay.sessionSampleRate = 0
            options.sessionReplay.onErrorSampleRate = 0

            // App lifecycle, memory warnings and the like stay (no swizzling needed); bridge connects are coalesced
            options.enableAutoBreadcrumbTracking = true
            options.maxBreadcrumbs = 150

            options.beforeBreadcrumb = { crumb in scrub(crumb) }
            options.beforeSend = { event in scrub(event) }
        }

        // The tags the server's NativeAppSentryTagger puts on web events from the apps: a crash and the server errors
        // around it line up
        let build = bundle.object(forInfoDictionaryKey: "CFBundleVersion") as? String ?? "0"
        SentrySDK.configureScope { scope in
            scope.setTag(value: "ios", key: "app.platform")
            scope.setTag(value: build, key: "app.build")
        }

        startSelfTest()
    }

    static var isRunning: Bool { SentrySDK.isEnabled }

    /// How much room an iPad's window has, on every event: `wide` = the tabs stand at the top (ipad.md)
    static func window(isWide: Bool) {
        guard isRunning else { return }
        SentrySDK.configureScope { $0.setTag(value: isWide ? "wide" : "narrow", key: "app.window") }
    }

    // MARK: Scrubbing (DiagnosticsScrubber)

    static func scrub(_ crumb: Breadcrumb) -> Breadcrumb? {
        guard let scrubbed = DiagnosticsScrubber.scrubBreadcrumb(category: crumb.category, type: crumb.type, message: crumb.message, data: crumb.data) else {
            return nil
        }
        crumb.message = scrubbed.message
        // Same keys, scrubbed values (the `data` setter is deprecated)
        for (key, value) in scrubbed.data ?? [:] {
            crumb.setData(value: value, key: key)
        }
        return crumb
    }

    static func scrub(_ event: Event) -> Event? {
        if let message = event.message {
            let scrubbed = SentryMessage(formatted: DiagnosticsScrubber.scrubText(message.formatted))
            scrubbed.message = message.message.map(DiagnosticsScrubber.scrubText)
            scrubbed.params = message.params?.map(DiagnosticsScrubber.scrubText)
            event.message = scrubbed
        }
        for exception in event.exceptions ?? [] {
            exception.value = exception.value.map(DiagnosticsScrubber.scrubText)
            if let mechanism = exception.mechanism {
                mechanism.desc = mechanism.desc.map(DiagnosticsScrubber.scrubText)
                mechanism.data = mechanism.data.map(DiagnosticsScrubber.scrubData)
            }
        }
        event.tags = event.tags?.mapValues(DiagnosticsScrubber.scrubText)
        event.extra = event.extra.map(DiagnosticsScrubber.scrubData)
        event.transaction = event.transaction.map(DiagnosticsScrubber.scrubText)
        event.breadcrumbs = event.breadcrumbs?.compactMap(scrub)
        event.request = nil
        event.serverName = nil
        // Only the SDK's random installation id - never an e-mail, a name or an IP
        event.user = noLocation(userId: event.user?.userId)
        return event
    }

    /// A user with an empty `geo`: Sentry looks the city up from the connection IP (even with IP storage off) unless
    /// the event brings a geo of its own - an empty one leaves it null. Set in `beforeSend` only (it runs for crash
    /// reports of the previous run too), where the SDK has already put its installation id in: a user on the scope
    /// would stop the SDK from adding that id (tried - the events came without a user).
    static func noLocation(userId: String? = nil) -> User {
        let user = User()
        user.userId = userId
        user.geo = Geo()
        return user
    }

    // MARK: Breadcrumbs from the shell

    static func breadcrumb(_ category: String, _ message: String, data: [String: Any] = [:], level: SentryLevel = .info) {
        guard isRunning else { return }
        let crumb = Breadcrumb(level: level, category: category)
        crumb.message = message
        for (key, value) in data {
            crumb.setData(value: value, key: key)
        }
        SentrySDK.addBreadcrumb(crumb)
    }

    /// A visit's step for a page (`proposed`, `started`, `rendered`, `completed`, `failed`): its path template only
    static func visit(_ step: String, url: URL, data: [String: Any] = [:]) {
        guard isRunning else { return }
        let path = DiagnosticsScrubber.pathTemplate(of: url)
        breadcrumb("visit", "visit \(step) \(path)", data: data.merging(["path": path]) { new, _ in new })
    }

    // MARK: Events

    /// The web view's content process ended (memory pressure, a WebKit crash): Hotwire reloads the page itself
    /// (Navigator `reloadIfPermitted`, in the background on return). An event only when the page the player was looking at
    /// was among them (WebProcessWatch.isInFront); a hidden tab's or closed sheet's is a breadcrumb, for whatever
    /// follows it. iOS ends several web views' processes at once (each tab and sheet has its own): a burst within a second
    /// is one event with the count and the paths, so a wave never eats the key's 300 events an hour.
    @MainActor
    static func webContentProcessTerminated(url: URL?, inFront: Bool) {
        guard isRunning else { return }
        let path = url.map(DiagnosticsScrubber.pathTemplate(of:)) ?? "-"
        breadcrumb("webview", "web content process terminated \(path)", data: ["in_front": inFront], level: .warning)

        terminatedPaths.append(path)
        if inFront { terminatedInFront = path }
        guard terminatedPaths.count == 1 else { return }
        DispatchQueue.main.asyncAfter(deadline: .now() + 1) {
            let paths = terminatedPaths
            let frontPath = terminatedInFront
            terminatedPaths = []
            terminatedInFront = nil
            guard let frontPath else { return }

            let event = Event(level: .warning)
            event.message = SentryMessage(formatted: "Web content process terminated")
            event.fingerprint = ["webview-process-terminated"]
            event.tags = ["screen.path": frontPath]
            event.context = ["web_view": [
                "count": paths.count,
                "paths": Array(Set(paths)).sorted().prefix(10).joined(separator: ", "),
            ]]
            SentrySDK.capture(event: event)
        }
    }

    @MainActor private static var terminatedPaths: [String] = []
    @MainActor private static var terminatedInFront: String?

    /// One Sentry issue per way of being stuck, whatever the page (the path is a tag): grouped by path, one problem was an
    /// issue and an e-mail per page and language. The guests' welcome page keeps its own, as on Android (the stores' robots)
    static func stuckFingerprint(path: String, stage: StuckVisitStage) -> [String] {
        ["screen-stuck", path.hasSuffix("/welcome") ? path : stage.rawValue]
    }

    /// The stuck-screen watchdog's one report for a screen (StuckScreen.swift)
    static func reportStuckScreen(path: String, stage: StuckVisitStage, waited: TimeInterval, webViewAttached: Bool, webViewPath: String?, readyState: String, presented: Bool) {
        guard isRunning else { return }
        let seconds = Int(waited.rounded())
        breadcrumb("watchdog", "screen stuck without a page \(path)", data: ["path": path, "seconds": seconds], level: .warning)

        let event = Event(level: .warning)
        event.message = SentryMessage(formatted: "Screen stuck without a page")
        event.fingerprint = stuckFingerprint(path: path, stage: stage)
        event.tags = [
            "screen.path": path,
            "screen.visit": stage.rawValue,
            "screen.web_view_attached": webViewAttached ? "yes" : "no",
        ]
        event.context = ["stuck_screen": [
            "path": path,
            "visit": stage.rawValue,
            "seconds_waited": seconds,
            "web_view_attached": webViewAttached,
            "web_view_path": webViewPath ?? "-",
            "ready_state": readyState,
            "in_sheet": presented,
        ]]
        SentrySDK.capture(event: event)
    }

    /// A screen in front had lost the web view and loads its page again (RevealedPage.swift LostPage): the player saw a
    /// dead page for a moment. `hold`: how Hotwire held the screen as it appeared (RevealedPage.Hold)
    static func reportLostPage(path: String, hold: String) {
        guard isRunning else { return }
        breadcrumb("watchdog", "screen lost its page \(path)", data: ["path": path, "hold": hold], level: .warning)

        let event = Event(level: .warning)
        event.message = SentryMessage(formatted: "Screen lost its page")
        event.fingerprint = ["screen-lost-page"]
        event.tags = ["screen.path": path, "screen.hold": hold]
        SentrySDK.capture(event: event)
    }

    /// A loaded page in front has nothing in it or does not answer (EmptyPage.swift)
    static func reportEmptyPage(path: String, kind: EmptyPage.Kind, loadedAgain: Bool) {
        guard isRunning else { return }
        breadcrumb("watchdog", "page stays empty \(path)", data: ["path": path, "kind": kind.rawValue], level: .warning)

        let event = Event(level: .warning)
        event.message = SentryMessage(formatted: "Page stays empty")
        event.fingerprint = ["page-stays-empty", kind.rawValue]
        event.tags = ["screen.path": path, "empty.kind": kind.rawValue, "empty.loaded_again": loadedAgain ? "yes" : "no"]
        SentrySDK.capture(event: event)
    }

    // MARK: Self test (never in a shipped build)

    /// `-MSPSentrySelfTest crash` on the launch command (simctl/Xcode) crashes the app 5 s after launch - its report is
    /// sent on the next launch.
    /// Compiled only into Debug or a build with `MSP_SENTRY_SELFTEST` in SWIFT_ACTIVE_COMPILATION_CONDITIONS on the
    /// xcodebuild command line (crash-reporting.md "As built → iOS")
    private static func startSelfTest() {
#if DEBUG || MSP_SENTRY_SELFTEST
        switch UserDefaults.standard.string(forKey: "MSPSentrySelfTest") {
        case "crash":
            breadcrumb("selftest", "crash requested")
            DispatchQueue.main.asyncAfter(deadline: .now() + 5) {
                SentrySDK.crash()
            }
        default:
            break
        }
#endif
    }
}

/// The bridge's messages as breadcrumbs (FrameGuard.swift, the one place every message passes): component and event
/// only, never the data. A page's `connect`s (a dozen components) become one breadcrumb, so the trail holds pages, not
/// connects.
@MainActor
enum BridgeTrail {
    private static var pendingConnects: [String] = []

    static func received(_ body: Any) {
        guard CrashReporting.isRunning, let body = body as? [String: Any],
              let component = name(body["component"]), let event = name(body["event"]) else { return }

        // A picture comes in dozens of parts, which would push everything else out of the trail
        guard event != "picture" else { return }
        guard event == "connect" else {
            CrashReporting.breadcrumb("bridge", "\(component) \(event)")
            return
        }
        pendingConnects.append(component)
        guard pendingConnects.count == 1 else { return }
        DispatchQueue.main.async {
            let components = pendingConnects
            pendingConnects = []
            CrashReporting.breadcrumb("bridge", "connect \(components.joined(separator: ", "))")
        }
    }

    /// A component or event name as the page sent it, when it looks like one (`store-subscription`, `connect`)
    static func name(_ value: Any?) -> String? {
        guard let value = value as? String, !value.isEmpty, value.count <= 40,
              value.unicodeScalars.allSatisfy({ CharacterSet.alphanumerics.contains($0) && $0.isASCII || $0 == "-" || $0 == "_" || $0 == ":" }) else {
            return nil
        }
        return value
    }
}
