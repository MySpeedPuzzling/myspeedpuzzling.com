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

    /// The menu under the card (SideMenu): `MSP_SIDE_MENU`, on from 1.4.0 (the site decides who gets it). Off, the app
    /// does not name `side-menu` to the site, makes no second web view and takes no finger - it is the app of before
    static let sideMenuEnabled: Bool = isEnabled(Bundle.main.object(forInfoDictionaryKey: "MSPSideMenu"))

    /// The dark look (Appearance.swift, dark-mode.md): `MSP_DARK_LOOK`, on from 1.4.0 (the site decides). Off, the app does not name
    /// `appearance` to the site, so no page turns dark, and Info.plist holds the whole app light as before
    static let darkLookEnabled: Bool = isEnabled(Bundle.main.object(forInfoDictionaryKey: "MSPDarkLook"))

    static func isEnabled(_ value: Any?) -> Bool {
        if let value = value as? Bool { return value }
        guard let value = value as? String else { return false }
        return ["yes", "true", "1"].contains(value.trimmingCharacters(in: .whitespaces).lowercased())
    }
}
