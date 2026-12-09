import Foundation

/// The one sanitizer for everything that leaves the app in a crash or stuck-screen report (CrashReporting.swift,
/// docs/features/mobile-apps/crash-reporting.md "One sanitizer"): `beforeBreadcrumb` and `beforeSend` run every
/// breadcrumb message and data value, the event message, exception values and tags through it.
///
/// Any URL or path becomes its **path template**: no scheme, host, query or fragment, and only a segment of a known
/// shape survives - lowercase words such as `en`, `puzzle`, `native`, `tab` or an event's slug. Everything else (UUIDs,
/// numbers, mixed-case or long tokens, player codes, percent-encoded text) becomes `:id`, so `/native/browser/t/<ticket>`
/// is `/native/browser/t/:id` and `com.myspeedpuzzling.app:/native-auth?token=…` is `/native-auth`. In free text e-mail
/// addresses, UUIDs, long tokens (an APNs token) and `token=…` pairs are replaced too. Idempotent: a breadcrumb passes
/// `beforeBreadcrumb` and then `beforeSend`, and a template stays what it is.
///
/// Pure and thread-safe: the SDK calls it on its own queues.
enum DiagnosticsScrubber {
    static let placeholder = ":id"
    static let emailPlaceholder = "[email]"

    /// Breadcrumb data keys whose value is a location: always a path template, also when it does not look like one
    static let locationKeys: Set<String> = ["url", "to", "from", "path", "location", "request_url", "screen"]

    /// SDK breadcrumbs that carry whole URLs (network requests): dropped, never sanitized - the SDK's network
    /// breadcrumbs are off anyway (CrashReporting.configure)
    static let droppedCategories: Set<String> = ["http", "xhr", "fetch", "network"]

    // MARK: Path templates

    /// The path template of a URL or a path (`https://myspeedpuzzling.com/en/puzzle/<uuid>?return=…` → `/en/puzzle/:id`)
    static func pathTemplate(_ value: String) -> String {
        let trimmed = value.trimmingCharacters(in: .whitespacesAndNewlines)
        var path: String
        if let components = URLComponents(string: trimmed) {
            // `percentEncodedPath`: a non-ASCII or escaped segment keeps its `%` and so never passes as a word
            path = components.percentEncodedPath
            // An opaque URL (`mailto:someone@example.com`) has no slash-led path: its whole path is an id
            if components.scheme != nil, !path.hasPrefix("/"), !path.isEmpty {
                path = "/" + path
            }
        } else {
            // Not a valid URL (spaces, odd characters): cut what would be its query and fragment by hand
            path = String(trimmed.prefix { $0 != "?" && $0 != "#" })
            if let schemeEnd = path.range(of: "://") {
                let afterScheme = path[schemeEnd.upperBound...]
                path = afterScheme.firstIndex(of: "/").map { String(afterScheme[$0...]) } ?? "/"
            }
        }

        let segments = path.split(separator: "/", omittingEmptySubsequences: true).map { segment($0) }
        return "/" + segments.joined(separator: "/")
    }

    static func pathTemplate(of url: URL) -> String {
        pathTemplate(url.absoluteString)
    }

    /// A segment survives only as a plain lowercase word: letters, `-`, `_`, `.`, at most 40 characters, a single word
    /// (no `-`/`_`) at most 20 - and never a run of hex letters (`deadbeefcafe`), which is an id that happens to have no
    /// digit. Everything else is an id.
    static func segment<S: StringProtocol>(_ segment: S) -> String {
        let value = String(segment)
        guard !value.isEmpty, value.count <= 40,
              let first = value.unicodeScalars.first, ("a"..."z").contains(first),
              value.unicodeScalars.allSatisfy({ ("a"..."z").contains($0) || $0 == "-" || $0 == "_" || $0 == "." }) else {
            return placeholder
        }
        let isSingleWord = !value.contains("-") && !value.contains("_")
        if isSingleWord, value.count > 20 {
            return placeholder
        }
        if value.count >= 12, value.unicodeScalars.allSatisfy({ ("a"..."f").contains($0) }) {
            return placeholder
        }
        return value
    }

    // MARK: Free text

    // A URL with a scheme - `https://…`, also the custom scheme's single slash `com.myspeedpuzzling.app:/native-auth?…`
    private static let schemeURL = regex(#"[A-Za-z][A-Za-z0-9+.\-]*:/{1,3}[^\s"'<>()\[\]{}|\\^`]*"#)
    // A path standing on its own (`/en/puzzle/…`), not the second half of `a/b` or `1/2`
    private static let barePath = regex(#"(?<![A-Za-z0-9_.\-:/])/[^\s"'<>()\[\]{}|\\^`]+"#)
    private static let email = regex(#"[A-Za-z0-9._%+\-]+@[A-Za-z0-9.\-]+\.[A-Za-z]{2,}"#)
    private static let uuid = regex(#"[0-9A-Fa-f]{8}-[0-9A-Fa-f]{4}-[0-9A-Fa-f]{4}-[0-9A-Fa-f]{4}-[0-9A-Fa-f]{12}"#)
    // `token=…`, `ticket: …` and the like outside a URL
    private static let secretPair = regex(#"(?i)\b(token|ticket|secret|password|auth|return)(\s*[=:]\s*)[^\s&"',;]+"#)
    // `pwd=…`, `sig=…`, `session_id=…`, `token2=…`: any key naming a secret, before an `=` (not `:` - `errorCode: -1009`
    // must stay readable)
    // (a short whole number stays readable: `Code=-1001` is an error code; a 6+ digit sign-in code is still cut)
    private static let secretKeyValue = regex(#"(?i)\b([A-Za-z0-9_\-]*(?:token|ticket|secret|pass|pwd|sig|otp|pin|code|key|auth|session|email|mail|return|verifier|nonce|challenge|state|hash)[A-Za-z0-9_\-]*=)(?!-?[0-9]{1,5}(?![^\s&"',;]))[^\s&"',;]+"#)
    // A host without a scheme in front of a path: `myspeedpuzzling.com/en/reset/…` - the host goes, the path is templated
    private static let hostBeforePath = regex(#"(?i)\b(?:[a-z0-9\-]+\.)+[a-z]{2,}(?=/)"#)
    // A percent-encoded URL or path (`https%3A%2F%2F…`, `%2Fen%2F…`): it cannot be read safely, so it goes whole
    private static let encodedURL = regex(#"(?i)(?:[a-z][a-z0-9+.\-]*%3A)?(?:%2F)+[^\s"'<>()\[\]{},|;]*"#)
    // A run of 6+ digits standing alone: a sign-in code, an account or order number
    private static let longNumber = regex(#"(?<![A-Za-z0-9])[0-9]{6,}(?![A-Za-z0-9])"#)
    // A long run of letters and digits with at least one digit: a push token, a base64/hex secret
    private static let longToken = regex(#"(?<![A-Za-z0-9_\-])(?=[A-Za-z_\-]*[0-9])[A-Za-z0-9_\-]{24,}(?![A-Za-z0-9_\-])"#)

    /// Free text (a message, an exception value, a tag): every URL and path becomes its template; e-mail addresses,
    /// UUIDs, long tokens and `token=…` values are replaced
    static func scrubText(_ text: String) -> String {
        guard !text.isEmpty else { return text }
        var result = replace(email, in: text) { _ in emailPlaceholder }
        result = replace(encodedURL, in: result) { _ in placeholder }
        result = replace(secretKeyValue, in: result, template: "$1" + placeholder)
        result = replace(schemeURL, in: result) { pathTemplate($0) }
        result = replace(hostBeforePath, in: result) { _ in "" }
        result = replace(barePath, in: result) { pathTemplate($0) }
        result = replace(secretPair, in: result, template: "$1$2" + placeholder)
        result = replace(uuid, in: result) { _ in placeholder }
        result = replace(longToken, in: result) { _ in placeholder }
        result = replace(longNumber, in: result) { _ in placeholder }
        return result
    }

    /// Any value of breadcrumb data or event extras: strings scrubbed, dictionaries and arrays walked through
    static func scrubValue(_ value: Any, key: String? = nil) -> Any {
        switch value {
        case let string as String:
            if let key, locationKeys.contains(key.lowercased()) {
                return pathTemplate(string)
            }
            return scrubText(string)
        case let url as URL:
            return pathTemplate(of: url)
        case let dictionary as [String: Any]:
            return scrubData(dictionary)
        case let array as [Any]:
            return array.map { scrubValue($0) }
        default:
            return value
        }
    }

    static func scrubData(_ data: [String: Any]) -> [String: Any] {
        var result: [String: Any] = [:]
        for (key, value) in data {
            result[scrubText(key)] = scrubValue(value, key: key)
        }
        return result
    }

    /// A breadcrumb as it leaves the app, or nil to drop it (network breadcrumbs)
    static func scrubBreadcrumb(category: String, type: String?, message: String?, data: [String: Any]?) -> (message: String?, data: [String: Any]?)? {
        if droppedCategories.contains(category.lowercased()) || type?.lowercased() == "http" {
            return nil
        }
        return (message.map(scrubText), data.map(scrubData))
    }

    // MARK: Private

    private static func regex(_ pattern: String) -> NSRegularExpression {
        // The patterns are constants: a typo fails every unit test at once
        try! NSRegularExpression(pattern: pattern)
    }

    private static func replace(_ regex: NSRegularExpression, in text: String, transform: (String) -> String) -> String {
        let source = text as NSString
        let matches = regex.matches(in: text, range: NSRange(location: 0, length: source.length))
        guard !matches.isEmpty else { return text }
        let result = NSMutableString(string: source)
        for match in matches.reversed() {
            result.replaceCharacters(in: match.range, with: transform(source.substring(with: match.range)))
        }
        return result as String
    }

    private static func replace(_ regex: NSRegularExpression, in text: String, template: String) -> String {
        regex.stringByReplacingMatches(in: text, range: NSRange(location: 0, length: (text as NSString).length), withTemplate: template)
    }
}
