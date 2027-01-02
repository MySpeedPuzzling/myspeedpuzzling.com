import UIKit
import WebKit

/// The strip behind an iPad's glass top bar while the page is dimmed (docs/features/mobile-apps/native-chrome.md "The strips and
/// the dim"). WebKit paints it in the colour of what stands at the page's upper edge, but on an iPad it looks there only until a
/// finger touches the page (`Page::canSampleTopFixedContainerEdge()`; the iPhone looks always): the strip stayed white over the
/// dimmed page. The page says each colour (assets/native_window_strips.js), and this lies over WebKit's strip as long as it does.
@MainActor
final class TopStrip: UIView {
    static let handlerName = "mspTopStrip"
    static let handler = TopStripHandler()

    /// Only where WebKit does not do it itself, and only under the glass bar
    static func isNeeded(on idiom: UIUserInterfaceIdiom, glass: Bool = GlassTopBar.isAvailable) -> Bool {
        idiom == .pad && glass
    }

    init() {
        super.init(frame: .zero)
        isUserInteractionEnabled = false
        isAccessibilityElement = false
        autoresizingMask = .flexibleWidth
        isHidden = true
    }

    @available(*, unavailable)
    required init?(coder: NSCoder) { fatalError("init(coder:) has not been implemented") }

    /// The page's word: `rgb(160, 164, 171)`, or anything else for "as WebKit has it"
    func wear(_ said: String) {
        let colour = Self.colour(of: said)
        backgroundColor = colour
        isHidden = colour == nil
    }

    func reach(down height: CGFloat) {
        frame = CGRect(x: 0, y: 0, width: superview?.bounds.width ?? 0, height: height)
    }

    /// The clock and the battery stand on this strip while it has a colour; nil = the system's to choose, as without it
    var clock: UIStatusBarStyle? {
        isHidden || bounds.height == 0 ? nil : backgroundColor.map(Self.clock(on:))
    }

    /// Black or white, whichever is easier to read on it (WCAG's contrast: both are equal at a luminance of 0.179)
    nonisolated static func clock(on colour: UIColor) -> UIStatusBarStyle {
        var (red, green, blue): (CGFloat, CGFloat, CGFloat) = (0, 0, 0)
        colour.getRed(&red, green: &green, blue: &blue, alpha: nil)
        let light = [red, green, blue].map { $0 <= 0.04045 ? $0 / 12.92 : pow(($0 + 0.055) / 1.055, 2.4) }
        return light[0] * 0.2126 + light[1] * 0.7152 + light[2] * 0.0722 > 0.179 ? .darkContent : .lightContent
    }

    nonisolated static func colour(of said: String) -> UIColor? {
        guard said.hasPrefix("rgb("), said.hasSuffix(")") else { return nil }
        let parts = said.dropFirst(4).dropLast().split(separator: ",").map { Double($0.trimmingCharacters(in: .whitespaces)) }
        guard parts.count == 3, case let channels = parts.compactMap({ $0 }), channels.count == 3, channels.allSatisfy({ (0...255).contains($0) }) else { return nil }
        return UIColor(red: channels[0] / 255, green: channels[1] / 255, blue: channels[2] / 255, alpha: 1)
    }
}

final class TopStripHandler: NSObject, WKScriptMessageHandler {
    func userContentController(_ userContentController: WKUserContentController, didReceive message: WKScriptMessage) {
        MainActor.assumeIsolated {
            guard message.frameInfo.isMainFrame, let said = message.body as? String else { return }
            (message.webView as? MspWebView)?.wearTopStrip(said)
        }
    }
}
