#if MSP_STORE_SHOTS
import HotwireNative
import UIKit
import WebKit

/// Store screenshots from a script (tools/store-assets/capture, its README "Take the screenshots"): opens a tab
/// and a page, waits, runs the script that scrolls and hides what a store picture must not show, then writes
/// `Documents/shot-ready`. It runs JavaScript from the launch environment, so it is compiled only into a build with
/// `MSP_STORE_SHOTS` in SWIFT_ACTIVE_COMPILATION_CONDITIONS on the command line - never into a store build.
@MainActor
enum StoreShots {
    private static let environment = ProcessInfo.processInfo.environment
    /// Launched by the script; opened by hand (to sign in) the app is the normal one
    nonisolated static let isOn = ProcessInfo.processInfo.environment["MSP_SHOT_TAB"] != nil

    private static func file(_ name: String) -> URL {
        FileManager.default.urls(for: .documentDirectory, in: .userDomainMask)[0].appendingPathComponent(name)
    }

    private static func value(_ name: String, default fallback: String) -> String {
        environment[name].flatMap { $0.isEmpty ? nil : $0 } ?? fallback
    }

    static func start(in tabBarController: HotwireTabBarController) {
        guard isOn else { return }
        try? FileManager.default.removeItem(at: file("shot-ready"))
        try? FileManager.default.removeItem(at: file("shot-probe"))
        enterSandbox()

        Task { @MainActor in
            await pause(5)
            if let index = Int(value("MSP_SHOT_TAB", default: "")), HotwireTab.all.indices.contains(index) {
                tabBarController.selectTab(named: HotwireTab.all[index].name)
            }
            await pause(4)
            // Left while it still loads its scripts, the tab's first page takes the next one down with it
            await settled(tabBarController.activeNavigator.activeWebView)
            if let url = URL(string: value("MSP_SHOT_URL", default: "")) {
                tabBarController.activeNavigator.route(url)
            }
            await pause(3)
            await shoot(tabBarController.activeNavigator.activeWebView)
        }
    }

    /// The tab's own page, complete, and nothing more fetched for two seconds
    private static func settled(_ web: WKWebView) async {
        let fetched = "document.readyState==='complete' && location.protocol.startsWith('http') && !location.pathname.startsWith('/native/') ? performance.getEntriesByType('resource').length : -1"
        var before = -1
        var quiet = 0
        for _ in 0..<60 where quiet < 2 {
            await pause(1)
            let now = await evaluate(fetched, in: web) as? Int ?? -1
            quiet = now >= 0 && now == before ? quiet + 1 : 0
            before = now
        }
    }

    private static func shoot(_ web: WKWebView) async {
        web.scrollView.showsVerticalScrollIndicator = false
        let wait = value("MSP_SHOT_WAIT_JS", default: "true")
        let ready = "(function(){try{return document.readyState==='complete' && !!(\(wait));}catch(e){return false;}})()"
        var polls = 0
        while polls < 60, await evaluate(ready, in: web) as? Bool != true {
            polls += 1
            await pause(1)
        }
        _ = await evaluate("(function(){\(value("MSP_SHOT_JS", default: "1"));return 1;})()", in: web)
        await pause(3)
        let probe = value("MSP_SHOT_PROBE", default: "location.href")
        let answer = await evaluate("(function(){try{return String(\(probe));}catch(e){return 'ERR '+e;}})()", in: web)
        try? "\(answer ?? "nil")".write(to: file("shot-probe"), atomically: true, encoding: .utf8)
        try? "\(polls)".write(to: file("shot-ready"), atomically: true, encoding: .utf8)
    }

    /// The sandbox's welcome page asks once (SandboxGate): answered already
    private static func enterSandbox() {
        guard let host = Environment.baseURL.host, host.hasPrefix("sandbox."),
              let cookie = HTTPCookie(properties: [
                  .domain: host, .path: "/", .name: "msp_sandbox_entered", .value: "1", .secure: "TRUE",
                  .expires: Date().addingTimeInterval(86400),
              ]) else { return }
        WKWebsiteDataStore.default().httpCookieStore.setCookie(cookie)
    }

    private static func evaluate(_ script: String, in web: WKWebView) async -> Any? {
        await withCheckedContinuation { continuation in
            web.evaluateJavaScript(script) { result, _ in continuation.resume(returning: result) }
        }
    }

    private static func pause(_ seconds: Double) async {
        try? await Task.sleep(nanoseconds: UInt64(seconds * 1_000_000_000))
    }
}
#endif
