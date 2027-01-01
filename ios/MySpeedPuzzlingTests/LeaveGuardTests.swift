@testable import MySpeedPuzzling
import XCTest

/// Back over text that is not saved (LeaveGuardComponent.swift; native-chrome.md "Back over unsaved text"): the same
/// table as Android's LeaveGuardTest
final class LeaveGuardTests: XCTestCase {
    func testOnlyAHeldPageIsAsked() {
        var state = LeaveGuardState()
        XCTAssertNil(state.ask())
        state.held = true
        XCTAssertNotNil(state.ask())
    }

    /// Puzzle chess over the whole screen: the ✕ closed it with the clocks running, only Back asked
    func testTheFirstPageOfASheetIsLeftByItsClose() {
        XCTAssertEqual(LeaveGuardState.way(screens: 1, isPresented: true), .close)
        XCTAssertEqual(LeaveGuardState.way(screens: 2, isPresented: true), .back)
        XCTAssertEqual(LeaveGuardState.way(screens: 2, isPresented: false), .back)
        XCTAssertNil(LeaveGuardState.way(screens: 1, isPresented: false))
    }

    func testAPageThatDoesNotAnswerIsLeft() throws {
        var state = LeaveGuardState()
        state.held = true
        let question = try XCTUnwrap(state.ask())
        XCTAssertNil(state.ask(), "a second Back waits with the first")
        XCTAssertTrue(state.isUnanswered(question))
    }

    func testAnAnsweredQuestionStaysWithThePage() throws {
        var state = LeaveGuardState()
        state.held = true
        let first = try XCTUnwrap(state.ask())
        state.answered()
        XCTAssertFalse(state.isUnanswered(first))
        // "Keep editing", Back again: a question of its own, the first one's time means nothing to it
        let second = try XCTUnwrap(state.ask())
        XCTAssertFalse(state.isUnanswered(first))
        XCTAssertTrue(state.isUnanswered(second))
    }

    func testASavedPageIsNotLeftByItself() throws {
        var state = LeaveGuardState()
        state.held = true
        let question = try XCTUnwrap(state.ask())
        state.held = false
        XCTAssertFalse(state.isUnanswered(question))
        XCTAssertFalse(state.giveUp(question))
        // The question did not stay: the next Back over new text asks again
        state.held = true
        XCTAssertNotNil(state.ask())
    }

    func testAQuestionNobodyAnsweredIsGivenUpOnce() throws {
        var state = LeaveGuardState()
        state.held = true
        let question = try XCTUnwrap(state.ask())
        XCTAssertTrue(state.giveUp(question))
        XCTAssertFalse(state.giveUp(question))
        XCTAssertNotNil(state.ask())
    }
}
