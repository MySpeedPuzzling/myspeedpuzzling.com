import Foundation

enum Environment {
    /// The site the app shows; set per build configuration in ios/Config/*.xcconfig.
    static let baseURL: URL = {
        guard let value = Bundle.main.object(forInfoDictionaryKey: "MSPBaseURL") as? String,
              let url = URL(string: value) else {
            fatalError("MSPBaseURL missing in Info.plist")
        }
        return url
    }()

    /// Store billing (the `store-subscription` component, StoreKit listener): `MSP_STORE_BILLING` in ios/Config/*.xcconfig,
    /// `NO` for a build without it (docs/features/mobile-apps/store-billing-bridge.md).
    static let storeBillingEnabled: Bool = isEnabled(Bundle.main.object(forInfoDictionaryKey: "MSPStoreBilling"))

    static func isEnabled(_ value: Any?) -> Bool {
        if let value = value as? Bool { return value }
        guard let value = value as? String else { return false }
        return ["yes", "true", "1"].contains(value.trimmingCharacters(in: .whitespaces).lowercased())
    }
}
