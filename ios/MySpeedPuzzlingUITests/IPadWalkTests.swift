import XCTest

/// The iPad's walk over the real pages, signed in (docs/features/mobile-apps/ipad.md "To walk"): opens, turns, taps and leaves a
/// picture of each step for a person to look at. Started by `ios/ci/ipad_walk.sh`, which builds with `MSP_STORE_SHOTS` (StoreShots:
/// the launch environment names the page) against a local site; without it - on CI - it is skipped.
final class IPadWalkTests: XCTestCase {
    private var app: XCUIApplication!
    private let environment = ProcessInfo.processInfo.environment
    private var german: Bool { environment["MSP_WALK_LANGUAGE"] == "de" }
    private var tabs: [String] { german ? ["Start", "Puzzles", "Hinzufügen", "Community", "Ich"] : ["Home", "Puzzles", "Add", "Community", "Me"] }

    @MainActor override func setUp() async throws {
        try XCTSkipUnless(environment["MSP_IPAD_WALK"] == "1", "A walk by hand: ios/ci/ipad_walk.sh")
        continueAfterFailure = true
        XCUIDevice.shared.orientation = .portrait
        XCUIDevice.shared.appearance = environment["MSP_WALK_LOOK"] == "dark" ? .dark : .light
        app = XCUIApplication()
        // A page that fails to load asks nobody on the internet for the reason (LoadReason): a walk stays on its local site
        app.launchArguments = ["-MSPProbeNoInternet", "YES", "-AppleLanguages", german ? "(de)" : "(en)"]
    }

    @MainActor override func tearDown() async throws {
        XCUIDevice.shared.orientation = .portrait
    }

    /// First, by its name: the later ones are signed in by it
    @MainActor func test00SignIn() {
        // What only a guest sees comes first; an iPad stays signed in from walk to walk
        open("/logout")
        app.terminate()
        app.launch()
        sleep(12)
        if app.navigationBars.buttons.matching(NSPredicate(format: "label IN {'Sign in', 'Anmelden'}")).firstMatch.waitForExistence(timeout: 20) {
            bothWays("00-guest-welcome")
            app.terminate()
            open("/en/messages")
            bothWays("00-guest-sign-in-to-continue")
            app.terminate()
            for (name, path) in [("sign-in", "/login"), ("create-account", "/register")] {
                open(path)
                bothWays("00-guest-\(name)")
                app.terminate()
            }
            app.launchEnvironment = [:]
            app.launch()
        }
        signInIfNeeded(app)
        shot("00-signed-in")
    }

    @MainActor func test01TheFiveTabs() {
        app.launch()
        sleep(8)
        for (index, tab) in tabs.enumerated() {
            let button = app.buttons[tab].firstMatch
            guard button.waitForExistence(timeout: 20), button.isHittable else {
                XCTFail("no tab \(tab)")
                continue
            }
            button.tap()
            sleep(6)
            bothWays("01-tab-\(index)-\(tab)")
        }
    }

    @MainActor func test02Pages() {
        oneAfterAnother(Self.pages.enumerated().filter { wanted($0.element.name) }.map { ($0.offset, $0.element) }) { index, page in
            bothWays("02-page-\(String(format: "%02d", index))-\(page.name)")
        }
    }

    @MainActor func test03TheMenuWhileTheIPadTurns() {
        app.launch()
        sleep(8)
        let menu = app.navigationBars.buttons.matching(NSPredicate(format: "label CONTAINS[c] 'menu' OR label CONTAINS[c] 'menü'")).firstMatch
        guard menu.waitForExistence(timeout: 30) else { return XCTFail("no ☰ in the bar") }
        menu.tap()
        sleep(5)
        bothWays("03-menu-open")
        let beside = app.descendants(matching: .any)["side-menu-close"].firstMatch
        XCTAssertTrue(beside.exists, "still open after turning")
        beside.tap()
        XCTAssertTrue(beside.waitForNonExistence(timeout: 5), "closed")
        shot("03-menu-closed")
    }

    /// The share sheet without a place to come from ends the app on an iPad
    @MainActor func test04ShareAndTurn() {
        open(Self.puzzle)
        let share = app.webViews.buttons.matching(NSPredicate(format: "label BEGINSWITH 'Share' OR label CONTAINS[c] 'teilen'")).firstMatch
        guard share.waitForExistence(timeout: 20) else { return XCTFail("no Share on the page") }
        share.tap()
        XCTAssertTrue(app.popovers.firstMatch.waitForExistence(timeout: 20), "the small window")
        sleep(8)
        XCTAssertLessThan(app.popovers.firstMatch.frame.minY, share.frame.maxY + 40, "at the button, also once its content came")
        bothWays("04-share")
        XCTAssertEqual(app.state, .runningForeground, "the app lives")
    }

    @MainActor func test05Search() {
        app.launch()
        sleep(8)
        guard tapInTheBar(["Search", "Suche", "Suchen"]) else { return XCTFail("no Search in the bar") }
        let field = app.searchFields.firstMatch
        guard field.waitForExistence(timeout: 15) else { return XCTFail("no search field") }
        sleep(8)
        shot("05-search-empty")
        field.typeText("puzzle")
        XCTAssertTrue(app.webViews.links.firstMatch.waitForExistence(timeout: 30), "something was found")
        sleep(2)
        bothWays("05-search-results")
        let close = app.navigationBars.buttons.matching(NSPredicate(format: "label ==[c] 'Close' OR label ==[c] 'Cancel' OR label ==[c] 'Schließen' OR label ==[c] 'Abbrechen'")).firstMatch
        XCTAssertTrue(close.waitForExistence(timeout: 10), "a way out, only \(app.navigationBars.allElementsBoundByIndex.map { $0.buttons.allElementsBoundByIndex.map(\.label) })")
        close.tap()
        XCTAssertTrue(field.waitForNonExistence(timeout: 5), "closed")
    }

    @MainActor func test06FiltersAndAList() {
        open("/en/puzzle")
        if tapFilters() {
            sleep(3)
            bothWays("06-filters")
        } else {
            XCTFail("no filters")
        }
        app.terminate()

        open(Self.puzzle)
        // The ⋯ is the page's button, the list Apple's menu, in a wide window by the word `action-list-wide` (the website's half)
        let more = app.webViews.buttons.matching(NSPredicate(format: "label BEGINSWITH 'More' OR label BEGINSWITH 'Mehr' OR label BEGINSWITH 'Weitere Aktionen'")).firstMatch
        let lines = app.collectionViews.buttons
        guard more.waitForExistence(timeout: 10) else { return XCTFail("no ⋯ on the page") }
        more.tap()
        XCTAssertTrue(lines.firstMatch.waitForExistence(timeout: 5), "Apple's menu, not the page's list")
        shot("06-list-upright")
        // It goes with the turn, and the page's button answers again where it stands now
        XCUIDevice.shared.orientation = .landscapeLeft
        XCTAssertTrue(lines.firstMatch.waitForNonExistence(timeout: 5), "closed by the turn")
        sleep(3)
        more.tap()
        XCTAssertTrue(lines.firstMatch.waitForExistence(timeout: 5), "open again on its side")
        shot("06-list-side")
        // The same button in the bar that stays while the page moves
        XCUIDevice.shared.orientation = .portrait
        sleep(3)
        app.terminate()
        open("/en/player-profile/\(Self.player)")
        app.webViews.firstMatch.swipeUp(velocity: .slow)
        sleep(2)
        shot("06-moved")
        let all = app.webViews.buttons.matching(NSPredicate(format: "label BEGINSWITH 'More' OR label BEGINSWITH 'Mehr' OR label BEGINSWITH 'Weitere Aktionen'")).allElementsBoundByIndex
        guard let docked = all.first(where: { $0.isHittable }) else { return XCTFail("no ⋯ in sight on the moved page") }
        docked.tap()
        sleep(2)
        shot("06-moved-list")
    }

    /// The strips above and below under a sheet a finger opened (a script's click is not the same for WebKit)
    @MainActor func test09TheStripsUnderATouch() {
        open("/en/puzzle")
        guard tapFilters() else { return XCTFail("no filters") }
        sleep(2)
        bothWays("09-strips")
        let close = app.webViews.buttons.matching(NSPredicate(format: "label IN {'Close', 'Schließen'}")).firstMatch
        guard close.waitForExistence(timeout: 5) else { return XCTFail("no close") }
        close.tap()
        sleep(2)
        shot("09-strips-closed")
        // Once more on a page that has moved: its rows are behind the bar
        app.webViews.firstMatch.swipeUp(velocity: .slow)
        sleep(1)
        app.webViews.firstMatch.swipeDown(velocity: 150)
        sleep(2)
        shot("09-strips-moved")
        if tapFilters() {
            sleep(2)
            shot("09-strips-moved-open")
        }
    }

    /// Scrolled by a finger: what stands at the upper edge, and what passes under the bar above it
    @MainActor func test10Scrolled() {
        let scrolled = ["puzzle", "profile", "library", "events", "ladder", "marketplace", "players", "faq"]
        oneAfterAnother(Self.pages.enumerated().filter { scrolled.contains($0.element.name) && wanted($0.element.name) }.map { ($0.offset, $0.element) }) { _, page in
            app.webViews.firstMatch.swipeUp(velocity: .slow)
            sleep(2)
            bothWays("10-scrolled-\(page.name)")
        }
    }

    /// A chart is drawn for the width it finds: it has to follow the window
    @MainActor func test11ChartsFollowTheWidth() {
        open("/en/player-statistics/\(Self.player)")
        shot("11-chart-upright")
        XCUIDevice.shared.orientation = .landscapeLeft
        for moment in 1...3 {
            sleep(4)
            shot("11-chart-\(moment)-side")
        }
    }

    /// What was typed stays while the iPad turns and the tabs change their place
    @MainActor func test07AHalfFilledResult() {
        open("/en/puzzle-add/018d0003-0000-0000-0000-000000000001")
        let field = app.webViews.textFields.firstMatch
        guard field.waitForExistence(timeout: 20) else { return XCTFail("no field") }
        field.tap()
        field.typeText("12345")
        let typed = field.value as? String
        XCTAssertTrue(typed?.contains("5") == true, "typed: \(typed ?? "nothing")")
        shot("07-form-keyboard")
        bothWays("07-form")
        XCTAssertEqual(field.value as? String, typed, "nothing loaded again")
    }

    /// Back to a page that was left while the iPad stood the other way: three pictures of the first second
    @MainActor func test08BackAfterTurning() {
        open("/en/puzzle")
        let link = app.webViews.links.matching(NSPredicate(format: "label CONTAINS 'Puzzle 1'")).firstMatch
        guard link.waitForExistence(timeout: 20) else { return XCTFail("no puzzle to open") }
        link.tap()
        sleep(6)
        XCUIDevice.shared.orientation = .landscapeLeft
        sleep(3)
        app.navigationBars.buttons.firstMatch.tap()
        for moment in 0..<3 { shot("08-back-\(moment)") }
        sleep(4)
        shot("08-back-settled")
    }

    /// Puzzles opened and left before it is there, ten times: the next page has to come (_asset_self_heal.html.twig)
    @MainActor func test12LeftAtOnce() {
        let next = ["add-a-result", "statistics", "settings", "events"]
        var failed: [String] = []
        for round in 0..<10 {
            let name = next[round % next.count]
            let seconds = [0.3, 0.6, 0.9, 1.2, 1.5][round % 5]
            launch(Self.pages.first { $0.name == name }!.path, leavingAfter: seconds)
            sleep(30)
            if app.staticTexts["The page could not be loaded"].exists { failed.append("\(round) \(name) \(seconds)") }
            shot("12-at-once-\(round)-\(name)")
            app.terminate()
        }
        print("WALK could not be loaded: \(failed.count) of 10 \(failed)")
    }

    /// Back on the page that was left before it was there: its search and its filters work
    @MainActor func test13BackOnAPageLeftAtOnce() {
        for (round, seconds) in [0.3, 0.3, 0.3, 0.9, 1.5].enumerated() {
            launch("/en/puzzle-add/018d0003-0000-0000-0000-000000000001", leavingAfter: seconds)
            sleep(30)
            shot("13-\(round)-left")
            app.navigationBars.buttons.firstMatch.tap()
            sleep(1)
            shot("13-\(round)-back-at-once")
            sleep(8)
            shot("13-\(round)-back")
            let fields = app.webViews.descendants(matching: .any).matching(NSPredicate(format: "elementType IN {45, 49}"))
            if fields.firstMatch.waitForExistence(timeout: 5) {
                fields.firstMatch.tap()
                fields.firstMatch.typeText("Puzzle 12")
                sleep(5)
                shot("13-\(round)-searched")
                fields.firstMatch.typeText("\n")
                sleep(3)
            } else {
                print("WALK \(round): no search field")
            }
            print("WALK \(round): filters \(tapFilters() ? "tapped" : "not there")")
            sleep(4)
            shot("13-\(round)-filters")
            app.terminate()
        }
    }

    // MARK: -

    private static let player = "018d0000-0000-0000-0000-000000000005"
    private static let puzzle = "/en/puzzle/018d0003-0000-0000-0000-000000000001"
    private static let pages: [(name: String, path: String)] = [
        ("puzzle", puzzle), ("add-a-result", "/en/puzzle-add/018d0003-0000-0000-0000-000000000001"),
        ("library", "/en/puzzle-library/\(player)"), ("wish-list", "/en/wish-list/\(player)"),
        ("profile", "/en/player-profile/\(player)"), ("statistics", "/en/player-statistics/\(player)"),
        ("ladder", "/en/ladder"), ("players", "/en/puzzlers"), ("events", "/en/events"), ("marketplace", "/en/marketplace"),
        ("stopwatch", "/en/stopwatch"), ("messages", "/en/messages"), ("notifications", "/en/notifications"),
        ("settings", "/en/settings"), ("edit-profile", "/en/edit-profile"), ("membership", "/en/membership"),
        ("sign-in", "/login"), ("faq", "/en/faq"),
    ]

    /// Puzzles opened, and nothing more: a file of it that fails (taken away by the script) is fetched again by itself
    @MainActor func test15StayedOn() {
        app.launchEnvironment = ["MSP_SHOT_TAB": "1"]
        app.launch()
        app.launchEnvironment = [:]
        sleep(12)
        shot("15-stayed-early")
        sleep(35)
        shot("15-stayed-late")
    }

    /// The large clock before Start, running and after Stop, both ways up; also at large letters, which are set from outside
    @MainActor func test16TheStopwatch() {
        open(german ? "/de/stoppuhr" : "/en/stopwatch")
        let button = { (words: [String]) in self.app.webViews.buttons.matching(NSPredicate(format: "label IN %@", words)).firstMatch }
        guard button(["Start"]).waitForExistence(timeout: 15) else { return XCTFail("no Start: one is running already?") }
        bothWays("16-stopwatch-1-before")
        button(["Start"]).tap()
        sleep(4)
        bothWays("16-stopwatch-2-running")
        button(["Stop", "Stopp"]).tap()
        sleep(4)
        bothWays("16-stopwatch-3-stopped")
        // Back to the start for the next walk: asked in Apple's window
        button(["Reset", "Zurücksetzen"]).tap()
        let yes = app.alerts.buttons.matching(NSPredicate(format: "label IN {'Reset', 'Zurücksetzen'}")).firstMatch
        guard yes.waitForExistence(timeout: 5) else { return XCTFail("not asked") }
        yes.tap()
        XCTAssertTrue(button(["Start"]).waitForExistence(timeout: 15), "fresh again")
    }

    /// "Each their own time": the code for the others stands under the clock. Ends with a fresh stopwatch
    @MainActor func test17EachTheirOwnTime() {
        open("/en/stopwatch")
        let named = { (words: [String]) in self.app.webViews.descendants(matching: .any).matching(NSPredicate(format: "label IN %@", words)).firstMatch }
        guard named(["Add people"]).waitForExistence(timeout: 15) else { return XCTFail("no way to add people") }
        named(["Add people"]).tap()
        let each = app.webViews.descendants(matching: .any).matching(NSPredicate(format: "label BEGINSWITH 'Each their own time'")).firstMatch
        guard each.waitForExistence(timeout: 15) else { return XCTFail("the kinds") }
        each.tap()
        sleep(1)
        shot("17-each-1-window")
        let show = app.webViews.buttons.matching(NSPredicate(format: "label CONTAINS[c] 'code'")).firstMatch
        guard show.waitForExistence(timeout: 5) else { return XCTFail("no button for the code") }
        show.tap()
        sleep(6)
        bothWays("17-each-2-code")
        XCUIDevice.shared.orientation = .landscapeLeft
        sleep(3)
        app.webViews.firstMatch.swipeUp(velocity: .slow)
        sleep(1)
        shot("17-each-3-code-side-below")
        XCUIDevice.shared.orientation = .portrait
    }

    /// The phone's letters are set from outside (`xcrun simctl ui <udid> content_size …`)
    @MainActor func test14LargeLetters() {
        open(Self.puzzle)
        let more = app.webViews.buttons.matching(NSPredicate(format: "label BEGINSWITH 'More' OR label BEGINSWITH 'Mehr' OR label BEGINSWITH 'Weitere Aktionen'")).firstMatch
        if more.waitForExistence(timeout: 10) {
            more.tap()
            sleep(2)
            shot("14-list")
        }
        app.terminate()
        for (name, path) in [("times", Self.puzzle), ("records", "/en/records"), ("notifications", "/en/notifications"), ("followed", "/en/notifications/times")] {
            open(path)
            shot("14-\(name)-top")
            for part in 1...2 {
                app.webViews.firstMatch.swipeUp(velocity: .slow)
                sleep(2)
                shot("14-\(name)-\(part)")
            }
            app.terminate()
        }
    }

    /// A page's own bar comes once its buttons are scrolled away, by a finger: what stands between it and the top of the screen?
    /// At usual letters a puzzle of the test data is too short for it on the side: larger ones
    @MainActor func test18ThePagesOwnBar() {
        for (name, path) in [("puzzle", Self.puzzle), ("events", "/en/events")] where wanted(name) {
            open(path)
            for _ in 1...2 { app.webViews.firstMatch.swipeUp(velocity: .slow) }
            sleep(2)
            // The events page's comes back on the way up
            if name == "events" { app.webViews.firstMatch.swipeDown(velocity: .slow); sleep(2) }
            bothWays("18-own-bar-\(name)")
            app.webViews.firstMatch.swipeDown(velocity: .slow)
            app.webViews.firstMatch.swipeUp(velocity: .slow)
            sleep(2)
            shot("18-own-bar-\(name)-moved")
            // Turned, a page that is now shorter stands at its top again
            XCUIDevice.shared.orientation = .landscapeLeft
            sleep(3)
            for _ in 1...2 { app.webViews.firstMatch.swipeUp(velocity: .slow) }
            sleep(2)
            shot("18-own-bar-\(name)-side-moved")
            XCUIDevice.shared.orientation = .portrait
            app.terminate()
        }
    }

    /// The strip above the puzzle page's own bar has the bar's colour (native-chrome.md "The strips and the dim"), whatever comes over
    /// it. With larger letters (from outside): at the usual ones the test data's page is too short for the bar
    @MainActor func test19TheStripAboveThePagesBar() {
        // The box's picture is scrolled away while the bar stands there: a button of the walk opens it
        open(Self.puzzle, also: """
            var b=document.createElement('button');b.textContent='walk-photo';b.style.cssText='position:fixed;left:8px;bottom:140px;z-index:900';\
            b.onclick=function(){document.querySelector('.puzzle-head-image .gallery a').click()};document.body.append(b)
            """)
        let page = app.webViews.firstMatch
        let close = NSPredicate(format: "label CONTAINS[c] 'close' OR label CONTAINS[c] 'schließen'")
        for _ in 1...2 { page.swipeUp(velocity: .slow) }
        sleep(2)
        shot("19-strip-1-bar-there")
        for _ in 1...3 { page.swipeDown(velocity: .slow) }
        sleep(2)
        shot("19-strip-2-bar-gone")
        for _ in 1...2 { page.swipeUp(velocity: .slow) }
        sleep(2)
        shot("19-strip-3-bar-again")

        guard openFromTheBar("Add to Collection") else { return XCTFail("no window from the bar's list") }
        shot("19-strip-4-window")
        app.webViews.buttons.matching(close).allElementsBoundByIndex.first { $0.isHittable }?.tap()
        sleep(3)
        shot("19-strip-5-window-closed")

        if openFromTheBar("Remove from Sell") {
            shot("19-strip-6-question")
            app.alerts.buttons["Cancel"].firstMatch.tap()
            sleep(2)
        } else {
            XCTFail("no question")
        }

        app.webViews.buttons["walk-photo"].firstMatch.tap()
        sleep(4)
        shot("19-strip-7-photo")
        app.webViews.buttons.matching(close).allElementsBoundByIndex.first { $0.isHittable }?.tap()
        sleep(3)
        shot("19-strip-8-photo-closed")

        let dark = environment["MSP_WALK_LOOK"] == "dark"
        XCUIDevice.shared.appearance = dark ? .light : .dark
        sleep(4)
        shot("19-strip-9-other-look")
        if openFromTheBar("Add to Collection") {
            XCUIDevice.shared.appearance = dark ? .dark : .light
            sleep(4)
            shot("19-strip-10-look-turned-under-a-window")
            app.webViews.buttons.matching(close).allElementsBoundByIndex.first { $0.isHittable }?.tap()
            sleep(3)
        }
        shot("19-strip-11-first-look-again")
    }

    /// The strip above what stays at the top of a page, in one start of the app: WebKit looks at the page's upper edge only until a finger
    /// has touched any page, so a fresh start shows it solid where people see rows in it. MSP_WALK_PATHS="name=/path,…" walks these
    /// pages; what makes a page long enough, and a button "walk-away" that leads to another page, comes by MSP_WALK_JS. English only
    @MainActor func test20TheStripAfterATouch() {
        let named = (environment["MSP_WALK_PATHS"] ?? "settings=/en/settings,puzzle=\(Self.puzzle),profile=/en/player-profile/\(Self.player)")
            .split(separator: ",").map { $0.split(separator: "=", maxSplits: 1).map(String.init) }.filter { $0.count == 2 }
        let close = NSPredicate(format: "label CONTAINS[c] 'close'")
        oneAfterAnother(named.enumerated().map { ($0.offset, (name: $0.element[0], path: $0.element[1])) }) { _, page in
            let web = app.webViews.firstMatch
            for _ in 1...2 { web.swipeUp(velocity: .slow) }
            sleep(2)
            bothWays("20-\(page.name)-1-scrolled")

            let away = app.webViews.buttons["walk-away"].firstMatch
            if away.exists {
                away.coordinate(withNormalizedOffset: CGVector(dx: 0.5, dy: 0.5)).tap()
                sleep(7)
                app.navigationBars.buttons.firstMatch.tap()
                sleep(4)
                shot("20-\(page.name)-2-back")
            }

            if page.name == "profile" {
                if openFromTheBar("QR") {
                    shot("20-profile-3-window")
                    app.webViews.buttons.matching(close).allElementsBoundByIndex.first { $0.isHittable }?.tap()
                    sleep(3)
                    shot("20-profile-4-window-closed")
                } else {
                    XCTFail("no window from the player's list")
                }
                let dark = environment["MSP_WALK_LOOK"] == "dark"
                XCUIDevice.shared.appearance = dark ? .light : .dark
                sleep(4)
                shot("20-profile-5-other-look")
                XCUIDevice.shared.appearance = dark ? .dark : .light
                sleep(4)
            }

            for _ in 1...4 { web.swipeDown(velocity: .slow) }
            sleep(2)
            shot("20-\(page.name)-6-top-again")
        }
    }

    /// A line of ⋯ in the page's own bar; the menu scrolls to its last ones
    @MainActor private func openFromTheBar(_ line: String) -> Bool {
        let all = app.webViews.buttons.matching(NSPredicate(format: "label BEGINSWITH 'More'")).allElementsBoundByIndex
        guard let more = all.first(where: { $0.isHittable }) else { return false }
        more.tap()
        let button = app.collectionViews.buttons.matching(NSPredicate(format: "label CONTAINS[c] %@", line)).firstMatch
        for _ in 1...4 where !(button.waitForExistence(timeout: 2) && button.isHittable) { app.collectionViews.firstMatch.swipeUp(velocity: .slow) }
        guard button.exists else { return false }
        button.tap()
        sleep(4)
        return true
    }

    /// MSP_WALK_PAGES="statistics,settings" walks only these; all without it
    private func wanted(_ page: String) -> Bool {
        let only = (environment["MSP_WALK_PAGES"] ?? "").split(separator: ",")
        return only.isEmpty || only.contains(Substring(page))
    }

    /// The first page by a fresh start, the others inside the running app: every start of the app is heavy for the Mac. The page carries
    /// an invisible button that leads to the next one; where it is gone (a page loaded anew), a fresh start does it
    @MainActor private func oneAfterAnother(_ pages: [(Int, (name: String, path: String))], _ look: (Int, (name: String, path: String)) -> Void) {
        let addresses = pages.map { "'\($0.1.path)'" }.joined(separator: ",")
        let next = { (from: Int) in """
            (function(){var all=[\(addresses)],at=\(from);function put(){var b=document.getElementById('walk-next');if(b)b.remove();if(at+1>=all.length)return;\
            b=document.createElement('button');b.id='walk-next';b.setAttribute('aria-label','walk-next-'+(at+1));\
            b.style.cssText='position:fixed;left:0;top:45%;width:24px;height:44px;z-index:1000;border:0;background:transparent';\
            b.onclick=function(){at++;b.remove();window.Turbo.visit(all[at],{action:'replace'})};document.body.append(b)}\
            document.addEventListener('turbo:load',function(){document.querySelectorAll('.sf-toolbar').forEach(function(e){e.remove()});\
            if(window.walkGerman&&window.walkGerman())return;put()});put()})()
            """ }
        for (position, page) in pages.enumerated() {
            let button = app.webViews.buttons["walk-next-\(position)"].firstMatch
            if position > 0, app.state == .runningForeground, button.waitForExistence(timeout: 5) {
                button.coordinate(withNormalizedOffset: CGVector(dx: 0.5, dy: 0.5)).tap()
                sleep(10)
            } else {
                if position > 0 { print("walk: a fresh start for \(page.1.name)") }
                app.terminate()
                open(page.1.path, also: next(position))
            }
            look(page.0, page.1)
        }
        app.terminate()
    }

    /// StoreShots: a tab after 5 s, the page once that one fetches nothing more
    @MainActor private func open(_ path: String, also script: String = "") {
        // Symfony's black bar covers the foot of the page: folded for this page and, remembered, for the later ones
        let noToolbar = "localStorage.setItem('symfony/profiler/toolbar/displayState','none');document.querySelectorAll('.sf-toolbar').forEach(function(e){e.remove()})"
        app.launchEnvironment = ["MSP_SHOT_TAB": "1", "MSP_SHOT_URL": (environment["MSP_WALK_SITE"] ?? "") + path, "MSP_SHOT_JS": noToolbar + ";" + (environment["MSP_WALK_JS"] ?? "") + ";" + script]
        app.launch()
        sleep(26)
        app.launchEnvironment = [:]
    }

    @MainActor private func launch(_ path: String, leavingAfter seconds: Double) {
        app.launchEnvironment = ["MSP_SHOT_TAB": "1", "MSP_SHOT_URL": (environment["MSP_WALK_SITE"] ?? "") + path, "MSP_SHOT_LEAVE": "\(seconds)"]
        app.launch()
        app.launchEnvironment = [:]
    }

    @MainActor private func bothWays(_ name: String) {
        shot("\(name)-upright")
        XCUIDevice.shared.orientation = .landscapeLeft
        sleep(3)
        shot("\(name)-side")
        XCUIDevice.shared.orientation = .portrait
        sleep(3)
        XCTAssertEqual(app.state, .runningForeground, name)
    }

    /// A button that opens a dialog is an "other" to XCUITest, in a row that is called the same: the last one is the button
    @MainActor private func tapFilters() -> Bool {
        let filters = app.webViews.descendants(matching: .any).matching(NSPredicate(format: "label IN {'Filters', 'Filter'}"))
        guard filters.firstMatch.waitForExistence(timeout: 15) else { return false }
        filters.element(boundBy: filters.count - 1).tap()
        return true
    }

    @MainActor private func tapInTheBar(_ labels: [String]) -> Bool {
        let button = app.navigationBars.buttons.matching(NSPredicate(format: "label IN %@", labels)).firstMatch
        guard button.waitForExistence(timeout: 20) else { return false }
        button.tap()
        return true
    }

    @MainActor private func shot(_ name: String) {
        // The whole screen: it lies on its side when the iPad does (turn it by -90), but the app's own picture is cut off then
        let screenshot = XCUIScreen.main.screenshot()
        let attachment = XCTAttachment(screenshot: screenshot)
        attachment.name = name
        attachment.lifetime = .keepAlways
        add(attachment)
        if let directory = environment["MSP_WALK_SCREENSHOTS"] {
            try? screenshot.pngRepresentation.write(to: URL(fileURLWithPath: directory).appendingPathComponent("\(name).png"))
        }
    }
}
