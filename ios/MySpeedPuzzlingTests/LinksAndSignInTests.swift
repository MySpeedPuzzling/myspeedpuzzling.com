import AuthenticationServices
import XCTest
@testable import MySpeedPuzzling

/// The pure helpers of links, quick actions and the social sign-in (docs/features/mobile-apps/links-and-quick-actions.md,
/// social-sign-in.md) - the same cases as Android's IncomingLinksTest and SocialSignInUrlsTest.
@MainActor
final class LinksAndSignInTests: XCTestCase {
    private let id = "018f0d2c-6a4e-7b3c-9d2e-1f2a3b4c5d6e"
    private let production = URL(string: "https://myspeedpuzzling.com")!
    private let local = URL(string: "http://localhost:8080")!

    func testALinkOpensTheSamePathOnTheAppsOwnSite() {
        XCTAssertEqual(
            IncomingLinks.appURL(for: URL(string: "https://myspeedpuzzling.com/en/puzzle/\(id)?return=%2Fen%2Fhub#top")!, linkHost: "myspeedpuzzling.com", baseURL: local),
            URL(string: "http://localhost:8080/en/puzzle/\(id)?return=%2Fen%2Fhub")
        )
        XCTAssertEqual(
            IncomingLinks.appURL(for: URL(string: "https://myspeedpuzzling.com/ja/%E3%83%91%E3%82%BA%E3%83%AB/\(id)")!, linkHost: "myspeedpuzzling.com", baseURL: production),
            URL(string: "https://myspeedpuzzling.com/ja/%E3%83%91%E3%82%BA%E3%83%AB/\(id)")
        )
    }

    func testForeignHostsSchemesAndTheAppsMachineryAreNotOpened() {
        for link in [
            "https://evil.example.com/en/puzzle/\(id)",
            "http://myspeedpuzzling.com/en/puzzle/\(id)",
            "https://myspeedpuzzling.com/native/auth/callback?token=x",
            "https://myspeedpuzzling.com/native/tab/home",
        ] {
            XCTAssertNil(IncomingLinks.appURL(for: URL(string: link)!, linkHost: "myspeedpuzzling.com", baseURL: production), link)
        }
    }

    func testASignInLinkNeverTravelsToAnotherHost() {
        let link = URL(string: "https://myspeedpuzzling.com/login-link/check?user=u&expires=1&hash=h")!
        XCTAssertNil(IncomingLinks.appURL(for: link, linkHost: "myspeedpuzzling.com", baseURL: local))
        XCTAssertNotNil(IncomingLinks.appURL(for: link, linkHost: "myspeedpuzzling.com", baseURL: production))
    }

    func testAConfirmationOrResetLinkNeverTravelsToAnotherHost() {
        for link in [
            "https://myspeedpuzzling.com/verify-email?token=abc.def",
            "https://myspeedpuzzling.com/password-reset/\(String(repeating: "a", count: 64))",
            "https://myspeedpuzzling.com/delete-account/\(String(repeating: "a", count: 64))",
            "https://myspeedpuzzling.com/s/\(String(repeating: "a", count: 32))",
        ] {
            XCTAssertNil(IncomingLinks.appURL(for: URL(string: link)!, linkHost: "myspeedpuzzling.com", baseURL: local), link)
            XCTAssertEqual(IncomingLinks.appURL(for: URL(string: link)!, linkHost: "myspeedpuzzling.com", baseURL: production), URL(string: link), link)
        }
    }

    func testOnlyTheFourQuickActionsExist() {
        XCTAssertEqual(
            IncomingLinks.shortcutURL(type: "com.myspeedpuzzling.app.shortcut.scan", baseURL: production),
            URL(string: "https://myspeedpuzzling.com/native/shortcut/scan")
        )
        XCTAssertNil(IncomingLinks.shortcutURL(type: "com.myspeedpuzzling.app.shortcut.membership", baseURL: production))
        XCTAssertNil(IncomingLinks.shortcutURL(type: "com.example.shortcut.scan", baseURL: production))
    }

    func testTheQuickAddWidgetOpensOnlyItsThreeQuickActions() {
        for name in ["add", "stopwatch", "scan"] {
            XCTAssertEqual(
                WidgetLink.shortcutURL(for: URL(string: "com.myspeedpuzzling.app:/widget/shortcut/\(name)")!, baseURL: production),
                URL(string: "https://myspeedpuzzling.com/native/shortcut/\(name)"),
                name
            )
        }
        for link in [
            "com.myspeedpuzzling.app:/widget/shortcut/search",
            "com.myspeedpuzzling.app:/widget/shortcut/membership",
            "com.myspeedpuzzling.app:/widget/shortcut/..%2Fmembership",
            "com.myspeedpuzzling.app:/widget/shortcut/add/extra",
            "com.myspeedpuzzling.app:/widget/shortcut",
            "com.myspeedpuzzling.app://widget/shortcut/add",
            "com.example.app:/widget/shortcut/add",
            "https://myspeedpuzzling.com/widget/shortcut/add",
        ] {
            XCTAssertNil(WidgetLink.shortcutURL(for: URL(string: link)!, baseURL: production), link)
        }
        // The community widget's tab links stay what they were and are no quick action
        XCTAssertEqual(WidgetLink.tab(for: URL(string: "com.myspeedpuzzling.app:/widget/tab/community")!), "community")
        XCTAssertNil(WidgetLink.shortcut(for: URL(string: "com.myspeedpuzzling.app:/widget/tab/community")!))
    }

    func testTheHttpsCallbackOnlyWhenAskedForAndOnAnHttpsSite() {
        XCTAssertEqual(SocialSignInComponent.httpsCallbackHost(requested: "https", baseURL: production), "myspeedpuzzling.com")
        XCTAssertNil(SocialSignInComponent.httpsCallbackHost(requested: "scheme", baseURL: production))
        XCTAssertNil(SocialSignInComponent.httpsCallbackHost(requested: nil, baseURL: production))
        XCTAssertNil(SocialSignInComponent.httpsCallbackHost(requested: "https", baseURL: local))
    }

    func testTheStartUrlIsBuiltFromValidatedPartsOnly() {
        let challenge = String(repeating: "A", count: 43)
        XCTAssertEqual(
            SocialSignInComponent.startURL(baseURL: production, provider: "google", challenge: challenge, returnPath: "/en/marketplace", httpsCallback: true),
            URL(string: "https://myspeedpuzzling.com/native/auth/google/start?challenge=\(challenge)&return=/en/marketplace&callback=https")
        )
        XCTAssertNil(SocialSignInComponent.startURL(baseURL: production, provider: "evil.example.com", challenge: challenge, returnPath: nil))
        XCTAssertNil(SocialSignInComponent.startURL(baseURL: production, provider: "google", challenge: "short", returnPath: nil))
        XCTAssertEqual(
            SocialSignInComponent.startURL(baseURL: production, provider: "apple", challenge: challenge, returnPath: "//evil.example.com"),
            URL(string: "https://myspeedpuzzling.com/native/auth/apple/start?challenge=\(challenge)")
        )
    }

    /// Review B1: a missing association ends as canceledLogin - at once, with a reason - and must fall back
    func testAMissingAssociationFallsBackAndARealCancelDoesNot() {
        let associationMissing = NSError(
            domain: ASWebAuthenticationSessionErrorDomain,
            code: ASWebAuthenticationSessionError.canceledLogin.rawValue,
            userInfo: [NSLocalizedFailureReasonErrorKey: "Application with identifier X is not associated with domain myspeedpuzzling.com"]
        )
        XCTAssertEqual(SocialSignInComponent.outcomeOfFailedHttpsAttempt(error: associationMissing, elapsed: 5), .retryWithScheme)

        let instantCancel = NSError(domain: ASWebAuthenticationSessionErrorDomain, code: ASWebAuthenticationSessionError.canceledLogin.rawValue)
        XCTAssertEqual(SocialSignInComponent.outcomeOfFailedHttpsAttempt(error: instantCancel, elapsed: 0.2), .retryWithScheme)

        XCTAssertEqual(SocialSignInComponent.outcomeOfFailedHttpsAttempt(error: instantCancel, elapsed: 8), .cancelled)

        let other = NSError(domain: ASWebAuthenticationSessionErrorDomain, code: ASWebAuthenticationSessionError.presentationContextInvalid.rawValue)
        XCTAssertEqual(SocialSignInComponent.outcomeOfFailedHttpsAttempt(error: other, elapsed: 8), .retryWithScheme)
    }

    func testTheCallbackPassesOnOnlyAWellFormedTokenOrCode() {
        let token = String(repeating: "a", count: 64)
        XCTAssertEqual(SocialSignInComponent.reply(for: URL(string: "https://myspeedpuzzling.com/native/auth/callback?token=\(token)")!), .init(token: token))
        XCTAssertEqual(SocialSignInComponent.reply(for: URL(string: "com.myspeedpuzzling.app:/native-auth?error=provider_cancelled")!), .init(error: "provider_cancelled"))
        XCTAssertEqual(SocialSignInComponent.reply(for: URL(string: "com.myspeedpuzzling.app:/native-auth?error=%3Cscript%3E")!), .init(error: "provider_error"))
    }

    /// Review R3-2: a cancelled https sheet switches the run to the custom scheme only while the server still accepts it
    func testACancelLatchesTheSchemeOnlyWhereTheServerStillHasTheFallback() {
        XCTAssertTrue(SocialSignInComponent.latchesAfterCancel(schemeFallback: true))
        // An older page (no field) keeps the latch as before
        XCTAssertTrue(SocialSignInComponent.latchesAfterCancel(schemeFallback: nil))
        XCTAssertFalse(SocialSignInComponent.latchesAfterCancel(schemeFallback: false))
    }

    func testWithTheFallbackOffTheNextStartStillTriesHttps() {
        let host = { (latched: Bool, fallback: Bool?) in
            SocialSignInComponent.callbackHost(requested: "https", schemeFallback: fallback, latched: latched, baseURL: self.production)
        }
        XCTAssertEqual(host(false, false), "myspeedpuzzling.com")
        XCTAssertEqual(host(true, false), "myspeedpuzzling.com", "a latch from earlier in the run must not lead to the refusal page")
        XCTAssertNil(host(true, true))
        XCTAssertNil(host(true, nil))
        XCTAssertEqual(host(false, nil), "myspeedpuzzling.com")
        // The page asks for the scheme: the scheme
        XCTAssertNil(SocialSignInComponent.callbackHost(requested: "scheme", schemeFallback: false, latched: false, baseURL: production))
    }

    func testTheStartMessageReadsSchemeFallbackWhenPresent() throws {
        let decode = { (json: String) in try JSONDecoder().decode(SocialSignInComponent.StartData.self, from: Data(json.utf8)) }
        XCTAssertEqual(try decode(#"{"provider":"google","challenge":"c","callback":"https","schemeFallback":false}"#).schemeFallback, false)
        XCTAssertNil(try decode(#"{"provider":"google","challenge":"c","callback":"https"}"#).schemeFallback)
    }
}
