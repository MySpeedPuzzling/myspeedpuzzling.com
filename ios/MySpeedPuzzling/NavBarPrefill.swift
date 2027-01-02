import HotwireNative
import UIKit

/// A new screen's top bar starts with its tab's last known buttons (Jan's F3, 2026-12-05: "such blinking feels like a
/// quirky bug"; the iOS twin of Android's NavBarPrefill.kt, native-chrome.md "Top bar"). The page's `button` component
/// fills a view controller's bar only once the page has loaded and sent `connect`, so Search / Messages / Bell / ☰ and
/// their badges vanished on every push and popped in seconds later.
///
/// - `remember`: the buttons a full-screen page of a tab sent last (NavButtonComponent.show), per tab stack;
/// - `prefill`: a new screen of that stack (MspWebViewController.viewWillAppear, before the push animates) gets them -
///   the logo only on a tab's first screen, never the avatar / search layouts of older pages, never on a sheet;
/// - the page's `connect` adopts the pre-filled items when its buttons are the same (`sameBar`: counts aside - the
///   badges redraw from NavBadgeStore), else replaces them; a tap made before `connect` is replayed then, either way, when
///   the page has that button (a `tab` button - the logo - works at once, natively);
/// - an error screen, or a page that sends no `connect` within 1.5 s of its render, drops them; a sign-in/out forgets
///   every stack's list (Sign in vs Messages and Bell).
///
/// The same `sameBar` keeps a screen's items when its page connects again (Back: the restore visit re-sends `connect`),
/// so going back never rebuilds the bar either. Not a bridge component: nothing here goes into the user agent.
@MainActor
enum NavBarPrefill {
    /// A page that sends no `connect` this long after its render keeps no pre-filled buttons it cannot answer
    static let noConnectDelay: TimeInterval = 1.5

    private static let lastByStack = NSMapTable<UINavigationController, Remembered>.weakToStrongObjects()

    private final class Remembered {
        let data: NavButtonComponent.ConnectData
        init(_ data: NavButtonComponent.ConnectData) { self.data = data }
    }

    /// Only pages of a tab's own stack: a sheet's empty list (no actions) would otherwise wipe the tab's buttons
    static func remember(_ data: NavButtonComponent.ConnectData, from viewController: UIViewController) {
        guard let stack = viewController.navigationController, !isPresented(viewController) else { return }
        lastByStack.setObject(Remembered(data), forKey: stack)
    }

    /// Signed in / out or another account: the bar differs
    static func forget() {
        lastByStack.removeAllObjects()
    }

    /// The items a new screen shows before its page connects, nil = none (MspWebViewController keeps them)
    static func prefill(_ viewController: UIViewController) -> NavBarItems? {
        // A screen whose page connected before it first appeared (a tab loaded in the background - TabPreload) has
        // its own items already
        let item = viewController.navigationItem
        guard (item.leftBarButtonItems ?? []).isEmpty, (item.rightBarButtonItems ?? []).isEmpty, item.titleView == nil, !BarMiddlePlace.isAside(on: item),
              let stack = viewController.navigationController, !isPresented(viewController),
              let last = lastByStack.object(forKey: stack)?.data else { return nil }
        let atTabRoot = stack.viewControllers.first === viewController
        guard let plan = plan(last: last, atTabRoot: atTabRoot, inAdd: SideMenu.shared?.isAdd(stack) == true) else { return nil }

        let items = NavBarItems(data: plan, title: nil)
        items.onTap = { [weak items, weak viewController] button in
            if button.opensSideMenu {
                SideMenu.shared?.open()
            } else if let tab = button.tab, let viewController {
                NavBarItems.switchTab(tab, from: viewController)
            } else {
                // Replayed by the component once the page connects
                items?.waitingTap = NavButtonComponent.WaitingTap(id: button.id, at: Date(), stack: viewController?.navigationController)
            }
        }
        items.install(on: viewController.navigationItem)
        BarMiddlePlace.settle(on: viewController)
        return items
    }

    /// Pure (NavBarPrefillTests): what a new screen pre-fills from the last full-screen page of its stack - nil for the
    /// older layouts (the avatar, the search field), the logo only on a tab's first screen, nothing when nothing is left
    static func plan(last: NavButtonComponent.ConnectData, atTabRoot: Bool, inAdd: Bool = false) -> NavButtonComponent.ConnectData? {
        guard last.layout == "no-title" else { return nil }
        if last.buttons.contains(where: { $0.side == "center" || $0.style == "avatar" }) { return nil }
        let buttons = visibleButtons(last.buttons, atTabRoot: atTabRoot, inAdd: inAdd)
        guard !buttons.isEmpty else { return nil }
        return NavButtonComponent.ConnectData(layout: last.layout, title: nil, searchPlaceholder: nil, buttons: buttons)
    }

    /// Pure: the buttons a screen shows - the logo only on a tab's first screen (a pushed one keeps Back; a tab-root page
    /// can be pushed: the Puzzles list from Home, the Search quick action), and the same for the ☰ of the menu under the card,
    /// which the Add tab never shows
    static func visibleButtons(_ buttons: [NavButtonComponent.Button], atTabRoot: Bool, inAdd: Bool = false) -> [NavButtonComponent.Button] {
        buttons.filter { button in
            if button.opensSideMenu { return atTabRoot && !inAdd }
            return button.side != "left" || button.style != "logo" || atTabRoot
        }
    }

    /// Pure (NavBarPrefillTests): the bar shown already draws what the page sends - same layout, same buttons in the
    /// same order (id, title, side, style, icon, picture, tab, badge or not, spoken label). Counts and the page title do
    /// not count: the badges redraw in place, the title is only VoiceOver's
    static func sameBar(shown: NavButtonComponent.ConnectData, incoming: NavButtonComponent.ConnectData, atTabRoot: Bool, inAdd: Bool = false) -> Bool {
        guard (shown.layout ?? "standard") == (incoming.layout ?? "standard") else { return false }
        let left = visibleButtons(shown.buttons, atTabRoot: atTabRoot, inAdd: inAdd).map(Key.init)
        let right = visibleButtons(incoming.buttons, atTabRoot: atTabRoot, inAdd: inAdd).map(Key.init)
        guard left == right else { return false }
        if incoming.buttons.contains(where: { $0.side == "center" }) {
            return shown.searchPlaceholder == incoming.searchPlaceholder
        }
        return true
    }

    private struct Key: Equatable {
        let id, title, side: String
        let style, iosImage, imageUrl, initials, tab, badgeLabel: String?
        let badged: Bool

        init(_ button: NavButtonComponent.Button) {
            id = button.id
            title = button.title
            side = button.side
            style = button.style
            iosImage = button.iosImage
            imageUrl = button.imageUrl
            initials = button.initials
            tab = button.tab
            badgeLabel = button.badgeLabel
            badged = button.badge != nil
        }
    }

    /// A sheet (the menu, the sign-in funnel) or anything presented: its own close, no actions
    private static func isPresented(_ viewController: UIViewController) -> Bool {
        viewController.presentingViewController != nil || viewController.navigationController?.presentingViewController != nil
    }
}

/// The bar items of one page's `connect`, put into a view controller's navigation item: built by NavButtonComponent,
/// or ahead of the page by NavBarPrefill and adopted by the component. A tap goes to `onTap`, which the owner sets.
@MainActor
final class NavBarItems {
    private(set) var data: NavButtonComponent.ConnectData
    private(set) var left: [UIBarButtonItem] = []
    private(set) var right: [UIBarButtonItem] = []
    private(set) var titleView: UIView?
    /// The buttons that carry a badge, by id
    private var badged: [String: (item: UIBarButtonItem, button: NavButtonComponent.Button)] = [:]

    var onTap: (NavButtonComponent.Button) -> Void = { _ in }
    /// A pre-filled button tapped before the page connected
    var waitingTap: NavButtonComponent.WaitingTap?

    /// `data.buttons` must already be the visible ones (NavBarPrefill.visibleButtons); `title` names the empty middle
    /// for VoiceOver (nil until the page connects)
    init(data: NavButtonComponent.ConnectData, title: String?) {
        self.data = data
        let layout = data.layout ?? "standard"

        var left = data.buttons.filter { $0.side == "left" }.map(barItem)

        // A large title on the left (the bar's own large titles do not show above a WebView laid out under the bar):
        // the page's title as the leading item, nothing in the middle
        if layout == "large-title" {
            let label = UILabel()
            label.text = title
            label.font = .systemFont(ofSize: 26, weight: .bold)
            label.textColor = .label
            label.accessibilityTraits = .header
            left.insert(UIBarButtonItem(customView: label), at: 0)
            titleView = UIView()
        }

        // No title text: an empty middle that still names the screen for VoiceOver
        if layout == "no-title" {
            titleView = BarMiddle(spoken: title)
        }

        // UIKit lays rightBarButtonItems out from the right edge: the page's last button sits at the far right
        right = Array(data.buttons.filter { $0.side == "right" }.map(barItem).reversed())
        self.left = left

        if let search = data.buttons.first(where: { $0.side == "center" }) {
            titleView = SearchFieldButton(placeholder: data.searchPlaceholder ?? search.title) { [weak self] in
                self?.onTap(search)
            }
        }
    }

    /// Puts the items in after the ones already there (the Back button and a sheet's close stay)
    func install(on item: UINavigationItem) {
        guard !left.isEmpty || !right.isEmpty || titleView != nil else { return }
        if let titleView {
            item.titleView = titleView
            (titleView as? BarMiddle)?.show(PageName.of(item), animated: false)
        }
        guard !left.isEmpty || !right.isEmpty else { return }
        item.leftItemsSupplementBackButton = true
        item.leftBarButtonItems = (item.leftBarButtonItems ?? []) + left
        item.rightBarButtonItems = (item.rightBarButtonItems ?? []) + right
    }

    /// Takes out only what these items put in
    func remove(from item: UINavigationItem) {
        let mine = left + right
        item.leftBarButtonItems = (item.leftBarButtonItems ?? []).filter { !mine.contains($0) }
        item.rightBarButtonItems = (item.rightBarButtonItems ?? []).filter { !mine.contains($0) }
        BarMiddlePlace.forget(titleView, on: item)
        if let titleView, item.titleView === titleView {
            item.titleView = nil
        }
    }

    /// The page connected with the same bar: keep every item, take its data (spoken labels, the title for VoiceOver)
    func adopt(_ incoming: NavButtonComponent.ConnectData, visible: [NavButtonComponent.Button], title: String?) {
        data = NavButtonComponent.ConnectData(layout: incoming.layout, title: incoming.title, searchPlaceholder: incoming.searchPlaceholder, buttons: visible)
        for button in visible where badged[button.id] != nil {
            badged[button.id]?.button = button
        }
        if let label = (left.first?.customView as? UILabel), (data.layout ?? "standard") == "large-title" {
            label.text = title
        } else if (data.layout ?? "standard") == "no-title" {
            titleView?.accessibilityLabel = title
        }
    }

    /// The counts in NavBadgeStore (another tab's page may have changed them)
    func showBadges() {
        for (id, entry) in badged {
            entry.item.showBadge(count: NavBadgeStore.shared.counts[id] ?? 0, title: entry.button.title, template: entry.button.badgeLabel,
                                 dot: NavBadgeStore.shared.dots[id] ?? false, dotLabel: entry.button.dotLabel)
        }
    }

    /// A button naming a tab switches to it natively (the logo → Home); the logo on Home's own first screen scrolls it
    /// back to the top (R1-14)
    static func switchTab(_ tab: String, from viewController: UIViewController) {
        guard let controller = viewController.tabBarController as? HotwireTabBarController else { return }
        let active = controller.activeNavigator
        if HotwireTab.all.first(where: { controller.navigator(for: $0) === active })?.url.lastPathComponent == tab,
           active.rootViewController.viewControllers.count == 1 {
            controller.scrollToTopIfAtRoot(active)
            return
        }
        controller.selectTab(named: tab)
    }

    private func barItem(_ button: NavButtonComponent.Button) -> UIBarButtonItem {
        if button.style == "logo", let logo = UIImage(named: "BarLogo") {
            let logoButton = UIButton(type: .custom)
            logoButton.setImage(logo.withRenderingMode(.alwaysOriginal), for: .normal)
            logoButton.translatesAutoresizingMaskIntoConstraints = false
            logoButton.widthAnchor.constraint(equalToConstant: 32).isActive = true
            logoButton.heightAnchor.constraint(equalToConstant: 28).isActive = true
            logoButton.accessibilityLabel = button.title
            LargeContent.enable(on: logoButton, title: button.title, image: logo)
            logoButton.addAction(UIAction { [weak self] _ in self?.onTap(button) }, for: .touchUpInside)
            return UIBarButtonItem(customView: logoButton)
        }

        if button.style == "avatar", button.imageUrl != nil || button.initials != nil {
            let avatar = AvatarButton(imageURL: button.imageUrl, initials: button.initials ?? "?") { [weak self] in
                self?.onTap(button)
            }
            avatar.accessibilityLabel = button.title
            LargeContent.enable(on: avatar, title: button.title, image: nil)
            return UIBarButtonItem(customView: avatar)
        }

        let action = UIAction { [weak self] _ in
            self?.onTap(button)
        }

        let barItem: UIBarButtonItem
        if button.badge != nil, let name = button.iosImage, let image = UIImage(systemName: name) {
            barItem = .badgeable(image: image, title: button.title, action: action)
            badged[button.id] = (barItem, button)
            barItem.showBadge(count: NavBadgeStore.shared.counts[button.id] ?? 0, title: button.title, template: button.badgeLabel,
                              dot: NavBadgeStore.shared.dots[button.id] ?? false, dotLabel: button.dotLabel)
            return barItem
        } else if let name = button.iosImage, let image = UIImage(systemName: name) {
            barItem = UIBarButtonItem(image: image, primaryAction: action)
        } else {
            barItem = UIBarButtonItem(title: button.title, primaryAction: action)
        }
        barItem.accessibilityLabel = button.title

        return barItem
    }
}
