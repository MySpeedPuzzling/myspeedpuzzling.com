import ActivityKit
@testable import MySpeedPuzzling
import XCTest

/// The lock screen card's contract (docs/features/mobile-apps/lock-screen.md "The contract (v1)")
final class LiveCardTests: XCTestCase {
    static let example = """
    {
      "v": 1,
      "id": "stopwatch-01990000-0000-7000-8000-000000000001",
      "kind": "stopwatch",
      "rev": 3,
      "title": "Autumn Market, 1000 pieces",
      "left": {"label": "Running", "clock": {"mode": "up", "atMs": 1798700000000}},
      "right": {"label": "Your best", "text": "1:21:05"},
      "progress": {"fromMs": 1798700000000, "toMs": 1798704865000},
      "note": null,
      "button": "Open",
      "action": "open",
      "path": "/en/stopwatch/01990000-0000-7000-8000-000000000001",
      "line": {"title": "Autumn Market", "text": "Your best: 1:21:05"},
      "goneAtMs": null
    }
    """

    static func card(_ json: String = example, changing changes: [String: Any] = [:]) throws -> LiveCard {
        var object = try XCTUnwrap(JSONSerialization.jsonObject(with: Data(json.utf8)) as? [String: Any])
        object.merge(changes) { $1 }
        return try JSONDecoder().decode(LiveCard.self, from: JSONSerialization.data(withJSONObject: object))
    }

    func testTheContractsExampleIsRead() throws {
        let card = try Self.card()
        XCTAssertEqual(card.id, "stopwatch-01990000-0000-7000-8000-000000000001")
        XCTAssertEqual(card.kind, "stopwatch")
        XCTAssertEqual(card.rev, 3)
        XCTAssertEqual(card.title, "Autumn Market, 1000 pieces")
        XCTAssertEqual(card.left.clock?.direction, .up)
        XCTAssertEqual(card.left.clock?.range?.lowerBound, Date(timeIntervalSince1970: 1_798_700_000))
        XCTAssertEqual(card.right?.text, "1:21:05")
        XCTAssertEqual(card.progress?.range?.upperBound, Date(timeIntervalSince1970: 1_798_704_865))
        XCTAssertNil(card.note)
        XCTAssertNil(card.goneAt)
        XCTAssertTrue(card.isRunning)
        XCTAssertFalse(card.continues)
    }

    /// What our server sends to start a card: the names are fixed from the first release on
    func testAPushThatStartsACardIsRead() throws {
        let push = """
        {"aps": {"timestamp": 1798700000, "event": "start", "attributes-type": "LiveCardAttributes",
        "attributes": {"id": "round-1", "kind": "round"},
        "alert": {"title": "Your round starts soon", "body": "Table A 14"},
        "content-state": {"v": 1, "id": "round-1", "kind": "round", "rev": 1, "title": "Winter Online Open",
          "left": {"label": "Round 1 starts in", "clock": {"mode": "down", "atMs": 1798700900000}},
          "button": "Get ready", "action": "open", "path": "/en/round/1", "line": {"title": "a", "text": "b"}}}}
        """
        struct Push: Decodable {
            struct Aps: Decodable {
                let type: String
                let attributes: LiveCardAttributes
                let state: LiveCardAttributes.ContentState

                private enum CodingKeys: String, CodingKey { case type = "attributes-type", attributes, state = "content-state" }
            }

            let aps: Aps
        }
        let aps = try JSONDecoder().decode(Push.self, from: Data(push.utf8)).aps
        XCTAssertEqual(aps.type, String(describing: LiveCardAttributes.self))
        XCTAssertEqual(aps.attributes.id, "round-1")
        XCTAssertEqual(aps.attributes.kind, "round")
        XCTAssertEqual(aps.state.left.clock?.direction, .down)
        XCTAssertNil(aps.state.right)
        XCTAssertNil(aps.state.progress)
        XCTAssertNil(aps.state.goneAtMs)
    }

    /// A new word or field of the website must not need a new app
    func testWhatThisAppDoesNotKnowDoesNotBreakTheCard() throws {
        let card = try Self.card(changing: [
            "v": 2, "kind": "team", "action": "cheer", "new": ["a": 1],
            "left": ["label": "Lap", "clock": ["mode": "sideways", "atMs": 1]],
        ])
        XCTAssertEqual(card.kind, "team")
        XCTAssertFalse(card.continues)
        XCTAssertNil(card.left.clock?.range)
    }

    func testACardSurvivesActivityKitsOwnCopy() throws {
        let card = try Self.card(changing: ["note": "12 of 60", "goneAtMs": 1_798_707_200_000])
        XCTAssertEqual(try JSONDecoder().decode(LiveCard.self, from: JSONEncoder().encode(card)), card)
        XCTAssertEqual(card.goneAt, Date(timeIntervalSince1970: 1_798_707_200))
    }

    /// A range that runs backwards ends the process that draws the card
    func testNoRangeRunsBackwards() throws {
        XCTAssertNil(try Self.card(changing: ["progress": ["fromMs": 2000, "toMs": 1000]]).progress?.range)
        XCTAssertNil(try Self.card(changing: ["progress": ["fromMs": 2000, "toMs": 2000]]).progress?.range)
        let over = LiveCardClock(mode: "down", atMs: 1000)
        XCTAssertEqual(over.range?.upperBound, Date(timeIntervalSince1970: 1), "a countdown that is over stands at 0:00")
    }

    func testAClockKeepsRoomForWhatItGrowsTo() {
        let now = Date(timeIntervalSince1970: 1_798_700_000)
        func widest(_ mode: String, _ seconds: Double) -> String {
            LiveCardClock(mode: mode, atMs: now.addingTimeInterval(seconds).milliseconds).widest(at: now)
        }
        XCTAssertEqual(widest("up", 0), "0:00:00")
        XCTAssertEqual(widest("up", -3 * 3600), "00:00:00")
        XCTAssertEqual(widest("down", 750), "00:00")
        XCTAssertEqual(widest("down", 5400), "0:00:00")
        XCTAssertEqual(widest("down", -5), "00:00")
    }

    func testTheSmallestPlacesShowTheClockWhereverItStands() throws {
        let hall = try Self.card(changing: [
            "left": ["label": "Your table", "text": "A 14"],
            "right": ["label": "Round 2 starts in", "clock": ["mode": "down", "atMs": 1_798_700_900_000]],
        ])
        XCTAssertEqual(hall.glance.label, "Round 2 starts in")
        XCTAssertEqual(hall.besideGlance?.text, "A 14")
        let stopped = try Self.card(changing: ["left": ["label": "Paused", "text": "1:16:44"], "progress": NSNull()])
        XCTAssertEqual(stopped.glance.text, "1:16:44")
        XCTAssertFalse(stopped.isRunning)
    }

    func testTheLinksOfACardComeBackAsTheyWere() throws {
        for path in ["/en/stopwatch/1", "/ja/ストップウォッチ/1", "/ja/%E3%82%B9/1?a=b&c=d+e"] {
            let card = try Self.card(changing: ["path": path, "action": "continue"])
            let button = try XCTUnwrap(LiveCardLink(url: XCTUnwrap(LiveCardLink(buttonOf: card).url)))
            XCTAssertEqual(button, LiveCardLink(buttonOf: card))
            XCTAssertTrue(button.continues)
            XCTAssertEqual(button.path, path)
            let whole = try XCTUnwrap(LiveCardLink(url: XCTUnwrap(LiveCardLink(card: card).url)))
            XCTAssertFalse(whole.continues, "a tap beside the button only opens the page")
        }
        for other in ["com.myspeedpuzzling.app:/widget/tab/home", "https://myspeedpuzzling.com/live-card/open?path=/a&id=1&kind=round",
                      "com.myspeedpuzzling.app://x/live-card/open?path=/a&id=1&kind=round", "com.myspeedpuzzling.app:/live-card/open"] {
            XCTAssertNil(LiveCardLink(url: try XCTUnwrap(URL(string: other))), other)
        }
    }

    @MainActor func testACardLeadsOnlyToOurOwnSite() throws {
        let base = try XCTUnwrap(URL(string: "https://myspeedpuzzling.com"))
        XCTAssertEqual(LiveCardPath.url("/en/stopwatch/1", baseURL: base)?.absoluteString, "https://myspeedpuzzling.com/en/stopwatch/1")
        XCTAssertNotNil(LiveCardPath.url("/ja/ストップウォッチ/1", baseURL: base))
        for path in ["//evil.example/a", "https://evil.example", "/\\evil.example", "javascript:alert(1)", ""] {
            XCTAssertNil(LiveCardPath.url(path, baseURL: base), path)
        }
    }

    @MainActor func testTheAppSaysThatItHasCards() {
        XCTAssertEqual(Bundle.main.object(forInfoDictionaryKey: "NSSupportsLiveActivities") as? Bool, true)
        XCTAssertEqual(LiveCardComponent.name, "live-card")
    }
}
