import Foundation

/// The payload of `/native/widget/community_v1.json` (src/Services/Native/NativeWidgetCommunity.php). Version 1 only
/// ever gains fields, so everything the widget can live without is optional.
struct CommunitySnapshot: Codable, Equatable {
    struct Numbers: Codable, Equatable {
        var solved: Int
        var puzzlers: Int
        var pieces: Int
    }

    struct AllTime: Codable, Equatable {
        var solved: Int
        var puzzlers: Int?
        var pieces: Int?
        var hours: Int?
    }

    /// A named solo solve: a public player nobody blocked (the server decides)
    struct Solve: Codable, Equatable, Hashable {
        var seconds: Int?
        var pieces: Int
        var puzzle: String
        var brand: String?
        var player: String
        var country: String?
        var at: Date
    }

    /// The puzzle solved most often - the highlight when no fastest solve is plausible (nobody named)
    struct Puzzle: Codable, Equatable {
        var puzzle: String
        var brand: String?
        var pieces: Int
        var solves: Int
    }

    var version: Int
    var generatedAt: Date
    var refreshAfterSeconds: Int?
    var last24h: Numbers
    var fastest: Solve?
    var latest: [Solve]
    var mostSolved: Puzzle?
    var allTime: AllTime?

    static func decode(_ data: Data) throws -> CommunitySnapshot {
        let decoder = JSONDecoder()
        decoder.dateDecodingStrategy = .iso8601
        let snapshot = try decoder.decode(CommunitySnapshot.self, from: data)
        // community_v1.json only ever gains fields; another version is not ours to read - keep the last good one
        guard snapshot.version == 1 else { throw DecodingError.dataCorrupted(.init(codingPath: [], debugDescription: "version \(snapshot.version)")) }
        return snapshot
    }

    /// The widget gallery and the first render before anything was fetched - made-up names, real-looking numbers
    static let preview = CommunitySnapshot(
        version: 1,
        generatedAt: Date(),
        refreshAfterSeconds: 1800,
        last24h: Numbers(solved: 1284, puzzlers: 412, pieces: 873_500),
        fastest: Solve(seconds: 1903, pieces: 500, puzzle: "Sunset Harbour", brand: "Northwind Puzzles", player: "Puzzle Fan", country: "cz", at: Date().addingTimeInterval(-3600)),
        latest: [
            Solve(seconds: 2711, pieces: 500, puzzle: "Alpine Lake", brand: "Lumen Jigsaw", player: "Speedy", country: "de", at: Date().addingTimeInterval(-240)),
            Solve(seconds: 5402, pieces: 1000, puzzle: "Old Town Square", brand: "Atlas Puzzle Co.", player: "Jigsaw Joe", country: "us", at: Date().addingTimeInterval(-660)),
            Solve(seconds: nil, pieces: 1000, puzzle: "Cat Café", brand: "Bluebell Games", player: "Marie", country: "fr", at: Date().addingTimeInterval(-1500)),
        ],
        mostSolved: Puzzle(puzzle: "Alpine Lake", brand: "Lumen Jigsaw", pieces: 500, solves: 14),
        allTime: AllTime(solved: 523_496, puzzlers: 11_320, pieces: 263_226_251, hours: 609_464)
    )
}

/// Fetches the snapshot and keeps the last good one, so a widget without a connection keeps its numbers
enum CommunitySnapshotLoader {
    // The server's refreshAfterSeconds, kept within these bounds whatever it says
    static let minimumRefresh: TimeInterval = 15 * 60
    static let maximumRefresh: TimeInterval = 6 * 60 * 60
    static let retryAfterFailure: TimeInterval = 15 * 60
    private static let cacheKey = "community_v1"

    static var url: URL {
        WidgetEnvironment.baseURL.appendingPathComponent("native/widget/community_v1.json")
    }

    struct Result {
        var snapshot: CommunitySnapshot?
        var nextRefresh: Date
        var isFresh: Bool
    }

    static func load(now: Date = Date()) async -> Result {
        var request = URLRequest(url: url, cachePolicy: .useProtocolCachePolicy, timeoutInterval: 20)
        // The site and its edge recognise the apps by this prefix (src/Services/PlatformDetector.php)
        request.setValue("MySpeedPuzzling iOS/\(WidgetEnvironment.version); widget", forHTTPHeaderField: "User-Agent")
        request.setValue("application/json", forHTTPHeaderField: "Accept")

        do {
            let (data, response) = try await URLSession.shared.data(for: request)
            guard let http = response as? HTTPURLResponse, http.statusCode == 200 else {
                throw URLError(.badServerResponse)
            }
            let snapshot = try CommunitySnapshot.decode(data)
            UserDefaults.standard.set(data, forKey: cacheKey)
            let wanted = TimeInterval(snapshot.refreshAfterSeconds ?? 1800)
            return Result(snapshot: snapshot, nextRefresh: now.addingTimeInterval(min(max(wanted, minimumRefresh), maximumRefresh)), isFresh: true)
        } catch {
            return Result(snapshot: cached(), nextRefresh: now.addingTimeInterval(retryAfterFailure), isFresh: false)
        }
    }

    static func cached() -> CommunitySnapshot? {
        guard let data = UserDefaults.standard.data(forKey: cacheKey) else { return nil }
        return try? CommunitySnapshot.decode(data)
    }
}

enum WidgetEnvironment {
    /// The site the app shows, from the same build setting as the app's (ios/Config/*.xcconfig)
    static let baseURL: URL = {
        if let value = Bundle.main.object(forInfoDictionaryKey: "MSPBaseURL") as? String, let url = URL(string: value) {
            return url
        }
        return URL(string: "https://myspeedpuzzling.com")!
    }()

    static let version = Bundle.main.object(forInfoDictionaryKey: "CFBundleShortVersionString") as? String ?? "0"

    /// Where a tap takes you: the app's Community tab (ios/MySpeedPuzzling/WidgetLink.swift)
    static let communityTabURL = URL(string: "com.myspeedpuzzling.app:/widget/tab/community")!
}
