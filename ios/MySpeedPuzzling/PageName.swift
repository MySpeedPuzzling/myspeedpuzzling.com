import HotwireNative
import UIKit

/// Bridge component "page-name" (docs/features/mobile-apps/native-chrome.md "The page's name in the bar"): on an inner page the
/// bar shows the page's name once its heading has gone under the bar, and takes it away when the heading is back. The page
/// sends the whole state each time - `state` {name, gone} - after every load and at every change; it hears nothing back.
final class PageNameComponent: BridgeComponent {
    override class var name: String { "page-name" }

    override func onReceive(message: Message) {
        guard message.event == "state", let state: PageName.State = message.data() else { return }
        Task { @MainActor in
            guard let screen = self.delegate?.destination as? UIViewController else { return }
            PageName.show(PageName.text(state), of: message.metadata?.url, on: screen.navigationItem)
        }
    }
}

/// The name each screen's bar shows now. Kept beside the bar items, not in them: they may come after it, and a new name must
/// never make NavBarPrefill draw the buttons anew
@MainActor
enum PageName {
    struct State: Decodable {
        let name: String?
        let gone: Bool?
    }

    private final class Shown {
        let name: String?
        let page: String?
        init(name: String?, page: String?) { (self.name, self.page) = (name, page) }
    }

    private static let names = NSMapTable<UINavigationItem, Shown>.weakToStrongObjects()

    /// Pure: what the bar shows for a state, nil = the empty middle
    nonisolated static func text(_ state: State) -> String? {
        guard state.gone == true, let name = state.name?.trimmingCharacters(in: .whitespacesAndNewlines), !name.isEmpty else { return nil }
        return name
    }

    static func of(_ item: UINavigationItem) -> String? { names.object(forKey: item)?.name }

    /// `page`: the address of the page that says it
    static func show(_ name: String?, of page: String?, on item: UINavigationItem) {
        let before = of(item)
        names.setObject(Shown(name: name, page: page), forKey: item)
        guard before != name else { return }
        (item.titleView as? BarMiddle)?.show(name, animated: true)
    }

    /// A page is on the screen: the name of another one before it goes. A page without a name sends nothing at all; one that has
    /// one may have sent it before this
    static func rendered(_ page: URL?, on item: UINavigationItem) {
        guard let shown = names.object(forKey: item), shown.name != nil, !samePage(shown.page, page?.absoluteString) else { return }
        names.removeObject(forKey: item)
        (item.titleView as? BarMiddle)?.show(nil, animated: false)
    }

    /// Pure: the same page, whatever its anchor
    nonisolated static func samePage(_ one: String?, _ other: String?) -> Bool {
        guard let one, let other else { return false }
        return one.prefix { $0 != "#" } == other.prefix { $0 != "#" }
    }
}

/// The middle of the bar while an iPad's tabs stand at the top: it is theirs, and a name - even the empty one of BarMiddle, or the
/// title Hotwire sets after every load - gets a second row under them, 54 points of nothing on every page. So both step aside,
/// and come back when the tabs go to the bottom (docs/features/mobile-apps/ipad.md). An iPhone never gets here.
@MainActor
enum BarMiddlePlace {
    private static let aside = NSMapTable<UINavigationItem, BarMiddle>.weakToStrongObjects()

    /// Called whenever one of them was put in, and when the tabs moved
    static func settle(on screen: UIViewController) {
        settle(on: screen.navigationItem, tabsAtTop: screen.tabBarController.map { TabsPlace.isAtTop(in: $0) } ?? false)
    }

    static func settle(on item: UINavigationItem, tabsAtTop: Bool) {
        if tabsAtTop {
            if let middle = item.titleView as? BarMiddle {
                aside.setObject(middle, forKey: item)
                item.titleView = nil
            }
            // The menu of a long press on Back still names the page
            if let title = item.title {
                item.backButtonTitle = title
                item.title = nil
            }
        } else if let middle = aside.object(forKey: item) {
            aside.removeObject(forKey: item)
            item.title = item.backButtonTitle
            item.backButtonTitle = nil
            item.titleView = middle
            middle.show(PageName.of(item), animated: false)
        }
    }

    static func isAside(on item: UINavigationItem) -> Bool { aside.object(forKey: item) != nil }

    /// Its owner takes it out (NavBarItems)
    static func forget(_ middle: UIView?, on item: UINavigationItem) {
        if let middle, aside.object(forKey: item) === middle { aside.removeObject(forKey: item) }
    }
}

/// The middle of our top bar: empty, naming the screen for VoiceOver, with the page's name in it while its heading is out of
/// sight. The label itself is not read out: the page and the middle say it already
final class BarMiddle: UIView {
    private let label = UILabel()

    init(spoken: String?) {
        super.init(frame: CGRect(x: 0, y: 0, width: 1, height: 1))
        isAccessibilityElement = true
        accessibilityLabel = spoken
        accessibilityTraits = .header
        label.font = .systemFont(ofSize: 17, weight: .semibold)
        label.textColor = .label
        label.textAlignment = .center
        label.lineBreakMode = .byTruncatingTail
        label.alpha = 0
        label.translatesAutoresizingMaskIntoConstraints = false
        addSubview(label)
        NSLayoutConstraint.activate([
            label.leadingAnchor.constraint(equalTo: leadingAnchor),
            label.trailingAnchor.constraint(equalTo: trailingAnchor),
            label.centerYAnchor.constraint(equalTo: centerYAnchor),
        ])
        setContentCompressionResistancePriority(.defaultLow, for: .horizontal)
    }

    @available(*, unavailable)
    required init?(coder: NSCoder) { fatalError("made in code") }

    var shownName: String? { label.alpha > 0 ? label.text : nil }

    /// As wide as the name; the bar gives it less when the buttons need the room
    override var intrinsicContentSize: CGSize {
        let size = label.intrinsicContentSize
        return CGSize(width: max(size.width, 1), height: max(size.height, 22))
    }

    func show(_ name: String?, animated: Bool) {
        if let name, name != label.text {
            label.text = name
            invalidateIntrinsicContentSize()
        }
        let change = { self.label.alpha = name == nil ? 0 : 1 }
        guard animated, window != nil, !UIAccessibility.isReduceMotionEnabled else { return change() }
        UIView.animate(withDuration: 0.18, delay: 0, options: [.beginFromCurrentState, .allowUserInteraction], animations: change)
    }
}
