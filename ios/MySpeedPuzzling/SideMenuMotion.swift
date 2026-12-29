import CoreGraphics
import Foundation

/// The numbers of the menu's movement (docs/features/mobile-apps/native-chrome.md "The menu under the card"): from
/// progress 0 = closed to 1 = open to where the card, the menu and the dimming are, and what a finger means. Pure, tested
/// without a screen (SideMenuMotionTests); SideMenu moves the views.
struct SideMenuMotion: Equatable {
    /// How far the card goes, and how wide the menu is: a strip of the page always stays to tap
    let width: CGFloat

    init(screenWidth: CGFloat) {
        width = min((screenWidth * 0.8).rounded(), 340)
    }

    func cardOffset(_ progress: CGFloat) -> CGFloat { progress * width }
    /// The menu comes along slower than the card, from under it
    func menuOffset(_ progress: CGFloat) -> CGFloat { (progress - 1) * width * 0.24 }
    func dimming(_ progress: CGFloat) -> CGFloat { progress * 0.3 }

    func progress(cardOffset: CGFloat) -> CGFloat {
        guard width > 0 else { return 0 }
        return min(max(cardOffset / width, 0), 1)
    }

    /// The card stays under the finger, and goes no further than its two ends
    func progress(from start: CGFloat, dragged distance: CGFloat) -> CGFloat {
        progress(cardOffset: cardOffset(start) + distance)
    }

    // MARK: The finger

    /// A movement counts as sideways when it is clearly flatter than high - a slanted scroll stays a scroll
    static func isSideways(_ movement: CGPoint) -> Bool {
        abs(movement.x) > abs(movement.y) * 1.4
    }

    /// Whether a drag moves the card: a closed one only to the right, an open one only to the left, one on its way both
    static func takes(_ movement: CGPoint, progress: CGFloat) -> Bool {
        guard isSideways(movement) else { return false }
        if progress <= 0 { return movement.x > 0 }
        if progress >= 1 { return movement.x < 0 }
        return true
    }

    /// Where the card goes once the finger lets go: with a throw where it was thrown, else to the nearer end.
    /// `velocity` in points a second, to the right positive
    static func opens(progress: CGFloat, velocity: CGFloat) -> Bool {
        abs(velocity) > 350 ? velocity > 0 : progress > 0.5
    }

    /// The finger's speed as a spring wants it: parts of the way left, a second. 0 when it runs the other way
    func springVelocity(from progress: CGFloat, opens: Bool, velocity: CGFloat) -> CGFloat {
        let left = cardOffset(opens ? 1 : 0) - cardOffset(progress)
        guard abs(left) > 1, (velocity > 0) == (left > 0) else { return 0 }
        return min(velocity / left, 30)
    }
}
