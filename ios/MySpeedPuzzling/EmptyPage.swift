import UIKit
import WebKit

/// A page that counts as loaded and has nothing in it, or does not answer at all (docs/features/mobile-apps/
/// crash-reporting.md "Page stays empty"). The stuck-screen watchdog ends once a page rendered, and a page whose process
/// iOS ended is known without asking (EndedPage); this one asks the page in front about 2, 4 and 7 s after it is shown
/// (rendered, its tab or screen opened, the app back in front). Empty every time → one report, and a page with nothing in it
/// is loaded again, once. Android: EmptyPage.kt, which looks at the screen itself.
enum EmptyPage {
    static let looksAt: [TimeInterval] = [2, 4, 7]
    static let answerLimit: TimeInterval = 3
    /// The page cannot be asked yet (pictures still load, a sheet is over it): again after this long, this often at most
    static let retryPause: TimeInterval = 2
    static let retries = 30
    /// One report of each kind an hour
    static let reportPause: TimeInterval = 3600

    enum Kind: String {
        /// No text, picture or field in the document: loading it again loses nothing
        case nothingInside = "nothing inside"
        case noAnswer = "no answer"
    }

    static let script = """
    (function(){var b=document.body;return document.readyState==='complete'&&(!b||((b.innerText||'').trim().length===0
    &&!b.querySelector('img,svg,canvas,video,iframe,input,select,textarea')));})()
    """

    /// The page's answer, nil: none in time. Returns nil for a page with something in it
    static func kind(answer: Bool?) -> Kind? {
        guard let answer else { return .noAnswer }
        return answer ? .nothingInside : nil
    }

    /// What was reported and loaded again, for all screens: several tabs may be empty at once
    struct Memory {
        private var reportedAt: [Kind: Date] = [:]
        private var loadedAgain: Set<URL> = []

        mutating func reports(_ kind: Kind, now: Date = Date()) -> Bool {
            if let last = reportedAt[kind], now.timeIntervalSince(last) < EmptyPage.reportPause { return false }
            reportedAt[kind] = now
            return true
        }

        /// Once, and again only after the page was seen with something in it: never in a loop
        mutating func loadsAgain(_ url: URL, _ kind: Kind) -> Bool {
            kind == .nothingInside && loadedAgain.insert(url).inserted
        }

        mutating func seenFine(_ url: URL) {
            loadedAgain.remove(url)
        }
    }
}

@MainActor
final class EmptyPageWatch {
    private static var memory = EmptyPage.Memory()

    /// The page in front to ask, nil: none to judge (an error screen, a load running, a sheet over it, the app not in front)
    private let page: () -> (webView: WKWebView, url: URL)?
    private let loadAgain: () -> Void
    /// Answers of an older look count no more
    private var generation = 0
    /// Between the screen's appearing and disappearing: a hidden tab or a screen pushed over is not asked
    private var onScreen = false
    private var observer: NSObjectProtocol?

    init(page: @escaping () -> (webView: WKWebView, url: URL)?, loadAgain: @escaping () -> Void) {
        self.page = page
        self.loadAgain = loadAgain
        observer = NotificationCenter.default.addObserver(forName: UIApplication.didBecomeActiveNotification, object: nil, queue: .main) { [weak self] _ in
            MainActor.assumeIsolated { self?.shown() }
        }
    }

    deinit {
        if let observer { NotificationCenter.default.removeObserver(observer) }
    }

    func appeared() {
        onScreen = true
        shown()
    }

    /// The page is shown (rendered, the app back in front): looks from now on
    func shown() {
        guard onScreen else { return }
        generation += 1
        look(0, generation)
    }

    func disappeared() {
        onScreen = false
        generation += 1
    }

    private func look(_ index: Int, _ mine: Int, retry: Int = 0) {
        let pause = EmptyPage.looksAt[index] - (index == 0 ? 0 : EmptyPage.looksAt[index - 1])
        after(retry > 0 ? EmptyPage.retryPause : pause, mine) { [weak self] in
            guard let self else { return }
            guard let (webView, url) = self.page() else {
                if retry < EmptyPage.retries { self.look(index, mine, retry: retry + 1) }
                return
            }
            self.ask(webView, mine) { [weak self] answer in
                guard let self else { return }
                guard let kind = EmptyPage.kind(answer: answer) else { return Self.memory.seenFine(url) }
                guard index == EmptyPage.looksAt.count - 1 else { return self.look(index + 1, mine) }
                self.empty(kind, url)
            }
        }
    }

    private func ask(_ webView: WKWebView, _ mine: Int, then: @escaping @MainActor (Bool?) -> Void) {
        var told = false
        let tell: @MainActor (Bool?) -> Void = { answer in
            guard !told else { return }
            told = true
            then(answer)
        }
        webView.evaluateJavaScript(EmptyPage.script) { [weak self] result, _ in
            guard self?.generation == mine else { return }
            tell(result as? Bool)
        }
        after(EmptyPage.answerLimit, mine) { tell(nil) }
    }

    private func empty(_ kind: EmptyPage.Kind, _ url: URL) {
        guard page()?.url == url else { return }
        let again = Self.memory.loadsAgain(url, kind)
        if Self.memory.reports(kind) {
            CrashReporting.reportEmptyPage(path: DiagnosticsScrubber.pathTemplate(of: url), kind: kind, loadedAgain: again)
        }
        if again { loadAgain() }
    }

    private func after(_ seconds: TimeInterval, _ mine: Int, _ run: @escaping @MainActor () -> Void) {
        DispatchQueue.main.asyncAfter(deadline: .now() + seconds) { [weak self] in
            MainActor.assumeIsolated {
                guard self?.generation == mine else { return }
                run()
            }
        }
    }
}
