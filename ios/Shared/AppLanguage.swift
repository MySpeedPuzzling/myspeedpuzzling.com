import Foundation
import os
import Security

/// The language of the app's own texts - the one chosen in the app's menu, not the phone's (Jan 2026-12-15,
/// docs/features/mobile-apps/native-chrome.md "Choosing the language"). Pages report it (AppLanguageComponent); until
/// one was ever chosen the phone's language counts. iOS offers no way to change a running app's language, so every text
/// is looked up here, in the chosen language's own `.lproj`.
enum AppLanguage {
    static let supported = ["en", "cs", "de", "es", "fr", "ja"]

    private static let key = "MSPAppLanguage"
    private static let systemKey = "AppleLanguages"

    /// The chosen language, nil = never chosen
    static func chosen(defaults: UserDefaults = .standard) -> String? {
        defaults.string(forKey: key).flatMap { supported.contains($0) ? $0 : nil }
    }

    /// Takes over what a page reported; true when it changed. "Never chosen" (nil - a page right after signing out, where
    /// only the account knew the language) changes nothing: the app stays in the language it is in. iOS's own texts (Back,
    /// Cancel, the edit menu, permission prompts) follow from the next start on: `AppleLanguages`, where the app's language
    /// of the iOS Settings lives too.
    static func accept(_ language: String?, defaults: UserDefaults = .standard, region: String? = Locale.current.region?.identifier) -> Bool {
        guard let language, supported.contains(language), language != chosen(defaults: defaults) else { return false }
        defaults.set(language, forKey: key)
        defaults.set([region.map { "\(language)-\($0)" } ?? language], forKey: systemKey)
        return true
    }

    /// A text of the app in the chosen language
    static func text(_ key: String, table: String? = nil) -> String {
        text(key, table: table, language: chosen())
    }

    static func text(_ key: String, table: String? = nil, language: String?, in main: Bundle = .main) -> String {
        guard let language, let path = main.path(forResource: language, ofType: "lproj"), let bundle = Bundle(path: path) else {
            return main.localizedString(forKey: key, value: nil, table: table)
        }
        return bundle.localizedString(forKey: key, value: nil, table: table)
    }
}

/// The chosen language for the widgets, which run in a process of their own: the app leaves it in the Keychain group both
/// share (as the widget's token, WidgetAuth.swift). The app writes, the widgets read.
enum WidgetLanguage {
    private static var item: [CFString: Any] {
        var query: [CFString: Any] = [
            kSecClass: kSecClassGenericPassword,
            kSecAttrService: "com.myspeedpuzzling.app.language",
            kSecAttrAccount: "chosen",
        ]
        if let group = Bundle.main.object(forInfoDictionaryKey: "MSPKeychainGroup") as? String {
            query[kSecAttrAccessGroup] = group
        }
        return query
    }

    /// True when the widgets have to be drawn again. Called with every report, so a save that failed is tried again
    static func save(_ language: String) -> Bool {
        guard read() != language else { return false }
        let data = Data(language.utf8)
        let updated = SecItemUpdate(item as CFDictionary, [kSecValueData: data] as CFDictionary)
        guard updated == errSecItemNotFound else { return updated == errSecSuccess }
        var new = item
        new[kSecValueData] = data
        // Readable on a locked phone, like the token; never in a backup
        new[kSecAttrAccessible] = kSecAttrAccessibleAfterFirstUnlockThisDeviceOnly
        return SecItemAdd(new as CFDictionary, nil) == errSecSuccess
    }

    static func read() -> String? {
        var query = item
        query[kSecReturnData] = true
        query[kSecMatchLimit] = kSecMatchLimitOne
        var result: AnyObject?
        guard SecItemCopyMatching(query as CFDictionary, &result) == errSecSuccess, let data = result as? Data,
              let language = String(data: data, encoding: .utf8), AppLanguage.supported.contains(language) else { return nil }
        return language
    }

    /// The locale the widgets draw in: the chosen language, else the one iOS picked for them, with the phone's region
    static var current: Locale { shared.withLock { $0 } }

    /// Widgets may be drawn on several threads at once
    private static let shared = OSAllocatedUnfairLock(initialState: locale())

    /// Read again for every drawing: a widget's process outlives a choice in the app's menu
    static func refresh() -> Locale {
        let locale = locale()
        shared.withLock { $0 = locale }
        return locale
    }

    private static func locale() -> Locale {
        var parts = Locale.Components(identifier: read() ?? Bundle.main.preferredLocalizations.first ?? "en")
        parts.region = Locale.current.region
        return Locale(components: parts)
    }
}
