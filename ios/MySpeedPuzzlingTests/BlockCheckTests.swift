import HotwireNative
import XCTest
@testable import MySpeedPuzzling

/// The blocked check (BlockCheck.swift, docs/features/mobile-apps/native-chrome.md "Blocked by the site's protection").
/// Bodies are shaped like the pages each layer answers with; reasons are made up - the shell never knows the real ones.
final class BlockCheckTests: XCTestCase {
    private let sitePage = """
        <!DOCTYPE html><html><head><meta name="turbo-cache-control" content="no-cache"></head>
        <body><h1>You do not have access</h1></body></html>
        """
    private let banPage = """
        <!DOCTYPE html><html lang="en"><head><style>.ip{font:15px/1.4 ui-monospace}:root{--x:#fe696a}</style></head>
        <body><h1>Sorry - your connection was blocked</h1><span class="ip">203.0.113.7</span>
        <a href="mailto:support@myspeedpuzzling.com?subject=Blocked">support@myspeedpuzzling.com</a></body></html>
        """
    private let captchaPage = """
        <!DOCTYPE html><html lang="en"><head><style>body{font-size:15px;line-height:1.6}</style></head><body>
        <h1>Sorry to bother you!</h1><form action="" method="POST" id="captcha-form">
        <div class="cf-turnstile" data-sitekey="0x0000" data-callback="captchaCallback"></div></form>
        <script src="https://challenges.cloudflare.com/turnstile/v0/api.js" async defer></script></body></html>
        """
    private let botPage = """
        <!DOCTYPE html><html><body><h1>Quick check</h1>%@
        <details><summary>Details</summary><div><span>Reason:</span> made up</div><div><span>IP:</span> 2001:db8::42</div></details>
        </body></html>
        """

    // MARK: When to check

    func testOnlyARefusalOrAPageWithoutTurboIsChecked() {
        XCTAssertTrue(BlockClassifier.shouldProbe(statusCode: 403, turboMissing: false))
        XCTAssertTrue(BlockClassifier.shouldProbe(statusCode: 401, turboMissing: false))
        XCTAssertTrue(BlockClassifier.shouldProbe(statusCode: nil, turboMissing: true))
        XCTAssertFalse(BlockClassifier.shouldProbe(statusCode: 404, turboMissing: false))
        XCTAssertFalse(BlockClassifier.shouldProbe(statusCode: 500, turboMissing: false))
        // A slow server (native_visit_limit.js): not one more request for the page
        XCTAssertFalse(BlockClassifier.shouldProbe(statusCode: 599, turboMissing: false))
        XCTAssertNil(BlockClassifier.limitReport(statusCode: 599))
        XCTAssertFalse(BlockClassifier.shouldProbe(statusCode: nil, turboMissing: false))
        // A limit says so by itself - another request would only add to it
        XCTAssertFalse(BlockClassifier.shouldProbe(statusCode: 429, turboMissing: false))
        XCTAssertEqual(BlockClassifier.limitReport(statusCode: 429)?.kind, .limited)
        XCTAssertNil(BlockClassifier.limitReport(statusCode: 403))
    }

    func testAPageWithoutTurboIsRecognised() {
        // Hotwire's own timeout reports "not ready" first - only the first error screen of a page is shown
        XCTAssertTrue(HotwireNativeError.load(.notPresent).isTurboMissing)
        XCTAssertTrue(HotwireNativeError.load(.notReady).isTurboMissing)
        XCTAssertFalse(HotwireNativeError.load(.contentTypeMismatch).isTurboMissing)
        XCTAssertFalse(HotwireNativeError.http(HTTPError(statusCode: 404)!).isTurboMissing)
    }

    // MARK: Edge ban (CrowdSec)

    func testTheEdgeBanPageIsABanWithItsAddress() {
        let report = BlockClassifier.classify(status: 403, headers: ["content-type": "text/html"], body: banPage)
        XCTAssertEqual(report, BlockReport(kind: .banned, reason: nil, ip: "203.0.113.7", status: 403))
    }

    func testTheRemediationHeaderDecidesBeforeThePage() {
        XCTAssertEqual(BlockClassifier.classify(status: 403, headers: ["x-msp-remediation": "ban"], body: "")?.kind, .banned)
        XCTAssertEqual(BlockClassifier.classify(status: 200, headers: ["x-msp-remediation": "captcha"], body: "")?.kind, .captcha)
        // After a solve the bouncer redirects with "solved-captcha": that is not a block
        XCTAssertNil(BlockClassifier.classify(status: 302, headers: ["x-msp-remediation": "solved-captcha"], body: ""))
    }

    // MARK: Edge check page (CrowdSec captcha, HTTP 200)

    func testTheCheckPageIsACaptchaAndCanBeVerified() {
        let report = BlockClassifier.classify(status: 200, headers: [:], body: captchaPage)
        XCTAssertEqual(report?.kind, .captcha)
        XCTAssertNil(report?.ip)
        XCTAssertTrue(report?.kind.canVerify ?? false)
    }

    func testASitePageWithATurnstileFormIsNotACaptcha() {
        let newsletter = sitePage.replacingOccurrences(of: "</body>", with: "<div class=\"cf-turnstile\"></div></body>")
        XCTAssertNil(BlockClassifier.classify(status: 200, headers: [:], body: newsletter))
    }

    // MARK: The site's bot protection (X-Blocked-Reason)

    func testABotProtectionPageWithAWidgetIsAChallenge() {
        let body = String(format: botPage, "<div class=\"cf-turnstile\" data-sitekey=\"x\"></div>")
        let report = BlockClassifier.classify(status: 403, headers: ["x-blocked-reason": "made_up_reason"], body: body)
        XCTAssertEqual(report, BlockReport(kind: .challenge, reason: "made_up_reason", ip: "2001:db8::42", status: 403))
    }

    func testABotProtectionPageWithoutAWidgetIsABlock() {
        let body = String(format: botPage, "")
        let report = BlockClassifier.classify(status: 403, headers: ["x-blocked-reason": "another_one"], body: body)
        XCTAssertEqual(report?.kind, .blocked)
        XCTAssertFalse(report?.kind.canVerify ?? true)
        XCTAssertEqual(report?.reason, "another_one")
    }

    func testABotProtectionLimitIsALimit() {
        let report = BlockClassifier.classify(status: 429, headers: ["x-blocked-reason": "made_up_limit"], body: String(format: botPage, ""))
        XCTAssertEqual(report?.kind, .limited)
        XCTAssertEqual(report?.reason, "made_up_limit")
    }

    func testAReasonThatIsNotAShortTokenIsDropped() {
        let report = BlockClassifier.classify(status: 403, headers: ["x-blocked-reason": "<script>alert(1)</script>"], body: "")
        XCTAssertEqual(report?.kind, .blocked)
        XCTAssertNil(report?.reason)
    }

    // MARK: Not a block

    func testTheSitesOwnRefusalStaysNotAvailable() {
        XCTAssertNil(BlockClassifier.classify(status: 403, headers: ["content-type": "text/html"], body: sitePage))
    }

    func testAPageThatLoadsFineIsNotABlock() {
        XCTAssertNil(BlockClassifier.classify(status: 200, headers: [:], body: sitePage))
        XCTAssertNil(BlockClassifier.classify(status: 302, headers: ["location": "/en/"], body: ""))
        XCTAssertNil(BlockClassifier.classify(status: 403, headers: [:], body: "Forbidden"))
    }

    func testAPlainLimitFromTheEdgeIsALimit() {
        XCTAssertEqual(BlockClassifier.classify(status: 429, headers: [:], body: "Too Many Requests")?.kind, .limited)
    }

    // MARK: Address

    func testTheAddressComesOnlyFromTheVisibleText() {
        XCTAssertNil(BlockClassifier.publicAddress(inPage: "<style>a{color:#1.2.3.4}</style><p>No address here 12:30:45</p>"))
        XCTAssertNil(BlockClassifier.publicAddress(inPage: "<p>999.1.1.1</p>"))
        XCTAssertEqual(BlockClassifier.publicAddress(inPage: "<p>IP: <b>198.51.100.23</b></p>"), "198.51.100.23")
        XCTAssertEqual(BlockClassifier.publicAddress(inPage: "<p>2001:DB8:0:0::1</p>"), "2001:db8:0:0::1")
    }

    // MARK: The extra request

    func testTheCheckAsksForThePageWithoutItsQuery() {
        let base = URL(string: "https://myspeedpuzzling.com")!
        XCTAssertEqual(
            BlockClassifier.probeURL(for: URL(string: "https://myspeedpuzzling.com/en/login-link?token=secret#x"), baseURL: base),
            URL(string: "https://myspeedpuzzling.com/en/login-link")
        )
        XCTAssertEqual(BlockClassifier.probeURL(for: URL(string: "https://example.com/x"), baseURL: base), base)
        XCTAssertEqual(BlockClassifier.probeURL(for: nil, baseURL: base), base)
    }

    func testCookiesGoOnlyToTheSite() {
        let url = URL(string: "https://myspeedpuzzling.com/en/puzzles")!
        let own = HTTPCookie(properties: [.domain: "myspeedpuzzling.com", .path: "/", .name: "a", .value: "1", .secure: "TRUE"])!
        let other = HTTPCookie(properties: [.domain: "example.com", .path: "/", .name: "b", .value: "2"])!
        let expired = HTTPCookie(properties: [.domain: ".myspeedpuzzling.com", .path: "/", .name: "c", .value: "3", .expires: Date(timeIntervalSinceNow: -60)])!
        XCTAssertTrue(BlockProbe.cookie(own, matches: url))
        XCTAssertFalse(BlockProbe.cookie(other, matches: url))
        XCTAssertFalse(BlockProbe.cookie(expired, matches: url))
        XCTAssertFalse(BlockProbe.cookie(own, matches: URL(string: "http://myspeedpuzzling.com/")!))
    }

    func testAcceptLanguageListsTheDevicesLanguages() {
        XCTAssertEqual(BlockProbe.acceptLanguage(["cs-CZ", "en-US"]), "cs-CZ, en-US;q=0.9")
        XCTAssertEqual(BlockProbe.acceptLanguage([]), "en")
    }

    // MARK: Support mail

    func testTheMailCarriesTheDetailsEncodedForMailto() {
        let report = BlockReport(kind: .captcha, reason: nil, ip: nil, status: 200)
        let details = SupportMail.details(
            report: report, pageURL: URL(string: "https://myspeedpuzzling.com/en/puzzles?q=1"),
            platform: "iOS", appVersion: "1.0.0 (1145)", now: Date(timeIntervalSince1970: 0)
        )
        XCTAssertEqual(details, "App: iOS 1.0.0 (1145)\nBlock: captcha\nStatus: 200\nPage: /en/puzzles\nTime: 1970-01-01T00:00:00Z")

        let url = SupportMail.url(subject: "Blocked app", intro: "Hi & thanks", details: "IP: 1.2.3.4")!.absoluteString
        XCTAssertTrue(url.hasPrefix("mailto:support@myspeedpuzzling.com?subject=Blocked%20app&body="))
        XCTAssertTrue(url.contains("Hi%20%26%20thanks%0A%0AIP%3A%201.2.3.4"))
        XCTAssertFalse(url.contains("+"))
    }

    func testTheMailNeverCarriesALinksSecret() {
        XCTAssertEqual(SupportMail.redactedPath("/en/compete/AbC123xyz"), "/en/compete/…")
        XCTAssertEqual(SupportMail.redactedPath("/compete/AbC123xyz/round/2"), "/compete/…/…/…")
        XCTAssertEqual(SupportMail.redactedPath("/cs/soutezit/AbC123xyz"), "/cs/soutezit/…")
        XCTAssertEqual(SupportMail.redactedPath("/en/claim/k3y"), "/en/claim/…")
        XCTAssertEqual(SupportMail.redactedPath("/display/abc"), "/display/…")
        XCTAssertEqual(SupportMail.redactedPath("/en/puzzle/018d0003-0000-0000-0000-000000000001"), "/en/puzzle/…")
        XCTAssertEqual(SupportMail.redactedPath("/en/x/aB3_dE5-gH7iJ9kL1mN3"), "/en/x/…")
        XCTAssertEqual(SupportMail.redactedPath("/en/puzzles"), "/en/puzzles")
        XCTAssertEqual(SupportMail.redactedPath("/native/tab/home"), "/native/tab/home")

        let details = SupportMail.details(
            report: nil, pageURL: URL(string: "https://myspeedpuzzling.com/en/compete/S3cretT0ken?x=1"),
            platform: "iOS", appVersion: "1", now: Date(timeIntervalSince1970: 0)
        )
        XCTAssertTrue(details.contains("Page: /en/compete/…"))
        XCTAssertFalse(details.contains("S3cretT0ken"))
    }

    // MARK: Verify

    func testVerifyStaysOnTheSite() {
        let site = URL(string: "https://myspeedpuzzling.com")!
        XCTAssertTrue(VerifyPolicy.staysInside(URL(string: "https://myspeedpuzzling.com/en/puzzles"), siteURL: site))
        XCTAssertTrue(VerifyPolicy.staysInside(URL(string: "about:blank"), siteURL: site))
        XCTAssertFalse(VerifyPolicy.staysInside(URL(string: "https://evil.example/"), siteURL: site))
        XCTAssertFalse(VerifyPolicy.staysInside(URL(string: "mailto:support@myspeedpuzzling.com"), siteURL: site))
        XCTAssertFalse(VerifyPolicy.staysInside(URL(string: "http://myspeedpuzzling.com/"), siteURL: site))
    }

    // MARK: A page without Turbo fails at once

    func testHotwiresScriptStillHasTheFailureTheHintCalls() throws {
        let bundles = Bundle.allBundles + Bundle.allFrameworks
        let nested = bundles.flatMap { bundle in
            (bundle.urls(forResourcesWithExtension: "bundle", subdirectory: nil) ?? []).compactMap(Bundle.init(url:))
        }
        let script = try XCTUnwrap((bundles + nested).lazy.compactMap { $0.url(forResource: "turbo", withExtension: "js") }.first)
        let source = try String(contentsOf: script, encoding: .utf8)
        XCTAssertTrue(source.contains("pageLoadFailed()"), "Hotwire's turbo.js no longer has pageLoadFailed - TurboLessPage")
        XCTAssertTrue(source.contains("window.turboNative = new TurboNative()"))
        XCTAssertTrue(TurboLessPage.source.contains("window.turboNative.pageLoadFailed()"))
        XCTAssertTrue(TurboLessPage.source.contains("meta[name=\"turbo-cache-control\"]"))
    }

    func testTheBlockedScreenHasATextForEveryKind() {
        for kind in [BlockKind.captcha, .challenge, .banned, .blocked, .limited] {
            XCTAssertTrue(ErrorScreen.messageKey(kind).hasPrefix("blocked."))
        }
        XCTAssertTrue(BlockKind.challenge.canVerify)
        XCTAssertFalse(BlockKind.banned.canVerify)
        XCTAssertFalse(BlockKind.limited.canVerify)
    }
}
