// How long WebKit (Safari, the iPhone app) needs to put a page in, as Turbo does it. Only on a Mac:
//
//   swift assets/build/measure-put-in.swift page.html one.css [other.css …]
//
// page.html = a saved page ("Show source" of a long list, never of a real player in the repo), the sheets = whole ones, for
// example public/build/app.*.css of main and of a branch. Compare whole sheets only: right after a single rule was changed in
// an open page everything is worked out anew anyway, so the next measurement there says nothing.
//
// Each sheet: three fresh documents, in each the page goes in once cold and three times warm. The medians are printed.
import AppKit
import WebKit

let files = Array(CommandLine.arguments.dropFirst())

guard files.count >= 2 else {
    print("page.html one.css [other.css …]")
    exit(1)
}

final class Loaded: NSObject, WKNavigationDelegate {
    var goOn: CheckedContinuation<Void, Never>?

    func webView(_ webView: WKWebView, didFinish navigation: WKNavigation!) {
        goOn?.resume()
        goOn = nil
    }
}

let script = """
const page = new DOMParser().parseFromString(html.replace(/<script[\\s\\S]*?<\\/script>/g, ''), 'text/html');
const body = document.importNode(page.body, true);
const empty = document.body;
empty.className = body.className;
document.body.offsetHeight;
const once = () => {
    const start = performance.now();
    empty.replaceWith(body);
    const isIn = performance.now();
    document.body.offsetHeight;
    const isDrawn = performance.now();
    body.replaceWith(empty);
    document.body.offsetHeight;
    return [isIn - start, isDrawn - isIn];
};
const cold = once();
const warm = [once(), once(), once()];
const middle = (part) => warm.map((times) => times[part]).sort((a, b) => a - b)[1];
return [...cold, middle(0), middle(1), body.querySelectorAll('*').length];
"""

let app = NSApplication.shared
app.setActivationPolicy(.prohibited)

@MainActor
func measure() async throws {
    let html = try String(contentsOfFile: files[0], encoding: .utf8)

    for sheet in files.dropFirst() {
        let css = try String(contentsOfFile: sheet, encoding: .utf8)
        var times: [[Double]] = []

        for _ in 0..<3 {
            let size = NSRect(x: 0, y: 0, width: 390, height: 844)
            let window = NSWindow(contentRect: size, styleMask: [], backing: .buffered, defer: false)
            let view = WKWebView(frame: size)
            let loaded = Loaded()
            window.contentView = view
            view.navigationDelegate = loaded
            await withCheckedContinuation { goOn in
                loaded.goOn = goOn
                view.loadHTMLString("<!DOCTYPE html><html><head><style>\(css)</style></head><body><p>-</p></body></html>", baseURL: nil)
            }
            times.append(try await view.callAsyncJavaScript(script, arguments: ["html": html], contentWorld: .page) as? [Double] ?? [])
        }

        let middle = (0..<4).map { part in Int(times.map { $0[part] }.sorted()[1].rounded()) }
        print("\((sheet as NSString).lastPathComponent), \(Int(times[0][4])) elements: cold \(middle[0]) ms in + \(middle[1]) ms layout, warm \(middle[2]) + \(middle[3])")
    }
}

Task { @MainActor in
    do {
        try await measure()
        exit(0)
    } catch {
        print(error.localizedDescription)
        exit(1)
    }
}

app.run()
