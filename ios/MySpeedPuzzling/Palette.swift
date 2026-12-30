import SwiftUI
import UIKit

/// Every colour the app paints itself, in one place (docs/features/mobile-apps/dark-mode.md). The names are the design's
/// (dark blue, Jan 2026-12-27). The dark values show only in a build with the dark look (Appearance.swift).
///
/// Not here: what the system colours by itself (`.label`, `.secondaryLabel`, alerts, menus), the launch screen's
/// `LaunchBackground`, and the widgets (`WidgetBrand`), which follow the phone and not the app.
enum Palette {
    // MARK: Grounds

    /// The page's ground, and with it the bars', the sheets' and the blank screens'
    static let page = colour(0xFFFFFF, dark: 0x0F1526)
    /// Under the card, where the menu lies (SideMenu)
    static let menuGround = colour(0xF3F5F9, dark: 0x1C243A)
    /// Laid over the page while the menu is open: 45 % of the ink, in the dark half black (Jan's pick, 2026-12-28)
    static let dimming = UIColor { $0.userInterfaceStyle == .dark ? fixed(0x000000, alpha: 0.5) : fixed(0x2B3445, alpha: 0.45) }
    /// The fine line along the card's round side, only in the dark: black on dark blue has no edge of its own ($edge of the site)
    static let cardEdge = UIColor { $0.userInterfaceStyle == .dark ? fixed(0x4A5676) : .clear }
    static let cardShadow = colour(0x2B3445, dark: 0x000000)

    // MARK: The main colour: coral, purple in the dark

    /// Under white words and signs: filled buttons, the round initials, the Add disc ($primary-fill of the site)
    static let coral = colour(0xFE696A, dark: 0x7457E0)
    /// Words and signs on coral
    static let onCoral = colour(0xFFFFFF, dark: 0xFFFFFF)
    /// Words and signs in the bars and on the page in it: Cancel, "Try again". The system's own windows take AccentColor,
    /// which in the dark is a middle purple: the calendar paints it under white numbers and also draws small signs with it
    static let barTint = colour(0xFE696A, dark: 0xBCAEFF)
    /// The ground of an unread count: coral in both looks, it says that something waits ($stays-coral of the site)
    static let badge = colour(0xFE696A, dark: 0xD23C40)

    // MARK: Tab bar

    /// $gray-700
    static let tabIdle = colour(0x4B566B, dark: 0xCDD4E3)
    static let tabSelected = colour(0xE5484D, dark: 0xDDD5FF)
    static let tabSelectedName = colour(0xC22B2F, dark: 0xFFFFFF)
    /// The selected tab's marker ($primary-tint of the site, $chosen-ground in the dark) and the line around it
    static let tabMarker = colour(0xFFEDED, dark: 0x43388A)
    static let tabMarkerLine = colour(0xF2A19E, dark: 0x9D8BFF)
    /// Behind the glass, laid on with TabBarLook.plateOpacity
    static let tabPlate = colour(0xFFFFFF, dark: 0x29324C)

    /// Follows the look of the view it is painted in. A picture or a `CGColor` made of it stays as it was
    private static func colour(_ light: UInt32, dark: UInt32) -> UIColor {
        UIColor { $0.userInterfaceStyle == .dark ? fixed(dark) : fixed(light) }
    }

    private static func fixed(_ hex: UInt32, alpha: CGFloat = 1) -> UIColor {
        UIColor(
            red: CGFloat(hex >> 16 & 0xFF) / 255,
            green: CGFloat(hex >> 8 & 0xFF) / 255,
            blue: CGFloat(hex & 0xFF) / 255,
            alpha: alpha
        )
    }
}

extension Color {
    /// SwiftUI screens (ErrorScreen) take the same colours
    static func palette(_ colour: UIColor) -> Color { Color(uiColor: colour) }
}
