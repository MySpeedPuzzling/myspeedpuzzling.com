import UIKit
import XCTest
@testable import MySpeedPuzzling

/// The top bar's buttons on a push and on Back (NavBarPrefill.swift, Jan's F3 2026-12-05: Search / Messages / Bell / ☰
/// vanished on every push and blinked on Back) and its one surface in every state (TopBar.swift TopBarAppearance, F3's
/// grey band and F4's glass strip on sheets). docs/features/mobile-apps/native-chrome.md "Top bar".
@MainActor
final class NavBarPrefillTests: XCTestCase {
    override func tearDown() {
        NavBarPrefill.forget()
        super.tearDown()
    }

    // MARK: - What a new screen pre-fills

    func testAPushedScreenGetsTheActionsWithoutTheLogo() throws {
        let plan = try XCTUnwrap(NavBarPrefill.plan(last: signedInRoot(), atTabRoot: false))
        XCTAssertEqual(plan.buttons.map(\.id), ["search", "messages", "notifications", "menu"])
        XCTAssertEqual(plan.layout, "no-title")
        XCTAssertNil(plan.title, "the previous page's title is not this screen's")
    }

    func testATabsFirstScreenGetsTheLogoToo() throws {
        let plan = try XCTUnwrap(NavBarPrefill.plan(last: signedInRoot(), atTabRoot: true))
        XCTAssertEqual(plan.buttons.map(\.id), ["home", "search", "messages", "notifications", "menu"])
    }

    func testOlderLayoutsAndEmptyBarsArePrefilledWithNothing() {
        XCTAssertNil(NavBarPrefill.plan(last: data(layout: "standard", [avatar(), icon("search")]), atTabRoot: true), "the avatar layout")
        XCTAssertNil(NavBarPrefill.plan(last: data(layout: "search", [button("search", side: "center")]), atTabRoot: true), "the search field")
        XCTAssertNil(NavBarPrefill.plan(last: data([]), atTabRoot: false), "a page without buttons")
        XCTAssertNil(NavBarPrefill.plan(last: data([logo()]), atTabRoot: false), "only the logo, on a pushed screen")
    }

    // MARK: - When the page's own `connect` keeps the bar

    func testTheSameButtonsWithOtherCountsAndTitleKeepTheBar() {
        let shown = signedInRoot(messages: 1, notifications: 0, title: "Puzzles")
        let incoming = signedInRoot(messages: 3, notifications: 12, title: "London Postcard")
        XCTAssertTrue(NavBarPrefill.sameBar(shown: shown, incoming: incoming, atTabRoot: false))
    }

    func testAPushedScreenIgnoresTheLogoOfATabRootPage() throws {
        // The Puzzles list pushed from Home: the page sends the logo, the screen shows Back
        let prefilled = try XCTUnwrap(NavBarPrefill.plan(last: signedInRoot(), atTabRoot: false))
        XCTAssertTrue(NavBarPrefill.sameBar(shown: prefilled, incoming: signedInRoot(), atTabRoot: false))
        XCTAssertFalse(NavBarPrefill.sameBar(shown: prefilled, incoming: signedInRoot(), atTabRoot: true), "a tab's first screen adds it")
    }

    func testOtherButtonsReplaceTheBar() {
        let guest = data([logo(), icon("search"), button("account", title: "Sign in", style: "text"), icon("menu")])
        XCTAssertFalse(NavBarPrefill.sameBar(shown: signedInRoot(), incoming: guest, atTabRoot: true), "signed in vs guest")
        XCTAssertFalse(NavBarPrefill.sameBar(shown: signedInRoot(), incoming: data([]), atTabRoot: false), "a page without buttons")
        XCTAssertFalse(NavBarPrefill.sameBar(shown: signedInRoot(), incoming: data(layout: "standard", signedInRoot().buttons), atTabRoot: false), "another layout")

        var reordered = signedInRoot().buttons
        reordered.swapAt(1, 2)
        XCTAssertFalse(NavBarPrefill.sameBar(shown: signedInRoot(), incoming: data(reordered), atTabRoot: true), "another order")

        // An older shell's unread icon vs a count badge
        let unreadIcon = data([logo(), icon("search"), icon("messages", image: "bubble.left.and.bubble.right.fill"), icon("notifications"), icon("menu")])
        XCTAssertFalse(NavBarPrefill.sameBar(shown: signedInRoot(), incoming: unreadIcon, atTabRoot: true))
    }

    // MARK: - On real view controllers

    func testAPushedScreenStartsWithItsTabsButtonsAndBadges() throws {
        let root = UIViewController()
        let stack = UINavigationController(rootViewController: root)
        NavBadgeStore.shared.update(["messages": 2])
        NavBarPrefill.remember(signedInRoot(messages: 2), from: root)

        let pushed = UIViewController()
        stack.pushViewController(pushed, animated: false)
        let items = try XCTUnwrap(NavBarPrefill.prefill(pushed))

        XCTAssertEqual(pushed.navigationItem.rightBarButtonItems?.count, 4, "Search, Messages, Bell, ☰")
        XCTAssertTrue((pushed.navigationItem.leftBarButtonItems ?? []).isEmpty, "Back, no logo")
        XCTAssertTrue(pushed.navigationItem.leftItemsSupplementBackButton)
        XCTAssertNotNil(pushed.navigationItem.titleView, "the empty middle: no title text")
        let messages = try XCTUnwrap(pushed.navigationItem.rightBarButtonItems?.first { $0.accessibilityLabel?.hasPrefix("Messages") == true })
        XCTAssertEqual(messages.accessibilityLabel, "Messages, unread: 2", "the count known now")

        // The page connects with the same bar: every item stays, nothing is redrawn
        let before = pushed.navigationItem.rightBarButtonItems ?? []
        items.adopt(signedInRoot(messages: 5), visible: NavBarPrefill.visibleButtons(signedInRoot().buttons, atTabRoot: false), title: "Puzzle 1")
        XCTAssertTrue(zip(before, pushed.navigationItem.rightBarButtonItems ?? []).allSatisfy { $0 === $1 })
        XCTAssertEqual(pushed.navigationItem.titleView?.accessibilityLabel, "Puzzle 1")

        // A page that never connects (or fails) keeps nothing it cannot answer
        items.remove(from: pushed.navigationItem)
        XCTAssertTrue((pushed.navigationItem.rightBarButtonItems ?? []).isEmpty)
        XCTAssertNil(pushed.navigationItem.titleView)
    }

    func testATapBeforeThePageConnectsWaitsForIt() throws {
        let root = UIViewController()
        let stack = UINavigationController(rootViewController: root)
        NavBarPrefill.remember(signedInRoot(), from: root)
        let pushed = UIViewController()
        stack.pushViewController(pushed, animated: false)
        let items = try XCTUnwrap(NavBarPrefill.prefill(pushed))

        let search = try XCTUnwrap(pushed.navigationItem.rightBarButtonItems?.last)
        search.primaryAction?.performWithSender(nil, target: nil)
        XCTAssertEqual(items.waitingTap?.id, "search")
    }

    /// Tapped while iOS had ended the page: opened with the next page, unless the player gave up or went elsewhere
    func testATapOnAnEndedPageIsMadeWhenThePageIsBack() {
        let now = Date()
        let tap = NavButtonComponent.WaitingTap(id: "menu", at: now)
        let buttons = [icon("search"), icon("menu")]
        XCTAssertTrue(tap.replays(now: now.addingTimeInterval(8), inFront: true, buttons: buttons))
        XCTAssertFalse(tap.replays(now: now.addingTimeInterval(31), inFront: true, buttons: buttons))
        XCTAssertFalse(tap.replays(now: now.addingTimeInterval(8), inFront: false, buttons: buttons))
        XCTAssertFalse(tap.replays(now: now.addingTimeInterval(8), inFront: true, buttons: [icon("search")]))
    }

    /// The page that should make a kept tap was replaced by the one its address redirects to
    func testAKeptTapIsPassedOnOnlyWithinItsStackAndAtOnce() {
        let now = Date()
        let stack = UINavigationController()
        let passed = NavButtonComponent.PassedOnTap(tap: .init(id: "menu", at: now, stack: stack), at: now)
        XCTAssertTrue(passed.takes(stack, now: now.addingTimeInterval(1)))
        XCTAssertFalse(passed.takes(stack, now: now.addingTimeInterval(4)))
        XCTAssertFalse(passed.takes(UINavigationController(), now: now))
        XCTAssertFalse(passed.takes(nil, now: now))
    }

    func testSheetsScreensWithItemsAndOtherAccountsAreNotPrefilled() {
        let root = UIViewController()
        let stack = UINavigationController(rootViewController: root)
        NavBarPrefill.remember(signedInRoot(), from: root)

        // A screen whose page already connected (a tab loaded in the background)
        let connected = UIViewController()
        connected.navigationItem.rightBarButtonItems = [UIBarButtonItem(title: "x")]
        stack.pushViewController(connected, animated: false)
        XCTAssertNil(NavBarPrefill.prefill(connected))

        // Signed in / out: no stack keeps the old state's buttons
        NavBarPrefill.forget()
        let afterSignOut = UIViewController()
        stack.pushViewController(afterSignOut, animated: false)
        XCTAssertNil(NavBarPrefill.prefill(afterSignOut))

        // A sheet's stack is never remembered nor pre-filled (its page has its own close and no actions)
        let sheetRoot = UIViewController()
        let sheet = UINavigationController(rootViewController: sheetRoot)
        let window = UIWindow(frame: CGRect(x: 0, y: 0, width: 402, height: 874))
        let presenter = UIViewController()
        window.rootViewController = presenter
        window.makeKeyAndVisible()
        presenter.present(sheet, animated: false)
        NavBarPrefill.remember(signedInRoot(), from: sheetRoot)
        let sheetPushed = UIViewController()
        sheet.pushViewController(sheetPushed, animated: false)
        XCTAssertNil(NavBarPrefill.prefill(sheetPushed))
        presenter.dismiss(animated: false)
    }

    // MARK: - One surface for the bar

    func testTheBarIsThePagesWhiteInEveryState() throws {
        let bar = UINavigationBar()
        TopBarAppearance.apply(to: bar)

        let appearances = [bar.standardAppearance, bar.scrollEdgeAppearance, bar.compactAppearance, bar.compactScrollEdgeAppearance]
        for appearance in appearances {
            let appearance = try XCTUnwrap(appearance, "every state set, so no state falls back to the system's glass")
            XCTAssertEqual(appearance, bar.standardAppearance, "standard, scroll edge, compact and compact scroll edge alike")
            XCTAssertNil(appearance.backgroundEffect, "no blur")
            XCTAssertEqual(appearance.shadowColor?.cgColor.alpha ?? 0, 0, "no hairline")
            XCTAssertNil(appearance.shadowImage)
            XCTAssertEqual(try XCTUnwrap(appearance.backgroundImage).pixel, [255, 255, 255, 255], "pure white, as the page")
        }
    }

    func testASheetKeepsATransparentBarOverAWhiteBackdrop() throws {
        // Its page starts under the lower part of the bar: an opaque bar would hide that strip (the menu's player card)
        let screen = UIViewController()
        let stack = UINavigationController(rootViewController: screen)
        stack.view.frame = CGRect(x: 0, y: 0, width: 402, height: 874)
        stack.view.layoutIfNeeded()
        TopBarAppearance.applySheet(to: screen)
        TopBarAppearance.applySheet(to: screen)

        XCTAssertEqual(stack.view.backgroundColor, Palette.page, "the sheet's glass no longer shows through")
        let backdrops = stack.view.subviews.filter { $0 is TopBarAppearance.SheetBarBackdrop }
        XCTAssertEqual(backdrops.count, 1, "one backdrop, however often the screen lays out")
        let backdrop = try XCTUnwrap(backdrops.first)
        XCTAssertEqual(backdrop.backgroundColor, Palette.page)
        XCTAssertFalse(backdrop.isUserInteractionEnabled)
        let order = stack.view.subviews
        XCTAssertLessThan(try XCTUnwrap(order.firstIndex(of: backdrop)), try XCTUnwrap(order.firstIndex(of: stack.navigationBar)),
                          "under the bar's buttons, above the transition view that a push dims")
        XCTAssertEqual(backdrop.frame.maxY, screen.view.convert(CGPoint.zero, to: stack.view).y, "down to where the page begins")

        for appearance in [screen.navigationItem.standardAppearance, screen.navigationItem.scrollEdgeAppearance,
                           screen.navigationItem.compactAppearance, screen.navigationItem.compactScrollEdgeAppearance] {
            let appearance = try XCTUnwrap(appearance, "every state set, so the white image of the tabs' bars never shows")
            XCTAssertNil(appearance.backgroundImage)
            XCTAssertNil(appearance.backgroundEffect, "no blur")
            XCTAssertEqual(appearance.backgroundColor?.cgColor.alpha ?? 0, 0)
            XCTAssertEqual(appearance.shadowColor?.cgColor.alpha ?? 0, 0, "no hairline")
        }
    }

    // MARK: - Helpers

    private func signedInRoot(messages: Int = 0, notifications: Int = 0, title: String? = "Puzzles") -> NavButtonComponent.ConnectData {
        data([
            logo(),
            icon("search"),
            icon("messages", badge: messages, badgeLabel: "Messages, unread: %count%"),
            icon("notifications", badge: notifications, badgeLabel: "Notifications, unread: %count%"),
            icon("menu"),
        ], title: title)
    }

    private func data(layout: String = "no-title", _ buttons: [NavButtonComponent.Button], title: String? = nil) -> NavButtonComponent.ConnectData {
        NavButtonComponent.ConnectData(layout: layout, title: title, searchPlaceholder: nil, buttons: buttons)
    }

    private func logo() -> NavButtonComponent.Button {
        button("home", title: "Home", side: "left", style: "logo", tab: "home")
    }

    private func avatar() -> NavButtonComponent.Button {
        button("account", title: "More", side: "left", style: "avatar", initials: "S")
    }

    private func icon(_ id: String, image: String? = nil, badge: Int? = nil, badgeLabel: String? = nil) -> NavButtonComponent.Button {
        let images = ["search": "magnifyingglass", "messages": "bubble.left.and.bubble.right", "notifications": "bell", "menu": "line.3.horizontal"]
        let titles = ["search": "Search", "messages": "Messages", "notifications": "Notifications", "menu": "Menu"]
        return button(id, title: titles[id] ?? id, iosImage: image ?? images[id], badge: badge, badgeLabel: badgeLabel)
    }

    private func button(_ id: String, title: String? = nil, side: String = "right", style: String? = "icon", iosImage: String? = nil,
                        initials: String? = nil, tab: String? = nil, badge: Int? = nil, badgeLabel: String? = nil) -> NavButtonComponent.Button {
        NavButtonComponent.Button(id: id, title: title ?? id, side: side, style: style, iosImage: iosImage, imageUrl: nil, initials: initials,
                                  tab: tab, badge: badge, badgeLabel: badgeLabel)
    }
}

private extension UIImage {
    /// The first pixel's RGBA
    var pixel: [UInt8] {
        var rgba = [UInt8](repeating: 0, count: 4)
        let context = CGContext(data: &rgba, width: 1, height: 1, bitsPerComponent: 8, bytesPerRow: 4, space: CGColorSpaceCreateDeviceRGB(),
                                bitmapInfo: CGImageAlphaInfo.premultipliedLast.rawValue)
        context?.draw(cgImage!, in: CGRect(x: 0, y: 0, width: 1, height: 1))
        return rgba
    }
}
