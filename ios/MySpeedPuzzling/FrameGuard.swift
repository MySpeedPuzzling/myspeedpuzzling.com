import WebKit

/// Only the page itself talks to the app (review R3-8): Hotwire Native iOS 1.3.1 registers its `bridge` message handler
/// for every frame and never looks at where a message came from, so an iframe of another site on one of our pages (an
/// embedded video, an ad) could post `share`, `push` or `store-subscription` messages. Android's 1.4.1 already checks
/// the main frame and the origin. Every web view gets this content controller (AppDelegate `makeCustomWebView`, before
/// Hotwire's `Bridge.initialize` adds its handler): the handlers named in `guarded` are wrapped, and a message from a
/// sub-frame or from another origin than the app's own site is dropped before Hotwire sees it.
final class FrameGuardedUserContentController: WKUserContentController {
    /// Hotwire's bridge (Bridge.swift `scriptHandlerName`) and our own confirm hints (ConfirmHints)
    static let guarded: Set<String> = ["bridge", ConfirmHints.handlerName]

    /// The names this controller wrapped - read by the unit test that pins the wiring to Hotwire
    private(set) var guardedNames: Set<String> = []
    private(set) var wrapsTurbo = false

    override func add(_ scriptMessageHandler: WKScriptMessageHandler, name: String) {
        // Turbo's own messages (main frame only already): the page Back reveals, RevealedPage.swift
        if name == RevealedPage.handlerName {
            wrapsTurbo = true
            super.add(TurboMessageHandler(wrapping: scriptMessageHandler), name: name)
            return
        }
        guard Self.guarded.contains(name) else {
            super.add(scriptMessageHandler, name: name)
            return
        }
        guardedNames.insert(name)
        super.add(OwnPageOnlyHandler(wrapping: scriptMessageHandler, name: name), name: name)
    }

    /// Pure (FrameGuardTests): a message from the main frame of the app's own site (scheme, host and port)
    static func isTrusted(isMainFrame: Bool, scheme: String, host: String, port: Int, baseURL: URL) -> Bool {
        guard isMainFrame,
              let ownScheme = baseURL.scheme?.lowercased(),
              let ownHost = baseURL.host?.lowercased() else { return false }
        return scheme.lowercased() == ownScheme
            && host.lowercased() == ownHost
            && normalizedPort(port, scheme: ownScheme) == normalizedPort(baseURL.port ?? 0, scheme: ownScheme)
    }

    /// WebKit reports the default port as 0
    private static func normalizedPort(_ port: Int, scheme: String) -> Int {
        switch (scheme, port) {
        case ("https", 443), ("http", 80): return 0
        default: return port
        }
    }
}

private final class OwnPageOnlyHandler: NSObject, WKScriptMessageHandler {
    private let wrapped: WKScriptMessageHandler
    private let name: String

    init(wrapping handler: WKScriptMessageHandler, name: String) {
        wrapped = handler
        self.name = name
    }

    func userContentController(_ userContentController: WKUserContentController, didReceive message: WKScriptMessage) {
        let origin = message.frameInfo.securityOrigin
        guard FrameGuardedUserContentController.isTrusted(
            isMainFrame: message.frameInfo.isMainFrame,
            scheme: origin.protocol,
            host: origin.host,
            port: origin.port,
            baseURL: Environment.baseURL
        ) else { return }

        // Component and event of every bridge message, never its data (CrashReporting BridgeTrail)
        if name == "bridge" {
            MainActor.assumeIsolated { BridgeTrail.received(message.body) }
        }
        wrapped.userContentController(userContentController, didReceive: message)
    }
}

/// Destructive confirmations (review R1-13): a JavaScript `confirm()` (Turbo's `data-turbo-confirm`) reaches the app
/// as its text only. A page can mark the element that asks with `data-native-confirm-style="destructive"` and name the
/// action with `data-native-confirm-button="Delete"` (in the page's language); a small script tells the app on the tap,
/// just before Turbo asks, and UIController then shows that verb in the red destructive style instead of "OK". Without
/// the attributes - or when the hint does not match the question - the alert stays Cancel / OK.
@MainActor
enum ConfirmHints {
    static let handlerName = "mspConfirmHint"
    /// A hint older than this is not about the question being asked
    static let maxAge: TimeInterval = 3

    struct Hint: Equatable {
        let message: String
        let destructive: Bool
        let button: String?
        let at: Date
    }

    struct Style: Equatable {
        let button: String
        let destructive: Bool
    }

    private static var latest: Hint?

    static func record(_ hint: Hint) {
        latest = hint
    }

    /// The style for this question, using up the hint when it matches
    static func style(for message: String, now: Date = Date(), defaultButton: String) -> Style {
        let hint = latest
        latest = nil
        return resolve(message: message, hint: hint, now: now, defaultButton: defaultButton)
    }

    /// Pure (FrameGuardTests)
    nonisolated static func resolve(message: String, hint: Hint?, now: Date, defaultButton: String) -> Style {
        guard let hint, hint.message == message, now.timeIntervalSince(hint.at) <= maxAge, now >= hint.at else {
            return Style(button: defaultButton, destructive: false)
        }
        let button = hint.button?.trimmingCharacters(in: .whitespacesAndNewlines)
        return Style(button: (button?.isEmpty == false ? button : nil).map { String($0.prefix(40)) } ?? defaultButton, destructive: hint.destructive)
    }

    /// The page side: on a tap (capture phase, passive, never changes what the tap does) on an element that will ask -
    /// or inside a form that will, or a button of such a form that stands outside it (`form="…"`) - and carries the
    /// native attributes, post them. Main frame only.
    static let script = WKUserScript(source: """
    (function () {
      document.addEventListener('click', function (event) {
        try {
          var target = event.target instanceof Element ? event.target : null;
          var button = target && target.closest('button, input');
          var asking = target && (target.closest('[data-turbo-confirm]')
            || button && button.form && button.form.closest('[data-turbo-confirm]'));
          if (!asking || !asking.hasAttribute('data-native-confirm-style') && !asking.hasAttribute('data-native-confirm-button')) { return; }
          window.webkit.messageHandlers.\(handlerName).postMessage({
            message: asking.getAttribute('data-turbo-confirm') || '',
            destructive: asking.getAttribute('data-native-confirm-style') === 'destructive',
            button: asking.getAttribute('data-native-confirm-button') || ''
          });
        } catch (e) {}
      }, { capture: true, passive: true });
    })();
    """, injectionTime: .atDocumentEnd, forMainFrameOnly: true)

    static let handler = ConfirmHintHandler()
}

final class ConfirmHintHandler: NSObject, WKScriptMessageHandler {
    func userContentController(_ userContentController: WKUserContentController, didReceive message: WKScriptMessage) {
        guard let body = message.body as? [String: Any], let text = body["message"] as? String, !text.isEmpty else { return }
        let hint = ConfirmHints.Hint(
            message: text,
            destructive: body["destructive"] as? Bool ?? false,
            button: body["button"] as? String,
            at: Date()
        )
        MainActor.assumeIsolated {
            ConfirmHints.record(hint)
        }
    }
}
