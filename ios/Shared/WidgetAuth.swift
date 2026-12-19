import Foundation
import Security

/// The personal widget's read-only token and whose it is (docs/features/mobile-apps/widget.md "My puzzling on iOS").
/// Handed over by the signed-in page (bridge component `widget`, WidgetComponent.swift), sent only to
/// `/native/widget/me_v1.json`, never logged. `account` = the player's id: the widget shows saved numbers only while they
/// are this account's.
struct WidgetCredential: Codable, Equatable {
    var token: String
    var account: String
}

/// What the Keychain answered. `failed` is never "signed out": the phone may not have been unlocked since it started
enum WidgetCredentialRead: Equatable {
    case found(WidgetCredential)
    case none
    case failed
}

/// The widget's half: it only ever reads. The app is the one writer, so the two processes cannot overwrite each other -
/// a late answer or a 401 in the widget has nothing of a newer sign-in to destroy.
protocol WidgetCredentialReading {
    func read() -> WidgetCredentialRead
}

protocol WidgetCredentialStore: WidgetCredentialReading {
    /// Replaces what is there in one step; true when stored
    func save(_ credential: WidgetCredential) -> Bool
    /// True when nothing is stored any more
    func delete() -> Bool
}

/// The item in the Keychain access group the app and the widget share (`keychain-access-groups` in both entitlements
/// files). Readable after the first unlock - a widget refreshes on a locked phone - and on this device only: never in a
/// backup, never synced.
struct KeychainWidgetCredentialStore: WidgetCredentialStore {
    /// `<team>.com.myspeedpuzzling.app.shared` (Info.plist MSPKeychainGroup of both targets)
    var accessGroup: String? = Bundle.main.object(forInfoDictionaryKey: "MSPKeychainGroup") as? String
    var service = "com.myspeedpuzzling.app.widget-token"

    private var item: [CFString: Any] {
        var query: [CFString: Any] = [
            kSecClass: kSecClassGenericPassword,
            kSecAttrService: service,
            kSecAttrAccount: "personal",
        ]
        // Always named: without it an add goes to the app's own group, where the widget never sees it
        if let accessGroup {
            query[kSecAttrAccessGroup] = accessGroup
        }
        return query
    }

    func read() -> WidgetCredentialRead {
        var query = item
        query[kSecReturnData] = true
        query[kSecMatchLimit] = kSecMatchLimitOne
        var result: AnyObject?

        switch SecItemCopyMatching(query as CFDictionary, &result) {
        case errSecSuccess:
            guard let data = result as? Data, let credential = try? JSONDecoder().decode(WidgetCredential.self, from: data) else { return .failed }
            return .found(credential)
        case errSecItemNotFound:
            return .none
        default:
            return .failed
        }
    }

    func save(_ credential: WidgetCredential) -> Bool {
        guard let data = try? JSONEncoder().encode(credential) else { return false }
        // In place: a widget reading in between sees the old or the new token, never "signed out"
        let updated = SecItemUpdate(item as CFDictionary, [kSecValueData: data] as CFDictionary)
        guard updated == errSecItemNotFound else { return updated == errSecSuccess }

        var new = item
        new[kSecValueData] = data
        new[kSecAttrAccessible] = kSecAttrAccessibleAfterFirstUnlockThisDeviceOnly
        return SecItemAdd(new as CFDictionary, nil) == errSecSuccess
    }

    func delete() -> Bool {
        let status = SecItemDelete(item as CFDictionary)
        return status == errSecSuccess || status == errSecItemNotFound
    }
}

/// How a page's report changes the stored token - Android's `WidgetTokenChange`, the same rules
enum WidgetTokenChange: Equatable {
    /// The same token as stored (the token is the same all day)
    case none
    /// A new token of the same account (the next day, a new password): the numbers stay
    case refreshed
    /// Signed in, or another account: the previous account's numbers must go at once
    case newAccount
    /// Signed out: token and numbers go
    case signedOut

    static func of(stored: WidgetCredentialRead, reported: WidgetCredential?) -> WidgetTokenChange {
        guard let reported else { return stored == .none ? .none : .signedOut }
        guard case .found(let current) = stored, current.account == reported.account else { return .newAccount }
        return current.token == reported.token ? .none : .refreshed
    }
}

/// The app's half: what a page reported goes into the Keychain
struct WidgetAuth {
    var store: WidgetCredentialStore

    /// The token and account a page sent, or nil for a guest's page (both are needed)
    static func credential(token: String?, account: String?) -> WidgetCredential? {
        guard let token, !token.isEmpty, let account, !account.isEmpty else { return nil }
        return WidgetCredential(token: token, account: account)
    }

    /// Stores or drops the token; returns what changed for the widget, so the caller redraws it only then
    func accept(_ reported: WidgetCredential?) -> WidgetTokenChange {
        let change = WidgetTokenChange.of(stored: store.read(), reported: reported)
        switch change {
        case .none:
            return .none
        case .signedOut:
            return store.delete() ? .signedOut : .none
        case .refreshed, .newAccount:
            guard let reported, !store.save(reported) else { return change }
            // Not stored (a build without the entitlement): at least never keep another account's token
            if change == .newAccount { _ = store.delete() }
            return .none
        }
    }
}

/// The widget's kind: permanent, placed widgets are found by it. Here because the app reloads it by name
enum WidgetKinds {
    static let myPuzzling = "MyPuzzlingWidget"
    static let following = "FollowingWidget"

    /// The widgets drawn from the player's token - redrawn when it arrives, changes or goes
    static let personal = [myPuzzling, following]
}
