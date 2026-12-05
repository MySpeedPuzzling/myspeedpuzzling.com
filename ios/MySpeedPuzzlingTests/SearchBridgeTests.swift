import XCTest
@testable import MySpeedPuzzling

/// The native search screen's decisions (SearchComponent.swift, docs/features/site-search.md)
final class SearchBridgeTests: XCTestCase {
    func testTheComponentKeepsItsContractName() {
        XCTAssertEqual(SearchComponent.name, "search")
        XCTAssertEqual(SearchScreen.viewControllerName, "search")
    }

    func testTextTypedBeforeThePageConnectedGoesToThePage() {
        XCTAssertEqual(SearchBridge.onConnect(fieldText: "lighth", pageQuery: ""), .sendToPage("lighth"))
        XCTAssertEqual(SearchBridge.onConnect(fieldText: "lighth", pageQuery: nil), .sendToPage("lighth"))
    }

    func testAPageStartedWithATextFillsAnEmptyField() {
        XCTAssertEqual(SearchBridge.onConnect(fieldText: "", pageQuery: "Ravensburger"), .showInField("Ravensburger"))
    }

    func testNothingToDoWhenBothSayTheSame() {
        XCTAssertNil(SearchBridge.onConnect(fieldText: "", pageQuery: nil))
        XCTAssertNil(SearchBridge.onConnect(fieldText: " sarah ", pageQuery: "sarah"))
    }

    func testAFillChangesTheFieldOnlyWhenItSaysSomethingElse() {
        XCTAssertEqual(SearchBridge.fillText(current: "rav", incoming: "Ravensburger"), "Ravensburger")
        XCTAssertEqual(SearchBridge.fillText(current: "", incoming: "4005556123456"), "4005556123456")
        XCTAssertNil(SearchBridge.fillText(current: "sarah", incoming: " sarah"), "no echo of the field's own text")
    }

    func testLongTextIsCutLikeTheServerCutsIt() {
        let long = String(repeating: "a", count: 150)
        XCTAssertEqual(SearchBridge.normalized(long).count, SearchBridge.maxLength)
        XCTAssertEqual(SearchBridge.normalized("  a \n b  "), "a b")
    }

    func testTheRepliesThePageReads() throws {
        let encoder = JSONEncoder()
        encoder.outputFormatting = .sortedKeys
        XCTAssertEqual(String(decoding: try encoder.encode(SearchBridge.Reply.query("abc")), as: UTF8.self), #"{"action":"query","query":"abc"}"#)
        XCTAssertEqual(String(decoding: try encoder.encode(SearchBridge.Reply.submit("abc")), as: UTF8.self), #"{"action":"submit","query":"abc"}"#)
        XCTAssertEqual(String(decoding: try encoder.encode(SearchBridge.Reply.scan), as: UTF8.self), #"{"action":"scan"}"#)
    }

    func testTheConnectDataThePageSends() throws {
        let json = #"{"placeholder":"Puzzles, players, events, EAN…","scanTitle":"Scan a barcode","scanLocked":true,"query":""}"#
        let data = try JSONDecoder().decode(SearchBridge.ConnectData.self, from: Data(json.utf8))
        XCTAssertEqual(data.scanLocked, true)
        XCTAssertEqual(data.placeholder, "Puzzles, players, events, EAN…")
    }
}
