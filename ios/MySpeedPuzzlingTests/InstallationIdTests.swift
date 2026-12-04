import XCTest
@testable import MySpeedPuzzling

/// Review R3-9: the push installation id moves from UserDefaults (backed up, restored to other phones) to the Keychain
/// (this device only), once, without ever minting a new id over one that may be there.
final class InstallationIdTests: XCTestCase {
    private final class FakeKeychain: InstallationId.Store {
        var value: String?
        var readFails = false
        var addFails = false
        var adds = 0

        func read() -> InstallationId.Read {
            if readFails { return .failed }
            return value.map { .found($0) } ?? .notFound
        }

        func add(_ value: String) -> Bool {
            adds += 1
            if addFails { return false }
            self.value = value
            return true
        }
    }

    private let key = "msp.push.installationId"
    private var defaults: UserDefaults!

    override func setUp() {
        super.setUp()
        defaults = UserDefaults(suiteName: "InstallationIdTests-\(UUID().uuidString)")
    }

    func testTheExistingIdMovesToTheKeychainOnceAndLeavesUserDefaults() {
        defaults.set("old-id", forKey: key)
        let keychain = FakeKeychain()

        let first = InstallationId.resolve(keychain: keychain, defaults: defaults, legacyKey: key) { "new" }
        XCTAssertEqual(first.id, "old-id")
        XCTAssertTrue(first.settled)
        XCTAssertEqual(keychain.value, "old-id")
        XCTAssertNil(defaults.string(forKey: key))

        let second = InstallationId.resolve(keychain: keychain, defaults: defaults, legacyKey: key) { "new" }
        XCTAssertEqual(second.id, "old-id")
        XCTAssertEqual(keychain.adds, 1)
    }

    func testAFreshInstallMintsOneIdIntoTheKeychain() {
        let keychain = FakeKeychain()
        let resolved = InstallationId.resolve(keychain: keychain, defaults: defaults, legacyKey: key) { "minted" }
        XCTAssertEqual(resolved.id, "minted")
        XCTAssertEqual(keychain.value, "minted")
        XCTAssertNil(defaults.string(forKey: key))
    }

    func testTheKeychainWinsOverALeftoverUserDefaultsValue() {
        defaults.set("restored-from-another-phone", forKey: key)
        let keychain = FakeKeychain()
        keychain.value = "this-phone"
        XCTAssertEqual(InstallationId.resolve(keychain: keychain, defaults: defaults, legacyKey: key) { "new" }.id, "this-phone")
        XCTAssertNil(defaults.string(forKey: key))
    }

    func testAnUnreadableKeychainNeverStoresANewId() {
        let keychain = FakeKeychain()
        keychain.readFails = true

        defaults.set("old-id", forKey: key)
        let withLegacy = InstallationId.resolve(keychain: keychain, defaults: defaults, legacyKey: key) { "new" }
        XCTAssertEqual(withLegacy.id, "old-id")
        XCTAssertFalse(withLegacy.settled)
        XCTAssertEqual(defaults.string(forKey: key), "old-id", "kept for the next launch")

        defaults.removeObject(forKey: key)
        let without = InstallationId.resolve(keychain: keychain, defaults: defaults, legacyKey: key) { "temporary" }
        XCTAssertEqual(without.id, "temporary")
        XCTAssertFalse(without.settled)
        XCTAssertEqual(keychain.adds, 0)
        XCTAssertNil(defaults.string(forKey: key))
    }

    func testAKeychainThatRefusesTheValueKeepsTheOldPlace() {
        let keychain = FakeKeychain()
        keychain.addFails = true
        let resolved = InstallationId.resolve(keychain: keychain, defaults: defaults, legacyKey: key) { "minted" }
        XCTAssertEqual(resolved.id, "minted")
        XCTAssertEqual(defaults.string(forKey: key), "minted")
    }

    /// The real Keychain of the simulator: add once, read back, never added twice. A test host without code signing
    /// (CI builds with CODE_SIGNING_ALLOWED=NO) has no Keychain at all (errSecMissingEntitlement) - skipped there
    func testTheRealKeychainRoundTrip() throws {
        let keychain = InstallationId.Keychain(service: "com.myspeedpuzzling.app.tests.\(UUID().uuidString)")
        let first = keychain.read()
        try XCTSkipIf(first == .failed, "No Keychain for an unsigned test host")
        XCTAssertEqual(first, .notFound)
        XCTAssertTrue(keychain.add("abc"))
        XCTAssertEqual(keychain.read(), .found("abc"))
        XCTAssertFalse(keychain.add("other"), "a second add is refused - the stored id is never replaced")
        SecItemDelete([kSecClass: kSecClassGenericPassword, kSecAttrService: keychain.service] as CFDictionary)
    }
}
