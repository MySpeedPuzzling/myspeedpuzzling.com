import Foundation

/// What a Puzzlers I follow widget shows (docs/features/mobile-apps/widget.md "Puzzlers I follow on iOS"): read from the
/// same answer as My puzzling, never from another account's (PuzzlingStatsLoader drops those)
enum FollowingContent: Equatable {
    /// No token, or the server refused it
    case signedOut
    /// Signed in, nothing came yet (no connection, the phone not unlocked since it started)
    case waiting
    /// The newest results, newest first; empty = nobody followed has a new one
    case results([FollowedResult])

    static func of(_ result: PuzzlingStatsLoader.Result) -> FollowingContent {
        if result.state == .signedOut { return .signedOut }
        guard let following = result.payload?.following else { return .waiting }
        return .results(following)
    }

    /// A tap names what it wants, never a URL of the site (WidgetLink.following)
    var link: URL {
        URL(string: "com.myspeedpuzzling.app:/widget/following/\(self == .signedOut ? "sign-in" : "feed")")!
    }
}
