import XCTest
@testable import MySpeedPuzzling

/// The one sanitizer of crash and stuck-screen reports (DiagnosticsScrubber, crash-reporting.md "One sanitizer"):
/// nothing that identifies a player, a sign-in or a device ever leaves in a URL, a message or a tag.
final class DiagnosticsScrubberTests: XCTestCase {
    private let uuid = "0191f3a2-7b4c-7d8e-9f01-23456789abcd"
    private let apnsToken = "a3f1c2d4e5b6978812345678901234567890abcdefabcdefabcdef1234567890"

    func testAPageKeepsItsShapeWithoutHostQueryOrIds() {
        XCTAssertEqual(DiagnosticsScrubber.pathTemplate("https://myspeedpuzzling.com/en/puzzle/\(uuid)"), "/en/puzzle/:id")
        XCTAssertEqual(DiagnosticsScrubber.pathTemplate("https://myspeedpuzzling.com/en/puzzle/\(uuid)?return=/en/player/\(uuid)&return_title=Jan#top"), "/en/puzzle/:id")
        XCTAssertEqual(DiagnosticsScrubber.pathTemplate("https://sandbox.myspeedpuzzling.com/native/tab/home"), "/native/tab/home")
        XCTAssertEqual(DiagnosticsScrubber.pathTemplate("https://myspeedpuzzling.com"), "/")
        XCTAssertEqual(DiagnosticsScrubber.pathTemplate("/en/events/world-jigsaw-puzzle-championship/2026"), "/en/events/world-jigsaw-puzzle-championship/:id")
    }

    func testTheSystemBrowserTicketNeverLeaves() {
        let ticket = "kQ3vX9zR2mT8pW4yL6nB1cD5fG7hJ0aE"
        XCTAssertEqual(DiagnosticsScrubber.pathTemplate("https://myspeedpuzzling.com/native/browser/t/\(ticket)"), "/native/browser/t/:id")
        // A ticket of letters only is still an id: too long for a word, or mixed case
        XCTAssertEqual(DiagnosticsScrubber.pathTemplate("/native/browser/t/abcdefghijklmnopqrstuvwxyz"), "/native/browser/t/:id")
        XCTAssertEqual(DiagnosticsScrubber.pathTemplate("/native/browser/t/QwErTy"), "/native/browser/t/:id")
    }

    func testSignInCallbacksLoseTheirToken() {
        XCTAssertEqual(DiagnosticsScrubber.pathTemplate("com.myspeedpuzzling.app:/native-auth?token=eyJhbGciOiJIUzI1NiJ9.abc.def"), "/native-auth")
        XCTAssertEqual(DiagnosticsScrubber.pathTemplate("https://myspeedpuzzling.com/native/auth/callback?token=s3cr3t&state=xyz"), "/native/auth/callback")
        XCTAssertEqual(
            DiagnosticsScrubber.scrubText("cannot open com.myspeedpuzzling.app:/native-auth?token=s3cr3tT0ken in the shell"),
            "cannot open /native-auth in the shell"
        )
    }

    func testCodesHexRunsAndEscapedTextAreIds() {
        XCTAssertEqual(DiagnosticsScrubber.pathTemplate("/g/LXTXPK"), "/g/:id")
        XCTAssertEqual(DiagnosticsScrubber.pathTemplate("/en/photo/deadbeefcafe"), "/en/photo/:id")
        XCTAssertEqual(DiagnosticsScrubber.pathTemplate("/ja/%E3%83%91%E3%82%BA%E3%83%AB"), "/ja/:id")
        XCTAssertEqual(DiagnosticsScrubber.pathTemplate("/en/player/someone@example.com"), "/en/player/:id")
        XCTAssertEqual(DiagnosticsScrubber.pathTemplate("mailto:someone@example.com"), "/:id")
    }

    func testFreeTextLosesEveryUrlEmailAndToken() {
        let text = "visit failed https://myspeedpuzzling.com/en/puzzle/\(uuid)?return=%2Fen%2Fhome for someone@example.com token=\(apnsToken)"
        let scrubbed = DiagnosticsScrubber.scrubText(text)
        XCTAssertEqual(scrubbed, "visit failed /en/puzzle/:id for [email] token=:id")
        XCTAssertFalse(scrubbed.contains("myspeedpuzzling.com"))
    }

    func testABarePathAndAPushTokenInTextAreReplaced() {
        XCTAssertEqual(DiagnosticsScrubber.scrubText("rendered /en/player/\(uuid)?return=/x"), "rendered /en/player/:id")
        XCTAssertEqual(DiagnosticsScrubber.scrubText("device token \(apnsToken) registered"), "device token :id registered")
        XCTAssertEqual(DiagnosticsScrubber.scrubText("id \(uuid.uppercased())"), "id :id")
    }

    func testOrdinaryCrashTextIsLeftAlone() {
        let texts = [
            "*** -[__NSArrayM objectAtIndex:]: index 5 beyond bounds [0 .. 3]",
            "Fatal error: Unexpectedly found nil while unwrapping an Optional value",
            "MySpeedPuzzling/SceneController.swift:123: Fatal error",
            "Error Domain=NSURLErrorDomain Code=-1001 \"The request timed out.\"",
            "App hanging for at least 2000 ms.",
            "1/2 done",
        ]
        for text in texts {
            XCTAssertEqual(DiagnosticsScrubber.scrubText(text), text)
        }
    }

    func testScrubbingTwiceChangesNothing() {
        let inputs = [
            "visit proposed https://myspeedpuzzling.com/en/puzzle/\(uuid)?return=/en/home",
            "com.myspeedpuzzling.app:/native-auth?token=abc123def456",
            "someone@example.com sent \(apnsToken)",
            "/native/browser/t/kQ3vX9zR2mT8pW4yL6nB1cD5fG7hJ0aE",
        ]
        for input in inputs {
            let once = DiagnosticsScrubber.scrubText(input)
            XCTAssertEqual(DiagnosticsScrubber.scrubText(once), once, input)
            let template = DiagnosticsScrubber.pathTemplate(input)
            XCTAssertEqual(DiagnosticsScrubber.pathTemplate(template), template, input)
        }
    }

    func testBreadcrumbDataIsWalkedAndLocationsAreTemplates() {
        let scrubbed = DiagnosticsScrubber.scrubBreadcrumb(category: "visit", type: nil, message: "visit started", data: [
            "url": "https://myspeedpuzzling.com/en/puzzle/\(uuid)?token=x",
            "to": "en/home?return=/secret",
            "nested": ["email": "someone@example.com", "list": ["https://myspeedpuzzling.com/native/browser/t/\(apnsToken)"]],
            "status": 500,
        ])
        XCTAssertEqual(scrubbed?.message, "visit started")
        XCTAssertEqual(scrubbed?.data?["url"] as? String, "/en/puzzle/:id")
        XCTAssertEqual(scrubbed?.data?["to"] as? String, "/en/home")
        XCTAssertEqual(scrubbed?.data?["status"] as? Int, 500)
        let nested = scrubbed?.data?["nested"] as? [String: Any]
        XCTAssertEqual(nested?["email"] as? String, "[email]")
        XCTAssertEqual(nested?["list"] as? [String], ["/native/browser/t/:id"])
    }

    func testNetworkBreadcrumbsAreDropped() {
        XCTAssertNil(DiagnosticsScrubber.scrubBreadcrumb(category: "http", type: "http", message: nil, data: ["url": "https://x"]))
        XCTAssertNil(DiagnosticsScrubber.scrubBreadcrumb(category: "network", type: nil, message: nil, data: nil))
        XCTAssertNotNil(DiagnosticsScrubber.scrubBreadcrumb(category: "app.lifecycle", type: "navigation", message: nil, data: ["state": "foreground"]))
    }

    func testHostsWithoutSchemeEncodedURLsSecretKeysAndCodesAreCut() {
        XCTAssertEqual(DiagnosticsScrubber.scrubText("failed: myspeedpuzzling.com/en/reset-password/a1b2c3d4e5f60718293a4b5c6d7e8f90"), "failed: /en/reset-password/:id")
        XCTAssertEqual(DiagnosticsScrubber.scrubText("open https%3A%2F%2Fmyspeedpuzzling.com%2Fnative%2Fbrowser%2Ft%2Fq8Xk2mZ0"), "open :id")
        XCTAssertEqual(DiagnosticsScrubber.scrubText("pwd=hunter sig=abc otp=xyz token2=abc"), "pwd=:id sig=:id otp=:id token2=:id")
        XCTAssertEqual(DiagnosticsScrubber.scrubText("code 482913"), "code :id")
        XCTAssertEqual(DiagnosticsScrubber.scrubText("?code=482913&x=1"), "?code=:id&x=1")
        XCTAssertEqual(DiagnosticsScrubber.scrubText("Code=-1001 Code=42"), "Code=-1001 Code=42")
        XCTAssertEqual(DiagnosticsScrubber.scrubText("errorCode: -1009"), "errorCode: -1009")
        XCTAssertEqual(DiagnosticsScrubber.scrubData(["someone@example.com": "x"]).keys.first, "[email]")
    }
}
