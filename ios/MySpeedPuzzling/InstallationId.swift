import Foundation
import Security

/// The push installation id (docs/features/mobile-apps/push-notifications.md, review R3-9): the server keys a phone's
/// device row by it and removes that row on sign-out. It lived in UserDefaults, which iCloud backups and Quick Start
/// carry to a new iPhone - two phones then shared one row, overwrote each other's token and signed each other out of
/// pushes. It now lives in the Keychain as `kSecAttrAccessibleAfterFirstUnlockThisDeviceOnly`, which is never restored
/// to another device. The old UserDefaults value is moved once (so the server's row and its token stay this phone's)
/// and then deleted, so later backups do not carry it. Phones already restored from such a backup before this build
/// keep sharing the moved id - nothing on the phone can tell them apart.
enum InstallationId {
    enum Read: Equatable {
        case found(String)
        case notFound
        /// Any other Keychain error (e.g. the phone has not been unlocked since it started): never a reason to mint
        /// and store a new id over the one that may be there
        case failed
    }

    protocol Store {
        func read() -> Read
        /// True when the value is stored
        func add(_ value: String) -> Bool
    }

    /// The id to use, and whether it is settled (stored where it belongs) - an unsettled one is used for this launch
    /// only and resolved again next time. Pure apart from the stores (InstallationIdTests).
    static func resolve(keychain: Store, defaults: UserDefaults, legacyKey: String, make: () -> String) -> (id: String, settled: Bool) {
        let legacy = defaults.string(forKey: legacyKey)

        switch keychain.read() {
        case .found(let id):
            if legacy != nil {
                defaults.removeObject(forKey: legacyKey)
            }
            return (id, true)
        case .notFound:
            let id = legacy ?? make()
            if keychain.add(id) {
                defaults.removeObject(forKey: legacyKey)
                return (id, true)
            }
            // The Keychain refused: keep the old place, so the id at least stays the same on this phone
            defaults.set(id, forKey: legacyKey)
            return (id, true)
        case .failed:
            if let legacy {
                return (legacy, false)
            }
            return (make(), false)
        }
    }

    struct Keychain: Store {
        var service = "com.myspeedpuzzling.app.push"
        var account = "installationId"

        func read() -> Read {
            var result: AnyObject?
            let status = SecItemCopyMatching([
                kSecClass: kSecClassGenericPassword,
                kSecAttrService: service,
                kSecAttrAccount: account,
                kSecReturnData: true,
                kSecMatchLimit: kSecMatchLimitOne,
            ] as CFDictionary, &result)

            switch status {
            case errSecSuccess:
                guard let data = result as? Data, let id = String(data: data, encoding: .utf8), !id.isEmpty else { return .failed }
                return .found(id)
            case errSecItemNotFound:
                return .notFound
            default:
                return .failed
            }
        }

        func add(_ value: String) -> Bool {
            SecItemAdd([
                kSecClass: kSecClassGenericPassword,
                kSecAttrService: service,
                kSecAttrAccount: account,
                kSecAttrAccessible: kSecAttrAccessibleAfterFirstUnlockThisDeviceOnly,
                kSecValueData: Data(value.utf8),
            ] as CFDictionary, nil) == errSecSuccess
        }
    }
}
