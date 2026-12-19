import Foundation

/// A calendar day as the server writes it ("2026-12-15"): no clock, no time zone
struct PuzzlingDay: Equatable, Comparable {
    let year: Int
    let month: Int
    let day: Int

    private static let utc: Calendar = {
        var calendar = Calendar(identifier: .gregorian)
        calendar.timeZone = TimeZone(identifier: "UTC")!
        return calendar
    }()

    init(year: Int, month: Int, day: Int) {
        self.year = year
        self.month = month
        self.day = day
    }

    init?(_ text: String) {
        let parts = text.split(separator: "-", omittingEmptySubsequences: false).map { Int($0) }
        guard parts.count == 3, let year = parts[0], let month = parts[1], let day = parts[2],
              (1 ... 12).contains(month), (1 ... 31).contains(day) else { return nil }
        self.init(year: year, month: month, day: day)
    }

    /// The day of a moment, in the given time zone
    init(_ date: Date, in timeZone: TimeZone) {
        var calendar = Calendar(identifier: .gregorian)
        calendar.timeZone = timeZone
        let parts = calendar.dateComponents([.year, .month, .day], from: date)
        self.init(year: parts.year ?? 1970, month: parts.month ?? 1, day: parts.day ?? 1)
    }

    private var noon: Date {
        Self.utc.date(from: DateComponents(year: year, month: month, day: day, hour: 12)) ?? .distantPast
    }

    func adding(days: Int) -> PuzzlingDay {
        PuzzlingDay(noon.addingTimeInterval(Double(days) * 86400), in: Self.utc.timeZone)
    }

    func days(since other: PuzzlingDay) -> Int {
        Int((noon.timeIntervalSince(other.noon) / 86400).rounded())
    }

    /// 1 = Sunday ... 7 = Saturday, as Calendar.firstWeekday
    var weekday: Int { Self.utc.component(.weekday, from: noon) }

    var daysInMonth: Int { Self.utc.range(of: .day, in: .month, for: noon)?.count ?? 30 }

    var monthKey: String { String(format: "%04d-%02d", year, month) }
    var yearKey: String { String(format: "%04d", year) }

    static func < (lhs: PuzzlingDay, rhs: PuzzlingDay) -> Bool {
        (lhs.year, lhs.month, lhs.day) < (rhs.year, rhs.month, rhs.day)
    }
}

/// What the widget reads of `/native/widget/me_v1.json` (docs/features/mobile-apps/widget.md "My puzzling"). Version 1
/// only ever gains fields, and `stats` itself is one of them: a server without it leaves it nil.
struct PersonalPayload: Codable, Equatable {
    var version: Int
    var refreshAfterSeconds: Int?
    var stats: PuzzlingStats?
    /// The newest results of the puzzlers the player follows (≤ 5, newest first) - "Puzzlers I follow"; nil from a server
    /// without it. A row the widget cannot read is left out, never the whole answer.
    var following: [FollowedResult]?

    init(version: Int, refreshAfterSeconds: Int? = nil, stats: PuzzlingStats? = nil, following: [FollowedResult]? = nil) {
        self.version = version
        self.refreshAfterSeconds = refreshAfterSeconds
        self.stats = stats
        self.following = following
    }

    private enum CodingKeys: String, CodingKey {
        case version, refreshAfterSeconds, stats, following
    }

    init(from decoder: Decoder) throws {
        let container = try decoder.container(keyedBy: CodingKeys.self)
        version = try container.decode(Int.self, forKey: .version)
        refreshAfterSeconds = try container.decodeIfPresent(Int.self, forKey: .refreshAfterSeconds)
        stats = try container.decodeIfPresent(PuzzlingStats.self, forKey: .stats)
        following = (try? container.decodeIfPresent([Lossy<FollowedResult>].self, forKey: .following))?.compactMap(\.value)
    }

    static func decode(_ data: Data) throws -> PersonalPayload {
        let payload = try JSONDecoder().decode(PersonalPayload.self, from: data)
        // Another version is not ours to read - the widget keeps what it had
        guard payload.version == 1 else { throw DecodingError.dataCorrupted(.init(codingPath: [], debugDescription: "version \(payload.version)")) }
        return payload
    }
}

/// One result of a followed puzzler, as `following[]` of `me_v1.json` sends it (src/Services/Native/NativeWidgetPersonal.php):
/// only names the player may see, a pair or team counts the members it does not name
struct FollowedResult: Codable, Equatable {
    var players: [String]
    var groupSize: Int
    /// Two letters, a solo result only
    var country: String?
    var puzzle: String
    var brand: String?
    var pieces: Int
    /// Nil for an unfinished result (then piecesPlaced) and for a relax solve
    var seconds: Int?
    var piecesPlaced: Int?
    var firstTry: Bool?
    /// ISO 8601, when it was added
    var at: String?

    /// "Anna & Ben", "Anna & Ben +2" - as the Android widget (PersonalSnapshot.Followed.names)
    var names: String {
        let shown = players.prefix(2)
        let more = groupSize - shown.count
        return shown.joined(separator: " & ") + (more > 0 && groupSize > 1 ? " +\(more)" : "")
    }

    var addedAt: Date? {
        at.flatMap { try? Date($0, strategy: .iso8601) }
    }
}

/// Decodes what it can and nil for the rest, so one odd row does not cost the others
struct Lossy<Value: Decodable>: Decodable {
    let value: Value?

    init(from decoder: Decoder) throws {
        value = try? Value(from: decoder)
    }
}

struct PuzzlingStats: Codable, Equatable {
    struct Month: Codable, Equatable {
        /// "2026-12"
        var key: String
        var solved: Int
        var pieces: Int
        var seconds: Int
        /// The days of the month with a solve; nil for a player without a membership
        var activeDays: [Int]?
    }

    struct Year: Codable, Equatable {
        /// "2026"
        var key: String
        var solved: Int
        var pieces: Int
        var seconds: Int
        /// Solves of January ... December; nil for a player without a membership
        var perMonth: [Int]?
    }

    struct Streak: Codable, Equatable {
        var current: Int
        var longest: Int
        var lastDay: String?
    }

    /// The player's own date when the numbers were made (their time zone, not the phone's)
    var today: String
    var month: Month
    var year: Year
    /// Nil for a player without a membership and for one who hid their streak: the widget then says nothing about it
    var streak: Streak?
}

/// The one thing a player chooses (Edit Widget). The raw values are saved in placed widgets and sent to the app by a tap
/// (WidgetLink) - never rename one.
enum StatsPeriod: String, Codable, CaseIterable {
    case month, year
}

/// What a widget shows at one moment: the saved numbers read with that moment's date, so a phone without a connection
/// ends a streak and starts a new month at midnight by itself
struct PuzzlingMoment: Equatable {
    struct Totals: Equatable {
        var solved: Int
        var pieces: Int
        var seconds: Int
    }

    let period: StatsPeriod
    /// The player's date at this moment
    let today: PuzzlingDay
    /// The chosen period's numbers; nil when the saved ones are of an earlier month or year
    let totals: Totals?
    /// The other period's, the same rule
    let otherTotals: Totals?
    /// The current month's days with a solve (none yet when the saved ones are an earlier month's); nil = no membership,
    /// the widget then shows no calendar
    let activeDays: Set<Int>?
    /// The current year's solves per month, 12 numbers, the same rules
    let perMonth: [Int]?
    /// Days in a row up to today or yesterday; nil when there is none to show - never "lost"
    let streak: Int?
    let longestStreak: Int?

    /// The number a widget leads with. An unfinished puzzle counts its pieces and time but no solve, so a period with
    /// only such ones leads with the pieces - never with "0 solved" or as if nothing had been puzzled.
    enum Lead: Equatable {
        case solved(Int), pieces(Int), time(Int)
    }

    var lead: Lead? {
        guard let totals else { return nil }
        if totals.solved > 0 { return .solved(totals.solved) }
        if totals.pieces > 0 { return .pieces(totals.pieces) }
        return totals.seconds > 0 ? .time(totals.seconds) : nil
    }

    /// Nothing puzzled in the period yet, or its first day began after the last refresh
    var isFresh: Bool { lead == nil }

    /// - fetchedAt: when the phone got the numbers. The player's time zone may be another one than the phone's, so the
    ///   server's `today` at that moment is the anchor; from there the days go on with the phone's midnights.
    static func at(_ date: Date, stats: PuzzlingStats, fetchedAt: Date, period: StatsPeriod, timeZone: TimeZone = .current) -> PuzzlingMoment {
        let phoneToday = PuzzlingDay(date, in: timeZone)
        let today = PuzzlingDay(stats.today)
            .map { $0.adding(days: max(0, phoneToday.days(since: PuzzlingDay(fetchedAt, in: timeZone)))) } ?? phoneToday

        let sameMonth = stats.month.key == today.monthKey
        let sameYear = stats.year.key == today.yearKey
        let month = sameMonth ? Totals(solved: stats.month.solved, pieces: stats.month.pieces, seconds: stats.month.seconds) : nil
        let year = sameYear ? Totals(solved: stats.year.solved, pieces: stats.year.pieces, seconds: stats.year.seconds) : nil

        return PuzzlingMoment(
            period: period,
            today: today,
            totals: period == .month ? month : year,
            otherTotals: period == .month ? year : month,
            activeDays: stats.month.activeDays.map { sameMonth ? Set($0) : [] },
            perMonth: stats.year.perMonth.flatMap { $0.count == 12 ? (sameYear ? $0 : Array(repeating: 0, count: 12)) : nil },
            streak: alive(stats.streak, today: today),
            longestStreak: stats.streak.flatMap { $0.longest > 0 ? $0.longest : nil }
        )
    }

    /// A streak lives while its last day is today or yesterday
    private static func alive(_ streak: PuzzlingStats.Streak?, today: PuzzlingDay) -> Int? {
        guard let streak, streak.current > 0, let lastDay = streak.lastDay.flatMap({ PuzzlingDay($0) }),
              lastDay >= today.adding(days: -1) else { return nil }
        return streak.current
    }

    /// The moments a timeline needs: now, and the phone's next midnights - the first may begin a month and leaves
    /// yesterday's streak alive, the second ends it. Later ones come with the next refresh, which runs offline too.
    static func moments(from now: Date, timeZone: TimeZone = .current, midnights: Int = 2) -> [Date] {
        var calendar = Calendar(identifier: .gregorian)
        calendar.timeZone = timeZone
        var moments = [now]
        while moments.count <= midnights, let last = moments.last {
            guard let next = calendar.nextDate(after: last, matching: DateComponents(hour: 0, minute: 0, second: 0), matchingPolicy: .nextTime) else { break }
            moments.append(next)
        }
        return moments
    }
}
