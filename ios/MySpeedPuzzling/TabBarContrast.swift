import UIKit

/// What the glass tab bar wears (Jan's pick 2026-12-27, "b" - docs/features/mobile-apps/native-chrome.md "Tab bar look").
/// Everybody gets the soft one; who asked the phone for more contrast or less transparency keeps the strong one.
struct TabBarLook: Equatable {
    /// How much white lies behind the glass: 1 would be no glass at all
    let plateOpacity: CGFloat
    /// The selected tab's marker; nil = the system's grey
    let markerFill: UIColor?
    let lineColor: UIColor
    let lineWidth: CGFloat

    /// Coral instead of grey and more glass. 65 % is the least that keeps the idle icons at 3:1 over a black page on
    /// iOS 26.1 (60 % gives 2.9:1). The line keeps the marker's shape where a warm picture shines through the bar
    static let soft = TabBarLook(
        plateOpacity: 0.65,
        markerFill: Palette.tabMarker,
        lineColor: Palette.tabMarkerLine,
        lineWidth: 1
    )

    /// Jan's pick of 2026-12-15 ("2A"), asked for by a player with impaired sight: a border with 5.4:1 against the bar
    static let strong = TabBarLook(plateOpacity: 0.85, markerFill: nil, lineColor: TabBarStyle.selectedLabel, lineWidth: 2)

    /// Pure (TabBarTests)
    static func wanted(increaseContrast: Bool, reduceTransparency: Bool) -> TabBarLook {
        increaseContrast || reduceTransparency ? strong : soft
    }

    /// The dark plate needs more: at 65 % the pale idle icons fall under 3:1 over a white picture (computed, to be measured)
    func opacity(dark: Bool) -> CGFloat { dark ? max(plateOpacity, 0.75) : plateOpacity }

    @MainActor static var current: TabBarLook {
        wanted(increaseContrast: UIAccessibility.isDarkerSystemColorsEnabled, reduceTransparency: UIAccessibility.isReduceTransparencyEnabled)
    }
}

/// Puts a `TabBarLook` on the system's glass tab bar, iOS 26+: a white plate behind the glass, a colour in the selected
/// tab's marker and a line around it.
///
/// Our own views, because the Liquid Glass bar ignores `UITabBarAppearance`'s background, `selectionIndicatorTintColor`
/// and `selectionIndicatorImage` (seen on 26.1 and 27.2). They are placed by what the bar shows - its buttons
/// (`UIControl`) and the marker, the view that covers the selected button - never by a private class's name. A bar built
/// differently one day gets neither: the system's own look, nothing broken.
/// The classic bar (iOS 17-18) is solid and has no marker: unchanged.
/// It needs a `UITabBar` and nothing of the controller around it, so the bar can move into another container.
@MainActor
final class TabBarContrast: NSObject {
    /// The bar's glass reaches this far past its buttons on every side (measured on 26.1 and 27.2)
    static let platterMargin: CGFloat = 4

    nonisolated static var isAvailable: Bool {
        if #available(iOS 26.0, *) { return true }
        return false
    }

    let plate = TabBarPlate()
    let border = TabMarkerBorder()
    let fill = TabMarkerFill()

    override init() {
        super.init()
        wear(.current)
        NotificationCenter.default.addObserver(self, selector: #selector(lookChanged), name: Appearance.barsDidChange, object: nil)
        // Switched in Settings or the Control Centre while the app runs: the bar follows at once
        for change in [UIAccessibility.darkerSystemColorsStatusDidChangeNotification, UIAccessibility.reduceTransparencyStatusDidChangeNotification] {
            NotificationCenter.default.addObserver(self, selector: #selector(accessibilityChanged), name: change, object: nil)
        }
    }

    @objc private func accessibilityChanged() {
        wear(.current)
    }

    /// The window's look changed: a line's colour and what is held against the system's own guess do not follow by themselves
    @objc private func lookChanged() {
        wear(.current)
        guard let tabBar = plate.superview as? UITabBar else { return }
        for button in Self.buttons(in: tabBar) { button.overrideUserInterfaceStyle = Self.style(in: tabBar) }
        border.superview?.overrideUserInterfaceStyle = Self.style(in: tabBar)
    }

    private static func style(in view: UIView) -> UIUserInterfaceStyle {
        Environment.darkLookEnabled && view.window?.overrideUserInterfaceStyle == .dark ? .dark : .light
    }

    func wear(_ look: TabBarLook) {
        plate.backgroundColor = UIColor { traits in
            Palette.tabPlate.resolvedColor(with: traits).withAlphaComponent(look.opacity(dark: traits.userInterfaceStyle == .dark))
        }
        fill.backgroundColor = look.markerFill
        border.layer.borderWidth = look.lineWidth
        let traits = UITraitCollection(userInterfaceStyle: (plate.superview as? UITabBar).map(Self.style) ?? .light)
        border.layer.borderColor = look.lineColor.resolvedColor(with: traits).cgColor
    }

    /// Puts all three where the bar is now; true once they are in place (the bar lays its buttons out after its controller)
    @discardableResult
    func update(_ tabBar: UITabBar, selectedIndex: Int) -> Bool {
        guard Self.isAvailable else { return true }
        let buttons = Self.buttons(in: tabBar)
        let frames = Self.tabFrames(buttons, in: tabBar)
        guard let platter = Self.platterFrame(buttons: frames, in: tabBar.bounds) else {
            plate.removeFromSuperview()
            border.removeFromSuperview()
            fill.removeFromSuperview()
            return false
        }
        // Behind the glass, never inside it: there the marker looks past the plate and turns black over dark content
        if plate.superview !== tabBar { tabBar.insertSubview(plate, at: 0) }
        plate.frame = platter
        // iOS 26 turns the bar's inside dark over dark content, whatever lies between: white labels on the white plate
        // (seen on 26.1, not on 27.2). So the buttons - and the marker below - are held in the look of the page in front
        let style = Self.style(in: tabBar)
        for button in buttons { button.overrideUserInterfaceStyle = style }

        // Already on the marker: they move with it
        if border.isDescendant(of: tabBar), fill.isDescendant(of: tabBar) { return true }
        guard frames.indices.contains(selectedIndex), let marker = Self.marker(in: tabBar, over: frames[selectedIndex]) else { return false }
        marker.overrideUserInterfaceStyle = style
        if border.superview !== marker {
            border.frame = marker.bounds
            marker.addSubview(border)
        }
        guard let glass = Self.glass(in: marker) else { return false }
        fill.frame = glass.bounds
        glass.insertSubview(fill, at: 0)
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
            for child in view.subviews where !(child is UIControl) && !(child is TabBarCapsule) {
                if isSame(child.convert(child.bounds, to: tabBar), button) { return child }
                if let found = find(child) { return found }
            }
            return nil
        }
        return find(tabBar)
    }

    /// The marker's glass, which shows the selected icon and label: the last view with content of its own inside the
    /// marker's own view. The colour lies in it, under them - above the system's grey, which iOS 27.2 puts back on top
    /// of anything beside the glass after every tap (filmed)
    static func glass(in marker: UIView) -> UIView? {
        marker.subviews.first { !($0 is TabBarCapsule) }?.subviews.last { !$0.subviews.isEmpty }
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
        autoresizingMask = [.flexibleWidth, .flexibleHeight]
    }

    @available(*, unavailable)
    required init?(coder: NSCoder) { fatalError("init(coder:) is not used") }

    override func layoutSubviews() {
        super.layoutSubviews()
        layer.cornerRadius = min(bounds.width, bounds.height) / 2
    }
}

/// The white plate behind the glass
final class TabBarPlate: TabBarCapsule {}

/// The line on the system's marker: a part of it, so it fades, travels and grows with it
final class TabMarkerBorder: TabBarCapsule {}

/// The marker's colour, inside its glass
final class TabMarkerFill: TabBarCapsule {}
