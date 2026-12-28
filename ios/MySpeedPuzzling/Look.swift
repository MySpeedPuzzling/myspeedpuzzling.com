import Foundation

/// Light or dark: which look a screen has, and what the app remembers (docs/features/mobile-apps/dark-mode.md "The
/// contract between page and shell"). Pure, LookTests; Android's twin is `Look.kt` with the same table of cases.
enum Look: String {
    case light, dark

    /// The choice made on this phone, as the page sends it
    enum Setting: String {
        case auto, light, dark
    }

    /// What is known about the page in front
    enum Page: Equatable {
        /// Still on its way, or loaded a moment ago: nothing changes on the screen yet
        case loading
        /// Loaded, and still silent after the wait: a page from before the dark look, or the look is closed on the server
        case silent
        /// Its `connect` came
        case said(Setting, staysLight: Bool)
    }

    static func of(page: Page, addressIsLight: Bool, remembered: Setting?, phoneIsDark: Bool) -> Look {
        if addressIsLight { return .light }
        switch page {
        case .silent: return .light
        case .said(_, staysLight: true): return .light
        case .said(let setting, staysLight: false): return resolve(setting, phoneIsDark)
        case .loading: return resolve(remembered ?? .light, phoneIsDark)
        }
    }

    /// The setting to keep for the next page and the next start, nil = never told anything
    static func remember(page: Page, addressIsLight: Bool, remembered: Setting?) -> Setting? {
        switch page {
        case .loading: return remembered
        case .silent: return addressIsLight ? remembered : nil
        case .said(let setting, _): return setting
        }
    }

    /// The `connect` of a page; nil when it is not one of ours to read (a word a later site may add)
    static func said(setting: String?, page: String?) -> Page? {
        guard let setting = setting.flatMap(Setting.init(rawValue:)) else { return nil }
        return .said(setting, staysLight: page == "light")
    }

    private static func resolve(_ setting: Setting, _ phoneIsDark: Bool) -> Look {
        switch setting {
        case .auto: return phoneIsDark ? .dark : .light
        case .light: return .light
        case .dark: return .dark
        }
    }
}
