import HotwireNative
import XCTest
@testable import MySpeedPuzzling

final class AppLanguageTests: XCTestCase {
    private var defaults: UserDefaults!
    private let suite = "AppLanguageTests"

    override func setUp() {
        defaults = UserDefaults(suiteName: suite)
        defaults.removePersistentDomain(forName: suite)
    }

    override func tearDown() {
        defaults.removePersistentDomain(forName: suite)
    }

    func testAChoiceIsKeptAndTellsIOSForTheNextStart() {
        XCTAssertTrue(AppLanguage.accept("cs", defaults: defaults, region: "US"))
        XCTAssertEqual(AppLanguage.chosen(defaults: defaults), "cs")
        XCTAssertEqual(defaults.stringArray(forKey: "AppleLanguages"), ["cs-US"])
        XCTAssertFalse(AppLanguage.accept("cs", defaults: defaults, region: "US"), "the same language again changes nothing")
    }

    func testNeverChosenChangesNothing() {
        XCTAssertFalse(AppLanguage.accept(nil, defaults: defaults))
        XCTAssertNil(AppLanguage.chosen(defaults: defaults))
        _ = AppLanguage.accept("de", defaults: defaults, region: nil)
        XCTAssertFalse(AppLanguage.accept(nil, defaults: defaults), "a page after signing out")
        XCTAssertEqual(AppLanguage.chosen(defaults: defaults), "de")
    }

    func testAnUnknownLanguageIsIgnored() {
        XCTAssertFalse(AppLanguage.accept("xx", defaults: defaults))
        XCTAssertNil(AppLanguage.chosen(defaults: defaults))
    }

    func testEveryLanguageHasItsOwnTabLabelsAndQuickActions() {
        XCTAssertEqual(AppLanguage.text("tab.home", language: "cs"), "Domů")
        XCTAssertEqual(AppLanguage.text("tab.home", language: "en"), "Home")
        XCTAssertEqual(AppLanguage.text("Add time", table: "InfoPlist", language: "cs"), "Přidat složení")
        for language in AppLanguage.supported {
            for tab in HotwireTab.all {
                XCTAssertNotEqual(AppLanguage.text("tab.\(tab.name)", language: language), "tab.\(tab.name)", language)
            }
        }
    }

    /// The same words on an iPad: they name "this device"
    func testNoTextCallsTheDeviceAPhone() throws {
        for language in AppLanguage.supported {
            let bundle = try XCTUnwrap(Bundle.main.path(forResource: language, ofType: "lproj").flatMap(Bundle.init(path:)), language)
            for table in ["Localizable", "InfoPlist", "AppShortcuts", "Shortcuts"] {
                guard let url = bundle.url(forResource: table, withExtension: "strings") else { continue }
                let texts = try XCTUnwrap(NSDictionary(contentsOf: url) as? [String: String], "\(language) \(table)")
                for (key, text) in texts {
                    XCTAssertNil(text.range(of: #"\bi?phone|telefon|handy|teléfono|téléphone|電話|スマホ|スマートフォン"#, options: [.regularExpression, .caseInsensitive]), "\(language) \(key): \(text)")
                }
            }
            XCTAssertNotEqual(AppLanguage.text("error.ended.message", language: language), "error.ended.message", language)
        }
    }

    func testEveryQuickActionOpensItsShortcut() {
        for action in QuickActions.all {
            XCTAssertNotNil(IncomingLinks.shortcutURL(type: "com.myspeedpuzzling.app.shortcut.\(action.name)", baseURL: Environment.baseURL), action.name)
        }
    }
}
