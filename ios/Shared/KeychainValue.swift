import Foundation
import Security

/// One small value in the Keychain, on this device only and readable on a locked phone once it was unlocked after its start.
/// `shared` = in the group the app and its widget extension have in common (WidgetAuth.swift), else the app's own.
struct KeychainValue {
    let service: String
    var shared = false

    private var item: [CFString: Any] {
        var query: [CFString: Any] = [
            kSecClass: kSecClassGenericPassword,
            kSecAttrService: service,
            kSecAttrAccount: "value",
        ]
        if shared, let group = Bundle.main.object(forInfoDictionaryKey: "MSPKeychainGroup") as? String {
            query[kSecAttrAccessGroup] = group
        }
        return query
    }

    func read() -> Data? {
        var query = item
        query[kSecReturnData] = true
        query[kSecMatchLimit] = kSecMatchLimitOne
        var result: AnyObject?
        guard SecItemCopyMatching(query as CFDictionary, &result) == errSecSuccess else { return nil }
        return result as? Data
    }

    @discardableResult
    func save(_ data: Data) -> Bool {
        let updated = SecItemUpdate(item as CFDictionary, [kSecValueData: data] as CFDictionary)
        guard updated == errSecItemNotFound else { return updated == errSecSuccess }
        var new = item
        new[kSecValueData] = data
        new[kSecAttrAccessible] = kSecAttrAccessibleAfterFirstUnlockThisDeviceOnly
        return SecItemAdd(new as CFDictionary, nil) == errSecSuccess
    }

    func delete() {
        SecItemDelete(item as CFDictionary)
    }
}
