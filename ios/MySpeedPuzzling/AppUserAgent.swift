import Foundation

/// Our part of the user agent: `MySpeedPuzzling iOS/1.0.0; build/1116;` - Hotwire Native appends
/// "Hotwire Native iOS; Turbo Native iOS; bridge-components: [...]". The site recognises the app by the first token and
/// reads the version from it (src/Services/PlatformDetector.php; frozen native contract, V1-PLAN.md §5.3) - it never
/// changes. The build number (CFBundleVersion) is its own token after it, so the menu can tell builds of one version
/// apart ("app version 1.0.0 (1116)"); left out when it is not a plain number.
enum AppUserAgent {
    static func prefix(version: String?, build: String?) -> String {
        let base = "MySpeedPuzzling iOS/\(version ?? "0");"

        guard let build, !build.isEmpty, build.count <= 10, build.allSatisfy({ $0.isASCII && $0.isNumber }) else {
            return base
        }

        return "\(base) build/\(build);"
    }

    static var current: String {
        prefix(
            version: Bundle.main.object(forInfoDictionaryKey: "CFBundleShortVersionString") as? String,
            build: Bundle.main.object(forInfoDictionaryKey: "CFBundleVersion") as? String
        )
    }
}
