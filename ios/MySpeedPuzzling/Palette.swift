import SwiftUI
import UIKit

/// Every colour the app paints itself, in one place (docs/features/mobile-apps/dark-mode.md). The names are the design's
/// (dark blue, Jan 2026-12-27), so the dark value of each one is added here and nowhere else. Until then: light only.
///
/// Not here: what the system colours by itself (`.label`, `.secondaryLabel`, alerts, menus), the launch screen's
/// `LaunchBackground`, and the widgets (`WidgetBrand`), which follow the phone and not the app.
enum Palette {
    // MARK: Grounds

    /// The page's ground, and with it the bars', the sheets' and the blank screens'
    static let page = colour(0xFFFFFF)
    /// Under the card, where the menu lies (SideMenu)
    static let menuGround = colour(0xF3F5F9)
    /// Laid over the page while the menu is open, and the shadow of the card
    static let dimming = colour(0x2B3445)

    // MARK: Coral

    /// The site's $primary (assets/styles/_variables.scss): filled buttons, the round initials
    static let coral = colour(0xFE696A)
    /// Words and signs on coral
    static let onCoral = colour(0xFFFFFF)
    /// Words and signs in the bars and on the page in coral: Cancel, "Try again"
    static let barTint = colour(0xFE696A)
    /// The ground of an unread count
    static let badge = colour(0xFE696A)

    // MARK: Tab bar

    /// $gray-700
    static let tabIdle = colour(0x4B566B)
    static let tabSelected = colour(0xE5484D)
    static let tabSelectedName = colour(0xC22B2F)
    /// The selected tab's marker, the site's $primary-tint, and the line around it
    static let tabMarker = colour(0xFFEDED)
    static let tabMarkerLine = colour(0xF2A19E)
    /// Behind the glass, laid on with TabBarLook.plateOpacity
    static let tabPlate = colour(0xFFFFFF)

    private static func colour(_ hex: UInt32) -> UIColor {
        UIColor(
            red: CGFloat(hex >> 16 & 0xFF) / 255,
            green: CGFloat(hex >> 8 & 0xFF) / 255,
            blue: CGFloat(hex & 0xFF) / 255,
            alpha: 1
        )
    }
}

extension Color {
    /// SwiftUI screens (ErrorScreen) take the same colours
    static func palette(_ colour: UIColor) -> Color { Color(uiColor: colour) }
}
