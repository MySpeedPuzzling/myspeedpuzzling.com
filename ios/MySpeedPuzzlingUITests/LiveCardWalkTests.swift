import XCTest

/// The stopwatch card's walk on an iPhone simulator, signed in, against a local site (docs/features/mobile-apps/lock-screen.md): locks
/// the phone, looks at the lock screen and the Dynamic Island, and leaves a picture and a line with the exact moment for each step.
/// By hand only: MSP_CARD_WALK=1, a build with MSP_STORE_SHOTS (StoreShots opens the page named in the launch environment).
final class LiveCardWalkTests: XCTestCase {
    private var app: XCUIApplication!
    private let springboard = XCUIApplication(bundleIdentifier: "com.apple.springboard")
    private let environment = ProcessInfo.processInfo.environment
    private let puzzle = "018d0003-0000-0000-0000-000000000001"

    @MainActor override func setUp() async throws {
        try XCTSkipUnless(environment["MSP_CARD_WALK"] == "1", "A walk by hand")
        continueAfterFailure = true
        XCUIDevice.shared.appearance = environment["MSP_WALK_LOOK"] == "dark" ? .dark : .light
        app = XCUIApplication()
        // A page that fails to load asks nobody on the internet for the reason (LoadReason): a walk stays on its local site
        app.launchArguments = ["-MSPProbeNoInternet", "YES", "-AppleLanguages", "(en)"]
    }

    @MainActor func test00SignIn() {
        app.launch()
        signInIfNeeded(app)
        shot("00-signed-in")
    }

    /// Start on the page, lock, island, stop, continue from the card, reset
    @MainActor func test01CardFromStartToReset() throws {
        openStopwatch()
        web("Start").tap()
        say("tapped Start")
        sleep(4)
        shot("01-page-running")
        lock()
        // The first moment and later ones: a card drawn anew can look different while the lock screen wakes
        for moment in ["", "-1", "-2", "-3"] { shot("01-lock-running\(moment)") }
        try requireTheCard()
        unlock()
        sleep(2)
        shot("01-page-after-unlock")
        XCUIDevice.shared.press(.home)
        sleep(3)
        shot("01-island-small")
        openIsland()
        shot("01-island-open")
        XCUIDevice.shared.press(.home)
        app.activate()
        sleep(3)
        web("Stop").tap()
        say("tapped Stop")
        sleep(3)
        shot("01-page-stopped")
        lock()
        shot("01-lock-stopped")
        let go = springboard.descendants(matching: .any).matching(NSPredicate(format: "label == 'Continue'")).firstMatch
        XCTAssertTrue(go.waitForExistence(timeout: 5), "Continue on the card")
        if go.exists {
            go.tap()
            say("tapped Continue on the card")
        }
        // A phone without a passcode opens the app by itself
        XCTAssertTrue(app.wait(for: .runningForeground, timeout: 15))
        sleep(4)
        shot("01-page-continued")
        XCTAssertTrue(web("Stop").exists, "it runs again")
        lock()
        shot("01-lock-continued")
        unlock()
        web("Stop").tap()
        sleep(2)
        let reset = web("Reset")
        XCTAssertTrue(reset.waitForExistence(timeout: 5))
        reset.tap()
        sleep(2)
        shot("01-page-reset-question")
        confirm(["Reset", "Delete", "Yes"])
        sleep(4)
        shot("01-page-reset")
        lock()
        shot("01-lock-after-reset")
        unlock()
    }

    /// A competition's card beside the stopwatch's, before the start and during the round, while the phone switches its look. The page
    /// sends made-up cards through the real bridge
    @MainActor func test06BothCardsWhileTheLookChanges() {
        openStopwatch()
        web("Start").tap()
        sleep(3)
        for (moment, card) in [("before", Self.roundBefore), ("during", Self.roundRunning)] {
            open("/en/stopwatch", script: "window.HotwireNative.web.send({component:'live-card',event:'show',data:{metadata:{url:location.href},card:\(card),tapped:true}})")
            // The page asks for the card, and on a busy Mac that comes late
            sleep(12)
            lock()
            shot("06-round-\(moment)-\(look)")
            XCUIDevice.shared.appearance = look == "dark" ? .light : .dark
            sleep(3)
            shot("06-round-\(moment)-switched-from-\(look)")
            XCUIDevice.shared.appearance = look == "dark" ? .dark : .light
            sleep(3)
            shot("06-round-\(moment)-back-to-\(look)")
            unlock()
        }
        open("/en/stopwatch", script: "window.HotwireNative.web.send({component:'live-card',event:'end',data:{metadata:{url:location.href},id:'round-walk'}})")
    }

    /// Long names with the phone's large letters (`xcrun simctl ui <udid> content_size …`, its name in MSP_WALK_LETTERS)
    @MainActor func test07LongNamesInLargeLetters() {
        let letters = environment["MSP_WALK_LETTERS"] ?? "usual"
        for (name, card) in [("stopwatch", Self.longStopwatch), ("round", Self.longRound)] {
            open("/en/puzzle", script: "window.HotwireNative.web.send({component:'live-card',event:'show',data:{metadata:{url:location.href},card:\(card),tapped:true}})")
            // The page asks for the card, and on a busy Mac that comes late
            sleep(12)
            lock()
            shot("07-\(name)-\(letters)-lock")
            unlock()
            XCUIDevice.shared.press(.home)
            sleep(2)
            shot("07-\(name)-\(letters)-island-small")
            openIsland()
            shot("07-\(name)-\(letters)-island-open")
            XCUIDevice.shared.press(.home)
            open("/en/puzzle", script: "window.HotwireNative.web.send({component:'live-card',event:'end',data:{metadata:{url:location.href},id:'\(name)-long'}})")
        }
    }

    /// A short table, a usual one and a long one, each on the lock screen and in the island
    @MainActor func test12Tables() {
        let letters = environment["MSP_WALK_LETTERS"] ?? "usual"
        for table in ["14", "A 14", "Grande salle B14"] {
            let name = "12-\(letters)-\(table.replacingOccurrences(of: " ", with: "-"))"
            let card = Self.roundBefore.replacingOccurrences(of: "text:'14'", with: "text:'\(table)'")
            open("/en/puzzle", script: "window.HotwireNative.web.send({component:'live-card',event:'show',data:{metadata:{url:location.href},card:\(card),tapped:true}})")
            // The page asks for the card, and on a busy Mac that comes late
            sleep(12)
            lock()
            sleep(2)
            shot("\(name)-lock")
            unlock()
            XCUIDevice.shared.press(.home)
            sleep(2)
            shot("\(name)-island-small")
            openIsland()
            shot("\(name)-island-open")
            XCUIDevice.shared.press(.home)
            open("/en/puzzle", script: "window.HotwireNative.web.send({component:'live-card',event:'end',data:{metadata:{url:location.href},id:'round-walk'}})")
        }
    }

    /// Our own Appearance against the phone's: the card looks the same in all of them
    @MainActor func test08OwnAppearanceAgainstThePhones() {
        openStopwatch()
        if web("Start").exists { web("Start").tap(); sleep(3) }
        for (phone, own) in [("light", "dark"), ("dark", "light")] {
            XCUIDevice.shared.appearance = phone == "dark" ? .dark : .light
            open("/en/appearance", script: "document.querySelector('.look-choice[value=\(own)]').click()")
            shot("08-phone-\(phone)-app-\(own)-page")
            lock()
            shot("08-phone-\(phone)-app-\(own)-lock")
            unlock()
            XCUIDevice.shared.press(.home)
            sleep(2)
            openIsland()
            shot("08-phone-\(phone)-app-\(own)-island-open")
            XCUIDevice.shared.press(.home)
        }
        XCUIDevice.shared.appearance = .light
        open("/en/appearance", script: "document.querySelector('.look-choice[value=auto]').click()")
        shot("08-back-to-automatic")
    }

    /// The stopwatch's page with the phone's large letters, before the start and running, to its end
    @MainActor func test10StopwatchPageInLargeLetters() {
        let letters = environment["MSP_WALK_LETTERS"] ?? "usual"
        openStopwatch()
        shot("10-page-\(letters)-before")
        web("Start").tap()
        sleep(3)
        shot("10-page-\(letters)-running")
        app.webViews.firstMatch.swipeUp()
        sleep(2)
        shot("10-page-\(letters)-running-lower")
    }

    /// "Display always on" is still on after a lock
    @MainActor func test11DisplayStaysOnAfterALock() {
        openStopwatch()
        let display = app.webViews.switches["Display always on"].firstMatch
        XCTAssertTrue(display.waitForExistence(timeout: 10), "the switch")
        if display.value as? String != "1" { display.tap() }
        sleep(2)
        XCTAssertEqual(display.value as? String, "1", "on")
        shot("11-display-on")
        lock()
        sleep(5)
        unlock()
        sleep(3)
        shot("11-display-after-the-lock")
        XCTAssertEqual(display.value as? String, "1", "still on")
    }

    private static let longStopwatch = """
    {v:1,id:'stopwatch-long',kind:'stopwatch',rev:1,title:'Frühlingserwachen in der Schwäbischen Alb, 1000 Teile',left:{label:'Läuft',clock:{mode:'up',atMs:Date.now()-4604000}},\
    right:{label:'Deine Bestzeit',text:'1:21:05'},progress:{fromMs:Date.now()-4604000,toMs:Date.now()+261000},note:null,button:'Öffnen',action:'open',path:'/en/stopwatch',goneAtMs:null}
    """
    private static let longRound = """
    {v:1,id:'round-long',kind:'round',rev:1,title:'Championnat de puzzle de vitesse de la Rivière',left:{label:'Votre table',text:'Grande salle B14'},\
    right:{label:'La manche 2 commence dans',clock:{mode:'down',atMs:Date.now()+750000}},progress:null,note:'Paires, avec une partenaire au nom très long. 500 pièces, 90 minutes',\
    button:'Trouver ma table',action:'open',path:'/en/events',goneAtMs:null}
    """

    private var look: String { environment["MSP_WALK_LOOK"] == "dark" ? "dark" : "light" }

    private static let roundBefore = """
    {v:1,id:'round-walk',kind:'round',rev:1,title:'River City Puzzle Cup',left:{label:'Your table',text:'14'},\
    right:{label:'Round 2 starts in',clock:{mode:'down',atMs:Date.now()+750000}},progress:null,note:'Pairs, 90 minutes',button:'Find my table',action:'open',path:'/en/events',goneAtMs:null}
    """
    private static let roundRunning = """
    {v:1,id:'round-walk',kind:'round',rev:2,title:'Round 2, table 14',left:{label:'Time left',clock:{mode:'down',atMs:Date.now()+3125000}},\
    right:{label:'Finished',text:'12 of 60'},progress:{fromMs:Date.now()-2275000,toMs:Date.now()+3125000},note:null,button:'Open the round',action:'open',path:'/en/events',goneAtMs:null}
    """

    /// Swiped away: a page opened again brings nothing back, the next start does
    @MainActor func test03SwipedAway() throws {
        openStopwatch()
        web("Start").tap()
        sleep(4)
        lock()
        shot("03-lock-running")
        try requireTheCard()
        // By its place: the words on it have no frame of their own here
        springboard.coordinate(withNormalizedOffset: CGVector(dx: 0.8, dy: 0.76))
            .press(forDuration: 0.05, thenDragTo: springboard.coordinate(withNormalizedOffset: CGVector(dx: 0.2, dy: 0.76)))
        sleep(2)
        shot("03-swiped")
        for word in ["Clear", "Dismiss"] {
            let clear = springboard.buttons[word].firstMatch
            if clear.exists { clear.tap(); break }
        }
        sleep(2)
        shot("03-lock-cleared")
        unlock()
        sleep(3)
        openStopwatch(running: true)
        lock()
        shot("03-lock-page-opened-again")
        XCTAssertFalse(cardOnTheLockScreen().exists, "stays away")
        unlock()
        web("Stop").tap()
        sleep(2)
        web("Continue").tap()
        sleep(3)
        lock()
        shot("03-lock-started-again")
        XCTAssertTrue(cardOnTheLockScreen().exists, "back after the next start")
        unlock()
    }

    /// The system's own way: Spotlight runs the app's shortcut
    @MainActor func test02StartFromSpotlight() {
        for open in [false, true] {
            leave(open: open)
            // The home screen's "Search"; Spotlight is an app of its own
            springboard.descendants(matching: .any).matching(NSPredicate(format: "identifier == 'spotlight-pill' OR label == 'Search'")).firstMatch.tap()
            sleep(3)
            let spotlight = XCUIApplication(bundleIdentifier: "com.apple.Spotlight")
            let field = spotlight.descendants(matching: .any).matching(NSPredicate(format: "elementType IN {45, 49}")).firstMatch
            guard field.waitForExistence(timeout: 5) else { return XCTFail("Spotlight has no field") }
            field.tap()
            if let typed = field.value as? String, typed.contains("topwatch") {
                field.typeText(String(repeating: XCUIKeyboardKey.delete.rawValue, count: typed.count))
            }
            field.typeText("Start stopwatch")
            sleep(5)
            shot("02-spotlight-\(word(open))")
            // The top hit's own symbol: "Start stopwatch" is also what Safari offers to search for
            spotlight.coordinate(withNormalizedOffset: CGVector(dx: 0.16, dy: 0.18)).tap()
            checkStart("spotlight", open: open)
        }
    }

    /// The Shortcuts app lists the app's shortcut by itself
    @MainActor func test02StartFromTheShortcutsApp() {
        let shortcuts = XCUIApplication(bundleIdentifier: "com.apple.shortcuts")
        for open in [false, true] {
            leave(open: open)
            shortcuts.launch()
            sleep(5)
            let tile = shortcuts.descendants(matching: .any).matching(NSPredicate(format: "label CONTAINS 'Start stopwatch'")).firstMatch
            // It opens where it was left; the apps stand one level up from the person's own shortcuts
            let ours = shortcuts.descendants(matching: .any).matching(NSPredicate(format: "label CONTAINS 'MySpeedPuzzling'")).firstMatch
            if !tile.exists {
                if !ours.exists { shortcuts.navigationBars.buttons.firstMatch.tap(); sleep(2) }
                ours.tap()
                sleep(3)
            }
            shot("02-shortcuts-\(word(open))")
            guard tile.waitForExistence(timeout: 5) else { return XCTFail("the Shortcuts app shows no shortcut") }
            tile.tap()
            checkStart("shortcuts", open: open)
        }
    }

    /// Adds our control to Control Center, taps it, takes it away again
    @MainActor func test02StartFromControlCenter() {
        let control = springboard.descendants(matching: .any).matching(NSPredicate(format: "label CONTAINS 'Start stopwatch'")).firstMatch
        for open in [false, true] {
            leave(open: open)
            if open { app.activate(); sleep(3) }
            openControlCenter()
            if !control.exists {
                springboard.buttons["Add Controls"].firstMatch.tap()
                sleep(2)
                springboard.buttons.matching(NSPredicate(format: "label CONTAINS 'Add a Control'")).firstMatch.tap()
                sleep(3)
                let field = springboard.searchFields.firstMatch
                field.tap()
                field.typeText("stopwatch")
                sleep(3)
                shot("02-control-gallery")
                guard control.waitForExistence(timeout: 5) else { return XCTFail("the gallery has no control of ours") }
                control.tap()
                sleep(2)
                springboard.coordinate(withNormalizedOffset: CGVector(dx: 0.5, dy: 0.97)).tap()
                sleep(2)
            }
            shot("02-control-\(word(open))")
            control.tap()
            checkStart("control", open: open)
        }
        XCUIDevice.shared.press(.home)
        openControlCenter()
        springboard.buttons["Add Controls"].firstMatch.tap()
        sleep(2)
        // The minus sign at the control's corner has no name
        control.coordinate(withNormalizedOffset: CGVector(dx: 0.1, dy: 0.1)).tap()
        sleep(2)
        shot("02-control-removed")
        XCUIDevice.shared.press(.home)
        XCUIDevice.shared.press(.home)
    }

    /// To the home screen, with the app gone or behind it on its Home
    @MainActor private func leave(open: Bool) {
        if open {
            // Not launched anew when the round before left it running: a restart right behind a start by the system fails at times
            if app.state == .notRunning { app.launch() } else { app.activate() }
            sleep(8)
        } else {
            app.terminate()
        }
        XCUIDevice.shared.press(.home)
        sleep(2)
    }

    private func word(_ open: Bool) -> String { open ? "app-open" : "app-closed" }

    @MainActor private func openControlCenter() {
        let corner = springboard.coordinate(withNormalizedOffset: CGVector(dx: 0.93, dy: 0.005))
        corner.press(forDuration: 0.05, thenDragTo: springboard.coordinate(withNormalizedOffset: CGVector(dx: 0.93, dy: 0.5)))
        sleep(3)
    }

    /// The page that stays runs from the tap on, never 0:00 with "Start". Leaves nothing running
    @MainActor private func checkStart(_ way: String, open: Bool) {
        say("tapped \(way), \(word(open))")
        sleep(12)
        shot("02-page-\(way)-\(word(open))")
        XCTAssertTrue(app.state == .runningForeground, "\(way), \(word(open)): the app is in front")
        guard app.state == .runningForeground else { return }
        XCTAssertTrue(web("Stop").exists, "\(way), \(word(open)): the page that stays runs")
        XCTAssertFalse(web("Start").exists && web("Start").isHittable, "\(way), \(word(open)): never 0:00 with Start")
        if web("Stop").exists { web("Stop").tap(); sleep(3) }
    }

    /// A running game keeps the screen on, also after a lock. The simulator never sleeps, its log tells: WebKit says
    /// `ScreenSleepDisabler::updateState() shouldKeepScreenAwake=1` at the first tap, 0 at the lock, 1 on the way back
    /// (`xcrun simctl spawn <udid> log show --info --debug --predicate 'eventMessage CONTAINS "ScreenSleepDisabler"'`)
    @MainActor func test04AwakeOnPuzzleChess() {
        // A running game is kept again on leaving, so nothing may be kept any more
        open("/en/puzzle-chess", script: "localStorage.removeItem('puzzle-chess-game');Storage.prototype.setItem=function(){}")
        open("/en/puzzle-chess")
        web("Play").tap()
        sleep(3)
        beginTheGame()
        say("the game runs")
        sleep(5)
        shot("04-chess-running")
        lock()
        sleep(3)
        unlock()
        say("back after the lock")
        sleep(3)
        shot("04-chess-after-the-lock")
    }

    /// Blue lays the first piece, amber's tap starts blue's clock
    @MainActor private func beginTheGame() {
        half(0.75).tap()
        sleep(1)
        half(0.3).tap()
    }

    @MainActor func test05ChessLockedFiveMinutesAndLoadedAgain() {
        open("/en/puzzle-chess", script: "localStorage.removeItem('puzzle-chess-game');location.reload()")
        sleep(5)
        let play = web("Play")
        if play.waitForExistence(timeout: 5) { play.tap() }
        sleep(2)
        beginTheGame()
        say("begun")
        sleep(5)
        shot("05-before-lock")
        lock()
        sleep(UInt32(environment["MSP_WALK_LOCKED"] ?? "300") ?? 300)
        unlock()
        sleep(1)
        shot("05-after-lock")
        sleep(3)
        shot("05-after-lock-later")
        app.terminate()
        open("/en/puzzle-chess")
        shot("05-loaded-again")
        sleep(3)
        shot("05-loaded-again-later")
    }

    @MainActor func test09SignOut() {
        openStopwatch(running: true)
        if web("Start").exists { web("Start").tap(); sleep(3) }
        lock()
        shot("09-lock-before")
        unlock()
        app.tabBars.buttons["Me"].tap()
        sleep(4)
        let logOut = app.webViews.descendants(matching: .any).matching(NSPredicate(format: "label IN {'Log out', 'Sign out'}")).firstMatch
        for _ in 0..<8 where !(logOut.exists && logOut.isHittable) { app.webViews.firstMatch.swipeUp() }
        logOut.tap()
        XCTAssertTrue(app.navigationBars.buttons["Sign in"].firstMatch.waitForExistence(timeout: 30), "signed out")
        shot("09-signed-out")
        lock()
        shot("09-lock-signed-out")
        XCTAssertFalse(cardOnTheLockScreen().exists, "gone with the sign-out")
        unlock()
    }

    // MARK: -

    /// Tells what our web view answers to the page's own request
    @MainActor private func openStopwatch(running: Bool = false) {
        open(running ? "/en/stopwatch" : "/en/puzzle-stopwatch/\(puzzle)")
        let any = app.webViews.buttons.matching(NSPredicate(format: "label IN {'Start', 'Stop', 'Continue'}")).firstMatch
        XCTAssertTrue(any.waitForExistence(timeout: 45), "the stopwatch's page")
        sleep(3)
    }

    @MainActor private func open(_ path: String, script: String = "1") {
        app.launchEnvironment = ["MSP_SHOT_TAB": "2", "MSP_SHOT_URL": (environment["MSP_WALK_SITE"] ?? "") + path, "MSP_SHOT_JS": script]
        app.launch()
        sleep(18)
        // With a card up iOS now and then has the app running again before the launch, without what we asked for: still on Home then
        if app.tabBars.buttons["Home"].firstMatch.isSelected {
            say("launched without the page, once more")
            app.terminate()
            sleep(3)
            app.launch()
            sleep(18)
        }
        app.launchEnvironment = [:]
    }

    @MainActor private func web(_ label: String) -> XCUIElement {
        app.webViews.buttons.matching(NSPredicate(format: "label == %@", label)).firstMatch
    }

    @MainActor private func half(_ y: Double) -> XCUICoordinate {
        app.coordinate(withNormalizedOffset: CGVector(dx: 0.5, dy: y))
    }

    @MainActor private func confirm(_ words: [String]) {
        for word in words {
            for button in [app.alerts.buttons[word].firstMatch, app.sheets.buttons[word].firstMatch, app.webViews.buttons[word].firstMatch] where button.exists && button.isHittable {
                button.tap()
                return
            }
        }
        say("nothing to confirm: \(app.webViews.buttons.allElementsBoundByIndex.filter(\.isHittable).map(\.label))")
    }

    @MainActor private func cardOnTheLockScreen() -> XCUIElement {
        springboard.descendants(matching: .any).matching(NSPredicate(format: "label CONTAINS 'Puzzle 1' OR label CONTAINS 'Running' OR label CONTAINS 'Stopped'")).firstMatch
    }

    /// Fails at once with "no card" instead of ten pictures of an empty lock screen
    @MainActor private func requireTheCard() throws {
        guard !cardOnTheLockScreen().waitForExistence(timeout: 3) else { return }
        shot("no-card")
        continueAfterFailure = false
        XCTFail("no card on the lock screen")
    }

    @MainActor private func openIsland() {
        springboard.coordinate(withNormalizedOffset: CGVector(dx: 0.5, dy: 0.03)).press(forDuration: 1.2)
        sleep(2)
    }

    @MainActor private func lock() {
        XCUIDevice.shared.perform(NSSelectorFromString("pressLockButton"))
        sleep(2)
        // The dark screen wakes and stays locked
        XCUIDevice.shared.perform(NSSelectorFromString("pressLockButton"))
        sleep(2)
        for allow in [springboard.buttons["Always Allow"].firstMatch, springboard.buttons["Allow"].firstMatch] where allow.exists {
            shot("asked-to-allow")
            allow.tap()
            sleep(1)
        }
    }

    @MainActor private func unlock() {
        springboard.coordinate(withNormalizedOffset: CGVector(dx: 0.5, dy: 0.995))
            .press(forDuration: 0.05, thenDragTo: springboard.coordinate(withNormalizedOffset: CGVector(dx: 0.5, dy: 0.3)))
        sleep(2)
    }

    @MainActor private func shot(_ name: String) {
        let before = Date()
        let screenshot = XCUIScreen.main.screenshot()
        say("\(name) between \(Self.clock.string(from: before)) and \(Self.clock.string(from: Date()))")
        guard let directory = environment["MSP_WALK_SCREENSHOTS"] else { return }
        try? screenshot.pngRepresentation.write(to: URL(fileURLWithPath: directory).appendingPathComponent("\(name).png"))
    }

    private static let clock: DateFormatter = {
        let formatter = DateFormatter()
        formatter.dateFormat = "HH:mm:ss.SSS"
        return formatter
    }()

    private func say(_ words: String) {
        print("WALK \(Self.clock.string(from: Date())) \(words)")
    }
}
