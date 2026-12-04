import UserNotifications
import XCTest
@testable import MySpeedPuzzling

/// Review R1-9: a push for the conversation on screen shows nothing; everything else shows the banner as before.
final class PushPresentationTests: XCTestCase {
    private let conversation = "018d000e-0000-0000-0000-000000000001"

    func testAChatMessageForTheConversationOnScreenIsSilent() {
        let page = URL(string: "https://myspeedpuzzling.com/en/messages/\(conversation)")!
        XCTAssertEqual(PushPresentation.options(category: "messages", path: "/en/messages/\(conversation)", visiblePage: page), [])
    }

    func testTheLocaleOfThePushAndThePageMayDiffer() {
        let page = URL(string: "https://myspeedpuzzling.com/cs/messages/\(conversation.uppercased())?x=1")!
        XCTAssertEqual(PushPresentation.options(category: "messages", path: "/en/messages/\(conversation)", visiblePage: page), [])
    }

    func testAnotherConversationOrPageOrCategoryShowsTheBanner() {
        let other = URL(string: "https://myspeedpuzzling.com/en/messages/018d000e-0000-0000-0000-000000000003")!
        let list = URL(string: "https://myspeedpuzzling.com/en/messages")!
        XCTAssertEqual(PushPresentation.options(category: "messages", path: "/en/messages/\(conversation)", visiblePage: other), PushPresentation.full)
        XCTAssertEqual(PushPresentation.options(category: "messages", path: "/en/messages/\(conversation)", visiblePage: list), PushPresentation.full)
        // A sheet over the page / app not active
        XCTAssertEqual(PushPresentation.options(category: "messages", path: "/en/messages/\(conversation)", visiblePage: nil), PushPresentation.full)
        // Not a chat message (e.g. a notification whose path is a page on screen)
        let puzzle = URL(string: "https://myspeedpuzzling.com/en/puzzle/\(conversation)")!
        XCTAssertEqual(PushPresentation.options(category: "catalogue", path: "/en/puzzle/\(conversation)", visiblePage: puzzle), PushPresentation.full)
        XCTAssertEqual(PushPresentation.options(category: nil, path: "/en/messages/\(conversation)", visiblePage: URL(string: "https://myspeedpuzzling.com/en/messages/\(conversation)")!), PushPresentation.full)
    }

    func testOnlyTheConversationRouteHasAnId() {
        XCTAssertEqual(PushPresentation.conversationId(inPath: "/de/messages/abc"), "abc")
        XCTAssertNil(PushPresentation.conversationId(inPath: "/en/messages"))
        XCTAssertNil(PushPresentation.conversationId(inPath: "/en/messages/abc/report"))
        XCTAssertNil(PushPresentation.conversationId(inPath: "/en/notifications"))
        XCTAssertNil(PushPresentation.conversationId(inPath: "/messages/abc/x"))
    }
}
