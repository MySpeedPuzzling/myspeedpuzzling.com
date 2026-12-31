import WebKit
import XCTest
@testable import MySpeedPuzzling

/// What an iPad needs of the shell (docs/features/mobile-apps/ipad.md). CI runs them on an iPhone and on an iPad: some
/// of it is only true on one.
@MainActor
final class IPadTests: XCTestCase {
    private var isPad: Bool { UIDevice.current.userInterfaceIdiom == .pad }

    // MARK: Where the tabs stand

    func testTheTabsAreAtTheTopInAWideWindowOfAnIPadOnly() {
        guard #available(iOS 18.0, *) else {
            XCTAssertFalse(TabsPlace.isAtTop(idiom: .pad, width: .regular), "iPadOS 17 keeps them at the bottom")
            return
        }
        XCTAssertTrue(TabsPlace.isAtTop(idiom: .pad, width: .regular))
        XCTAssertFalse(TabsPlace.isAtTop(idiom: .pad, width: .compact))
        // A large iPhone lying on its side is wide as well
        XCTAssertFalse(TabsPlace.isAtTop(idiom: .phone, width: .regular))
        XCTAssertFalse(TabsPlace.isAtTop(idiom: .phone, width: .compact))
    }

    // MARK: Share

    private let page = CGRect(x: 0, y: 0, width: 1024, height: 1200)

    func testTheShareSheetComesFromTheFingerThatAskedForIt() {
        let place = SharePopover.Place.of(touch: CGPoint(x: 900, y: 300), age: 1, in: page)
        XCTAssertTrue(place.arrow)
        XCTAssertTrue(place.rect.contains(CGPoint(x: 900, y: 300)))
    }

    func testAnOldTouchOrOneOutOfSightMeansTheMiddleWithoutAnArrow() {
        let middle = SharePopover.Place.middle(of: page)
        XCTAssertFalse(middle.arrow)
        XCTAssertEqual(middle.rect.origin, CGPoint(x: 512, y: 600))
        XCTAssertEqual(SharePopover.Place.of(touch: nil, age: 0, in: page), middle)
        XCTAssertEqual(SharePopover.Place.of(touch: CGPoint(x: 900, y: 300), age: 60, in: page), middle)
        XCTAssertEqual(SharePopover.Place.of(touch: CGPoint(x: 900, y: 1500), age: 1, in: page), middle)
    }

    /// On an iPad this ends the app when the source is missing
    func testAShareSheetOfAnIPadIsPresentedWithAndWithoutAWebView() async throws {
        let scene = try XCTUnwrap(UIApplication.shared.connectedScenes.compactMap { $0 as? UIWindowScene }.first)
        let window = UIWindow(windowScene: scene)
        let screen = UIViewController()
        let web = WKWebView(frame: scene.screen.bounds)
        window.rootViewController = screen
        window.makeKeyAndVisible()
        screen.view.addSubview(web)
        defer { window.isHidden = true }

        // The third one is in no window
        for webView in [web, nil, WKWebView()] {
            let sheet = SharePopover.make(["A text"], for: screen, web: webView)
            if isPad {
                XCTAssertIdentical(sheet.popoverPresentationController?.sourceView, webView === web ? web : screen.view)
                XCTAssertEqual(sheet.popoverPresentationController?.permittedArrowDirections, [])
            }
            // An iPhone's sheet cannot tell anything about this and takes its time to come
            guard isPad else { continue }
            await withCheckedContinuation { done in screen.present(sheet, animated: false) { done.resume() } }
            XCTAssertIdentical(screen.presentedViewController, sheet)
            await withCheckedContinuation { done in screen.dismiss(animated: false) { done.resume() } }
        }
    }

    // MARK: Search

    /// An iPad shows no Cancel in a search bar, and the screen covers everything
    func testTheSearchScreenHasAWayOutOnEveryDevice() {
        XCTAssertTrue(SearchScreen.needsOwnClose(on: .pad))
        XCTAssertFalse(SearchScreen.needsOwnClose(on: .phone))
    }

    // MARK: The window

    func testTheRootTellsWhenTheWindowGotAnotherSizeAndOnlyThen() {
        let root = RootController(content: UITabBarController())
        var told = 0
        root.onResize = { told += 1 }
        root.view.frame = CGRect(x: 0, y: 0, width: 1024, height: 768)
        root.view.layoutIfNeeded()
        let atFirst = told

        root.view.setNeedsLayout()
        root.view.layoutIfNeeded()
        XCTAssertEqual(told, atFirst)

        root.view.frame.size.width = 507
        root.view.layoutIfNeeded()
        XCTAssertEqual(told, atFirst + 1)
    }

    func testTheMenuIsNeverWiderThanAPhones() {
        XCTAssertEqual(SideMenuMotion(screenWidth: 1376).width, 340)
        XCTAssertEqual(SideMenuMotion(screenWidth: 744).width, 340)
        XCTAssertEqual(SideMenuMotion(screenWidth: 320).width, 256)
    }
}
