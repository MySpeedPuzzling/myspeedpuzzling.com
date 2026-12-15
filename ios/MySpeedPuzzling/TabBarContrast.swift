import UIKit

/// The glass tab bar made easier to see (Jan's pick 2026-12-15 "2A", asked for by a player - docs/features/mobile-apps/
/// native-chrome.md "Tab bar contrast"), iOS 26+:
/// - a white plate, 85 % opaque, behind the glass: over a busy picture the selected label had 3.1:1, now 4.9:1;
/// - a coral border around the selected tab: the system's grey marker alone has 1.2:1 against the bar, the border 5.4:1.
///
/// Our own views, because the Liquid Glass bar ignores `UITabBarAppearance`'s background, `selectionIndicatorTintColor`
/// and `selectionIndicatorImage` (seen on 26.1 and 27.2). They are placed by what the bar shows - its buttons
/// (`UIControl`) and the marker, the view that covers the selected button - never by a private class's name. A bar built
/// differently one day gets neither: the system's own look, nothing broken.
/// The classic bar (iOS 17-18) is solid and has no marker: unchanged.
@MainActor
final class TabBarContrast {
    static let plateOpacity: CGFloat = 0.85
    static let borderWidth: CGFloat = 2
    static let borderColor = TabBarStyle.selectedLabel
    /// The bar's glass reaches this far past its buttons on every side (measured on 26.1 and 27.2)
    static let platterMargin: CGFloat = 4

    /// Whether this iOS gets the border: the picture on Me then needs no coral ring of its own (ProfileTabAvatar)
    nonisolated static var isAvailable: Bool {
        if #available(iOS 26.0, *) { return true }
        return false
    }

    let plate = TabBarPlate()
    let border = TabMarkerBorder()

    /// Puts both where the bar is now; true once they are in place (the bar lays its buttons out after its controller)
    @discardableResult
    func update(_ tabBar: UITabBar, selectedIndex: Int) -> Bool {
        guard Self.isAvailable else { return true }
        let buttons = Self.buttons(in: tabBar)
        let frames = Self.tabFrames(buttons, in: tabBar)
        guard let platter = Self.platterFrame(buttons: frames, in: tabBar.bounds) else {
            plate.removeFromSuperview()
            border.removeFromSuperview()
            return false
        }
        // Behind the glass, never inside it: there the marker looks past the plate and turns black over dark content
        if plate.superview !== tabBar { tabBar.insertSubview(plate, at: 0) }
        plate.frame = platter
        // iOS 26 turns the bar's inside dark over dark content, whatever lies between: white labels on the white plate
        // (seen on 26.1, not on 27.2). The app is light only, so the buttons - and the marker below - stay light
        for button in buttons { button.overrideUserInterfaceStyle = .light }

        // Already on the marker: it moves with it
        if let marker = border.superview, marker.isDescendant(of: tabBar) { return true }
        guard frames.indices.contains(selectedIndex), let marker = Self.marker(in: tabBar, over: frames[selectedIndex]) else { return false }
        marker.overrideUserInterfaceStyle = .light
        border.frame = marker.bounds
        marker.addSubview(border)
        return true
    }

    /// The tab buttons. The glass bar holds every one twice (idle and selected look)
    static func buttons(in view: UIView) -> [UIControl] {
        view.subviews.flatMap { child in (child as? UIControl).map { [$0] } ?? buttons(in: child) }
    }

    /// The tabs' frames in the bar, left to right, each once
    static func tabFrames(_ buttons: [UIControl], in tabBar: UIView) -> [CGRect] {
        var frames: [CGRect] = []
        for button in buttons {
            let frame = button.convert(button.bounds, to: tabBar)
            if frame.width > 0, !frames.contains(where: { isSame($0, frame) }) { frames.append(frame) }
        }
        return frames.sorted { $0.midX < $1.midX }
    }

    /// The glass behind the buttons; nil when the buttons are not laid out or do not form one row inside the bar
    static func platterFrame(buttons: [CGRect], in bounds: CGRect) -> CGRect? {
        guard let first = buttons.first, buttons.count > 1,
              buttons.allSatisfy({ abs($0.midY - first.midY) < 1 }) else { return nil }
        let platter = buttons.reduce(first) { $0.union($1) }.insetBy(dx: -platterMargin, dy: -platterMargin)
        return bounds.insetBy(dx: -1, dy: -1).contains(platter) ? platter : nil
    }

    /// The system's marker: the outermost view that is no button and covers exactly the selected one
    static func marker(in tabBar: UIView, over button: CGRect) -> UIView? {
        func find(_ view: UIView) -> UIView? {
            for child in view.subviews where !(child is UIControl) && !(child is TabBarPlate) {
                if isSame(child.convert(child.bounds, to: tabBar), button) { return child }
                if let found = find(child) { return found }
            }
            return nil
        }
        return find(tabBar)
    }

    private static func isSame(_ a: CGRect, _ b: CGRect) -> Bool {
        abs(a.minX - b.minX) < 1 && abs(a.minY - b.minY) < 1 && abs(a.width - b.width) < 1 && abs(a.height - b.height) < 1
    }
}

/// A capsule that takes no touches and that VoiceOver skips
class TabBarCapsule: UIView {
    override init(frame: CGRect) {
        super.init(frame: frame)
        isUserInteractionEnabled = false
        isAccessibilityElement = false
    }

    @available(*, unavailable)
    required init?(coder: NSCoder) { fatalError("init(coder:) is not used") }

    override func layoutSubviews() {
        super.layoutSubviews()
        layer.cornerRadius = min(bounds.width, bounds.height) / 2
    }
}

/// The white plate behind the glass
final class TabBarPlate: TabBarCapsule {
    override init(frame: CGRect) {
        super.init(frame: frame)
        backgroundColor = UIColor.white.withAlphaComponent(TabBarContrast.plateOpacity)
    }
}

/// The border on the system's marker: a part of it, so it moves and grows with it
final class TabMarkerBorder: TabBarCapsule {
    override init(frame: CGRect) {
        super.init(frame: frame)
        autoresizingMask = [.flexibleWidth, .flexibleHeight]
        layer.borderWidth = TabBarContrast.borderWidth
        layer.borderColor = TabBarContrast.borderColor.cgColor
    }
}
