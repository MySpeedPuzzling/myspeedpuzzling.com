import HotwireNative
import UIKit

/// Unread count badges on the top bar's Messages and Notifications (docs/features/mobile-apps/native-chrome.md "Top bar",
/// Jan 2026-12-03: a new message showed no mark). Advertising this name makes the server send those buttons with plain
/// icons, a `badge` count and a `badgeLabel` (`%count%` filled in here); NavButtonComponent draws them and takes live
/// updates as `badges` (a new or read message by Mercure, the foreground refresh). Handles no message itself.
final class NavBadgesCapability: BridgeComponent {
    override class var name: String { "nav-badges" }

    override func onReceive(message: Message) {}
}

/// The badge text and label rules. Pure, unit-tested (NavBadgesTests).
enum NavBadge {
    /// Brand coral #FE696A (Jan 2026-12-03, chosen over the darker #C22B2F): white on it is 2.8:1, below AA for small
    /// text - so the number is bold, and VoiceOver reads the count from the label anyway
    static let background = Palette.badge
    static let foreground = Palette.onCoral
    static let font = UIFont.systemFont(ofSize: 12, weight: .bold)

    /// 0 (or less) = no badge, 1-9 as they are, then "9+"
    static func text(_ count: Int) -> String? {
#if MSP_STORE_SHOTS
        if StoreShots.isOn { return nil }
#endif
        if count <= 0 { return nil }
        return count > 9 ? "9+" : String(count)
    }

    /// What VoiceOver says: the page's label ("Messages, unread: %count%") with the badge text, else the dot's label
    /// ("Notifications, new finishes") with a dot, else the title
    static func accessibilityLabel(title: String, template: String?, count: Int, dot: Bool = false, dotLabel: String? = nil) -> String {
        if let text = text(count) {
            guard let template, template.contains("%count%") else { return title }
            return template.replacingOccurrences(of: "%count%", with: text)
        }
        if dot, let dotLabel, !dotLabel.isEmpty {
            return dotLabel
        }
        return title
    }

    /// What the button shows: the number wins; a dot only while there is no number
    enum Mark: Equatable {
        case none
        case dot
        case number(String)

        static func of(count: Int, dot: Bool) -> Mark {
            if let text = NavBadge.text(count) { return .number(text) }
            return dot ? .dot : .none
        }
    }
}

/// The counts the pages last reported, shared by every tab's bar: a message read on one tab clears the badge on the
/// others without a reload. Changes post `didChange`; NavButtonComponent redraws its badged buttons.
@MainActor
final class NavBadgeStore {
    static let shared = NavBadgeStore()
    static let didChange = Notification.Name("MspNavBadgesDidChange")

    private(set) var counts: [String: Int] = [:]
    /// The buttons whose dot is on (Notifications: new finishes only); a report without one keeps it
    private(set) var dots: [String: Bool] = [:]

    func update(_ new: [String: Int], dots newDots: [String: Bool] = [:]) {
        var changed = false
        for (id, count) in new where counts[id] != count {
            counts[id] = count
            changed = true
        }
        for (id, dot) in newDots where (dots[id] ?? false) != dot {
            dots[id] = dot
            changed = true
        }
        if changed {
            NotificationCenter.default.post(name: Self.didChange, object: self)
        }
        IconNumber.show()
    }
}

extension UIBarButtonItem {
    /// A bar button that can carry a badge: the system's own badge from iOS 26 (Liquid Glass draws it), before that a
    /// custom view with the glyph and a small coral capsule (BadgedBarButton)
    @MainActor static func badgeable(image: UIImage, title: String, action: UIAction) -> UIBarButtonItem {
        if #available(iOS 26.0, *) {
            let item = UIBarButtonItem(image: image, primaryAction: action)
            item.accessibilityLabel = title
            return item
        }
        let button = BadgedBarButton(image: image, action: action)
        button.accessibilityLabel = title
        LargeContent.enable(on: button, title: title, image: image)
        let item = UIBarButtonItem(customView: button)
        item.accessibilityLabel = title
        return item
    }

    @MainActor func showBadge(count: Int, title: String, template: String?, dot: Bool = false, dotLabel: String? = nil) {
        let label = NavBadge.accessibilityLabel(title: title, template: template, count: count, dot: dot, dotLabel: dotLabel)
        accessibilityLabel = label
        let mark = NavBadge.Mark.of(count: count, dot: dot)

        if #available(iOS 26.0, *), customView == nil {
            switch mark {
            case .number(let text):
                var badge = UIBarButtonItem.Badge.string(text)
                badge.backgroundColor = NavBadge.background
                badge.foregroundColor = NavBadge.foreground
                badge.font = NavBadge.font
                self.badge = badge
            case .dot:
                var badge = UIBarButtonItem.Badge.indicator()
                badge.backgroundColor = NavBadge.background
                self.badge = badge
            case .none:
                self.badge = nil
            }
            return
        }

        if let button = customView as? BadgedBarButton {
            button.accessibilityLabel = label
            button.setMark(mark)
        }
    }
}

/// iOS 17-18 (no UIBarButtonItem.badge): the glyph tinted like the other bar buttons, the count in a coral capsule over
/// its top-right corner
final class BadgedBarButton: UIButton {
    private let badgeLabel = PaddedLabel()
    private let dotView = UIView()

    init(image: UIImage, action: UIAction) {
        super.init(frame: CGRect(x: 0, y: 0, width: 36, height: 36))
        setImage(image.withRenderingMode(.alwaysTemplate), for: .normal)
        addAction(action, for: .touchUpInside)
        translatesAutoresizingMaskIntoConstraints = false
        widthAnchor.constraint(equalToConstant: 36).isActive = true
        heightAnchor.constraint(equalToConstant: 36).isActive = true

        badgeLabel.font = NavBadge.font
        badgeLabel.textColor = NavBadge.foreground
        badgeLabel.backgroundColor = NavBadge.background
        badgeLabel.textAlignment = .center
        badgeLabel.layer.cornerRadius = 8
        badgeLabel.clipsToBounds = true
        badgeLabel.isHidden = true
        badgeLabel.isAccessibilityElement = false
        badgeLabel.translatesAutoresizingMaskIntoConstraints = false
        addSubview(badgeLabel)
        NSLayoutConstraint.activate([
            badgeLabel.heightAnchor.constraint(equalToConstant: 16),
            badgeLabel.widthAnchor.constraint(greaterThanOrEqualToConstant: 16),
            badgeLabel.centerXAnchor.constraint(equalTo: centerXAnchor, constant: 10),
            badgeLabel.centerYAnchor.constraint(equalTo: centerYAnchor, constant: -9),
        ])

        dotView.backgroundColor = NavBadge.background
        dotView.layer.cornerRadius = 5
        dotView.isHidden = true
        dotView.isAccessibilityElement = false
        dotView.translatesAutoresizingMaskIntoConstraints = false
        addSubview(dotView)
        NSLayoutConstraint.activate([
            dotView.widthAnchor.constraint(equalToConstant: 10),
            dotView.heightAnchor.constraint(equalToConstant: 10),
            dotView.centerXAnchor.constraint(equalTo: centerXAnchor, constant: 9),
            dotView.centerYAnchor.constraint(equalTo: centerYAnchor, constant: -9),
        ])
    }

    @available(*, unavailable)
    required init?(coder: NSCoder) {
        fatalError("init(coder:) has not been implemented")
    }

    /// A number in the capsule, or the capsule's own small circle (10 pt) without one
    func setMark(_ mark: NavBadge.Mark) {
        switch mark {
        case .number(let text):
            badgeLabel.text = text
            badgeLabel.isHidden = false
            dotView.isHidden = true
        case .dot:
            badgeLabel.isHidden = true
            dotView.isHidden = false
        case .none:
            badgeLabel.isHidden = true
            dotView.isHidden = true
        }
    }

    var showsDot: Bool { !dotView.isHidden }
    var shownNumber: String? { badgeLabel.isHidden ? nil : badgeLabel.text }

    final class PaddedLabel: UILabel {
        override var intrinsicContentSize: CGSize {
            let size = super.intrinsicContentSize
            return CGSize(width: size.width + 8, height: size.height)
        }
    }
}
