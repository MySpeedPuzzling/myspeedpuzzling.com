import HotwireNative
import UIKit
import WidgetKit

/// Bridge component "app-language" (docs/features/mobile-apps/native-chrome.md "Choosing the language", web:
/// native_app_language_controller.js): pages tell the shell the language chosen in the menu. A page the app loaded in a
/// hidden tab by itself does not speak, as for `auth-state`: it may come from before the choice.
final class AppLanguageComponent: BridgeComponent {
    override class var name: String { "app-language" }

    override func onReceive(message: Message) {
        guard message.event == "connect", let data: LanguageData = message.data() else { return }

        Task { @MainActor in
            // The menu's page is no tab, but the language is chosen there
            let page = self.delegate?.destination as? UIViewController
            guard page is SideMenuViewController || TabStartOver.reportCounts(page) else { return }
            if AppLanguage.accept(data.language) { Self.changed?() }
            if let chosen = AppLanguage.chosen(), WidgetLanguage.save(chosen) {
                WidgetCenter.shared.reloadAllTimelines()
            }
        }
    }

    /// Set by SceneController: the tab labels take the new language
    @MainActor static var changed: (() -> Void)?

    struct LanguageData: Decodable {
        let language: String?
    }
}

/// Home-screen quick actions (long press on the icon): IncomingLinks.swift opens `/native/shortcut/<name>`. Set by the app
/// and not in Info.plist, whose titles only ever follow the phone. The titles stay in `InfoPlist.strings`.
enum QuickActions {
    static let all: [(name: String, title: String, symbol: String)] = [
        ("add", "Add time", "plus.circle"),
        ("stopwatch", "Stopwatch", "stopwatch"),
        ("scan", "Scan a puzzle", "barcode.viewfinder"),
        ("search", "Search puzzles", "magnifyingglass"),
    ]

    @MainActor static func publish() {
        UIApplication.shared.shortcutItems = all.map { action in
            UIApplicationShortcutItem(
                type: "com.myspeedpuzzling.app.shortcut.\(action.name)",
                localizedTitle: AppLanguage.text(action.title, table: "InfoPlist"),
                localizedSubtitle: nil,
                icon: UIApplicationShortcutIcon(systemImageName: action.symbol)
            )
        }
    }
}
