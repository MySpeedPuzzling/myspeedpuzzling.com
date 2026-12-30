import XCTest
@testable import MySpeedPuzzling

/// The top bar's unread badges (NavBadges.swift, docs/features/mobile-apps/native-chrome.md "Top bar").
@MainActor
final class NavBadgesTests: XCTestCase {
    func testTheBadgeText() {
        XCTAssertNil(NavBadge.text(0), "zero = no badge")
        XCTAssertNil(NavBadge.text(-1))
        XCTAssertEqual(NavBadge.text(1), "1")
        XCTAssertEqual(NavBadge.text(9), "9")
        XCTAssertEqual(NavBadge.text(10), "9+")
        XCTAssertEqual(NavBadge.text(100), "9+")
    }

    func testTheSpokenLabel() {
        XCTAssertEqual(NavBadge.accessibilityLabel(title: "Messages", template: "Messages, unread: %count%", count: 2), "Messages, unread: 2")
        XCTAssertEqual(NavBadge.accessibilityLabel(title: "Messages", template: "Messages, unread: %count%", count: 12), "Messages, unread: 9+")
        XCTAssertEqual(NavBadge.accessibilityLabel(title: "Messages", template: "Messages, unread: %count%", count: 0), "Messages", "no badge: the title")
        XCTAssertEqual(NavBadge.accessibilityLabel(title: "Messages", template: nil, count: 2), "Messages")
    }

    func testTheBadgeIsBrandCoralWithBoldWhiteText() {
        // Jan's pick (2026-12-03): brand coral, white bold number - 2.8:1, documented in native-chrome.md "Top bar"
        let light = UITraitCollection(userInterfaceStyle: .light), dark = UITraitCollection(userInterfaceStyle: .dark)
        XCTAssertEqual(NavBadge.background.resolvedColor(with: light), Palette.coral.resolvedColor(with: light))
        XCTAssertEqual(contrast(NavBadge.foreground.resolvedColor(with: light), NavBadge.background.resolvedColor(with: light)), 2.8, accuracy: 0.05)
        // In the dark the main colour is purple, a count stays coral: it says that something waits
        XCTAssertNotEqual(NavBadge.background.resolvedColor(with: dark), Palette.coral.resolvedColor(with: dark))
        XCTAssertGreaterThanOrEqual(contrast(NavBadge.foreground.resolvedColor(with: dark), NavBadge.background.resolvedColor(with: dark)), 4.5)
        XCTAssertTrue(NavBadge.font.fontDescriptor.symbolicTraits.contains(.traitBold))
    }

    func testTheStoreTellsTheBarsOnlyAboutChanges() {
        let store = NavBadgeStore.shared
        store.update(["messages": 0, "notifications": 0])
        var posts = 0
        let observer = NotificationCenter.default.addObserver(forName: NavBadgeStore.didChange, object: store, queue: nil) { _ in posts += 1 }
        defer { NotificationCenter.default.removeObserver(observer) }

        store.update(["messages": 0])
        XCTAssertEqual(posts, 0)
        store.update(["messages": 2])
        XCTAssertEqual(posts, 1)
        XCTAssertEqual(store.counts["messages"], 2)
        XCTAssertEqual(store.counts["notifications"], 0, "a page reporting one count keeps the other")
    }

    func testABadgedBarButtonShowsItsCount() {
        let item = UIBarButtonItem.badgeable(image: UIImage(systemName: "bell")!, title: "Notifications", action: UIAction { _ in })
        item.showBadge(count: 3, title: "Notifications", template: "Notifications, unread: %count%")
        XCTAssertEqual(item.accessibilityLabel, "Notifications, unread: 3")
        if #available(iOS 26.0, *) {
            XCTAssertEqual(item.badge?.stringValue, "3")
            item.showBadge(count: 0, title: "Notifications", template: "Notifications, unread: %count%")
            XCTAssertNil(item.badge)
            XCTAssertEqual(item.accessibilityLabel, "Notifications")
        }
    }

    func testTheNumberWinsAndTheDotShowsOnlyWithoutOne() {
        XCTAssertEqual(NavBadge.Mark.of(count: 0, dot: false), .none)
        XCTAssertEqual(NavBadge.Mark.of(count: 0, dot: true), .dot)
        XCTAssertEqual(NavBadge.Mark.of(count: 2, dot: true), .number("2"), "news about the player: the number, not the dot")
        XCTAssertEqual(NavBadge.Mark.of(count: 12, dot: false), .number("9+"))
    }

    func testTheDotsSpokenLabel() {
        let finishes = "Notifications, new finishes"
        XCTAssertEqual(NavBadge.accessibilityLabel(title: "Notifications", template: "Notifications, new for you: %count%", count: 0, dot: true, dotLabel: finishes), finishes)
        XCTAssertEqual(NavBadge.accessibilityLabel(title: "Notifications", template: "Notifications, new for you: %count%", count: 3, dot: true, dotLabel: finishes), "Notifications, new for you: 3")
        XCTAssertEqual(NavBadge.accessibilityLabel(title: "Notifications", template: nil, count: 0, dot: true, dotLabel: nil), "Notifications", "an older page without the label")
    }

    func testTheStoreKeepsADotUntilAReportChangesIt() {
        let store = NavBadgeStore.shared
        store.update(["notifications": 0], dots: ["notifications": false])
        var posts = 0
        let observer = NotificationCenter.default.addObserver(forName: NavBadgeStore.didChange, object: store, queue: nil) { _ in posts += 1 }
        defer { NotificationCenter.default.removeObserver(observer) }

        store.update(["notifications": 0], dots: ["notifications": true])
        XCTAssertEqual(posts, 1)
        XCTAssertEqual(store.dots["notifications"], true)
        store.update(["messages": 1])
        XCTAssertEqual(store.dots["notifications"], true, "a report without a dot (Messages, an older page) keeps it")
        store.update(["notifications": 0], dots: ["notifications": false])
        XCTAssertEqual(store.dots["notifications"], false)
    }

    func testABadgedBarButtonShowsTheDot() {
        let item = UIBarButtonItem.badgeable(image: UIImage(systemName: "bell")!, title: "Notifications", action: UIAction { _ in })
        item.showBadge(count: 0, title: "Notifications", template: "Notifications, new for you: %count%", dot: true, dotLabel: "Notifications, new finishes")
        XCTAssertEqual(item.accessibilityLabel, "Notifications, new finishes")
        if #available(iOS 26.0, *) {
            XCTAssertNotNil(item.badge)
            XCTAssertNil(item.badge?.stringValue, "a dot carries no text")
        } else {
            let button = try? XCTUnwrap(item.customView as? BadgedBarButton)
            XCTAssertEqual(button?.showsDot, true)
            XCTAssertNil(button?.shownNumber)
        }
        item.showBadge(count: 4, title: "Notifications", template: "Notifications, new for you: %count%", dot: true, dotLabel: "Notifications, new finishes")
        if #available(iOS 26.0, *) {
            XCTAssertEqual(item.badge?.stringValue, "4")
        } else {
            XCTAssertEqual((item.customView as? BadgedBarButton)?.showsDot, false)
        }
    }

    private func contrast(_ a: UIColor, _ b: UIColor) -> CGFloat {
        let la = luminance(a), lb = luminance(b)
        return (max(la, lb) + 0.05) / (min(la, lb) + 0.05)
    }

    private func luminance(_ color: UIColor) -> CGFloat {
        var r: CGFloat = 0, g: CGFloat = 0, b: CGFloat = 0, alpha: CGFloat = 0
        color.getRed(&r, green: &g, blue: &b, alpha: &alpha)
        func channel(_ c: CGFloat) -> CGFloat { c <= 0.03928 ? c / 12.92 : pow((c + 0.055) / 1.055, 2.4) }
        return 0.2126 * channel(r) + 0.7152 * channel(g) + 0.0722 * channel(b)
    }
}
