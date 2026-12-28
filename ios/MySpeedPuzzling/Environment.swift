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

    /// The menu under the card (SideMenu): `MSP_SIDE_MENU`, off until Jan has said yes to it on his own phone. Off, the app
    /// does not name `side-menu` to the site, makes no second web view and takes no finger - it is the app of before
    static let sideMenuEnabled: Bool = isEnabled(Bundle.main.object(forInfoDictionaryKey: "MSPSideMenu"))

    static func isEnabled(_ value: Any?) -> Bool {
        if let value = value as? Bool { return value }
        guard let value = value as? String else { return false }
        return ["yes", "true", "1"].contains(value.trimmingCharacters(in: .whitespaces).lowercased())
    }
}
