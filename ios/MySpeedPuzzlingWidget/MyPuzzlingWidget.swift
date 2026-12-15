import AppIntents
import SwiftUI
import WidgetKit

/// "My puzzling" (docs/features/mobile-apps/widget.md "My puzzling on iOS"): the signed-in player's puzzles, pieces and
/// time of this month or this year; members also see their streak, the month's active days or the year's bars - the
/// server sends those only to them, the widget never mentions what is missing. Edit Widget chooses the period, the size
/// how much is shown. The numbers come with the token the app left in the shared Keychain (Shared/WidgetAuth.swift); a tap
/// names the period and the app opens the Statistics page (ios/MySpeedPuzzling/WidgetLink.swift).
struct MyPuzzlingWidget: Widget {
    let kind = WidgetKinds.myPuzzling

    var body: some WidgetConfiguration {
        AppIntentConfiguration(kind: kind, intent: MyPuzzlingIntent.self, provider: MyPuzzlingProvider()) { entry in
            MyPuzzlingView(entry: entry)
        }
        .configurationDisplayName(Text("stats.name"))
        .description(Text("stats.description"))
        .supportedFamilies([.systemSmall, .systemMedium, .systemLarge, .accessoryCircular, .accessoryRectangular])
        .contentMarginsDisabled()
    }
}

// MARK: - Edit Widget

/// Permanent like the kind: placed widgets keep their choice under this type's and the parameter's name
struct MyPuzzlingIntent: WidgetConfigurationIntent {
    static var title: LocalizedStringResource = "stats.name"
    static var description = IntentDescription("stats.description")

    @Parameter(title: "stats.period", default: .month)
    var period: MyPuzzlingPeriod

    init() {}
}

enum MyPuzzlingPeriod: String, AppEnum {
    case month, year

    static var typeDisplayRepresentation: TypeDisplayRepresentation = "stats.period"
    static var caseDisplayRepresentations: [MyPuzzlingPeriod: DisplayRepresentation] = [
        .month: "stats.period.month",
        .year: "stats.period.year",
    ]

    var period: StatsPeriod { self == .year ? .year : .month }
}

// MARK: - Timeline

struct MyPuzzlingEntry: TimelineEntry {
    enum Content: Equatable {
        case signedOut
        case waiting
        case moment(PuzzlingMoment)
    }

    let date: Date
    let period: StatsPeriod
    let content: Content

    init(date: Date, period: StatsPeriod, state: PuzzlingState) {
        self.date = date
        self.period = period
        content = switch state {
        case .signedOut: .signedOut
        case .waiting: .waiting
        case .stats(let stats, let fetchedAt): .moment(.at(date, stats: stats, fetchedAt: fetchedAt, period: period))
        }
    }

    /// A tap names the period, or asks for the sign-in - never a URL of the site
    var url: URL {
        let name = content == .signedOut ? "sign-in" : period.rawValue
        return URL(string: "com.myspeedpuzzling.app:/widget/stats/\(name)")!
    }
}

struct MyPuzzlingProvider: AppIntentTimelineProvider {
    func placeholder(in context: Context) -> MyPuzzlingEntry {
        MyPuzzlingEntry(date: Date(), period: .month, state: .example())
    }

    func snapshot(for configuration: MyPuzzlingIntent, in context: Context) async -> MyPuzzlingEntry {
        let period = configuration.period.period
        // The gallery: the player's own last numbers, else an example - it never waits for the network
        if context.isPreview {
            let remembered = PuzzlingStatsLoader.live.remembered()
            if case .stats = remembered { return MyPuzzlingEntry(date: Date(), period: period, state: remembered) }
            return MyPuzzlingEntry(date: Date(), period: period, state: .example())
        }
        return MyPuzzlingEntry(date: Date(), period: period, state: await PuzzlingStatsLoader.live.load().state)
    }

    func timeline(for configuration: MyPuzzlingIntent, in context: Context) async -> Timeline<MyPuzzlingEntry> {
        let result = await PuzzlingStatsLoader.live.load()
        let entries = PuzzlingMoment.moments(from: Date()).map {
            MyPuzzlingEntry(date: $0, period: configuration.period.period, state: result.state)
        }
        return Timeline(entries: entries, policy: .after(result.nextRefresh))
    }
}

extension PuzzlingStatsLoader {
    static var live: PuzzlingStatsLoader {
        PuzzlingStatsLoader(credentials: KeychainWidgetCredentialStore(), cache: PuzzlingStatsCache(), fetch: request)
    }

    /// No cookies and nothing on disk: the token is the only credential and the answer is one player's
    private static let session: URLSession = {
        let configuration = URLSessionConfiguration.ephemeral
        configuration.httpShouldSetCookies = false
        configuration.urlCache = nil
        return URLSession(configuration: configuration, delegate: NoRedirects(), delegateQueue: nil)
    }()

    /// The token goes to this one address and nowhere a redirect might point
    private final class NoRedirects: NSObject, URLSessionTaskDelegate {
        func urlSession(_ session: URLSession, task: URLSessionTask, willPerformHTTPRedirection response: HTTPURLResponse, newRequest request: URLRequest) async -> URLRequest? {
            nil
        }
    }

    private static func request(token: String) async throws -> Answer {
        let url = WidgetEnvironment.baseURL.appendingPathComponent("native/widget/me_v1.json")
        var request = URLRequest(url: url, cachePolicy: .reloadIgnoringLocalCacheData, timeoutInterval: 20)
        // The site and its edge recognise the apps by this prefix (src/Services/PlatformDetector.php)
        request.setValue("MySpeedPuzzling iOS/\(WidgetEnvironment.version); widget", forHTTPHeaderField: "User-Agent")
        request.setValue("application/json", forHTTPHeaderField: "Accept")
        request.setValue("Bearer \(token)", forHTTPHeaderField: "Authorization")
        let (data, response) = try await session.data(for: request)
        return Answer(status: (response as? HTTPURLResponse)?.statusCode ?? 0, body: data)
    }
}

extension PuzzlingState {
    /// The gallery and the placeholder - made-up numbers without the members' parts: a preview promises nothing
    static func example(now: Date = Date()) -> PuzzlingState {
        let today = PuzzlingDay(now, in: .current)
        return .stats(PuzzlingStats(
            today: String(format: "%04d-%02d-%02d", today.year, today.month, today.day),
            month: .init(key: today.monthKey, solved: 14, pieces: 7500, seconds: 61_200, activeDays: nil),
            year: .init(key: today.yearKey, solved: 126, pieces: 71_500, seconds: 583_200, perMonth: nil),
            streak: nil
        ), fetchedAt: now)
    }
}

// MARK: - Words

enum StatsFormat {
    /// The language of the widget's own words, so "December" never mixes with another language's labels
    private static let language = Locale(identifier: Bundle.main.preferredLocalizations.first ?? "en")

    private static var calendar: Calendar {
        var calendar = Calendar(identifier: .gregorian)
        calendar.locale = language
        return calendar
    }

    /// "December", or "2026"
    static func title(_ period: StatsPeriod, _ day: PuzzlingDay) -> String {
        period == .month ? calendar.standaloneMonthSymbols[day.month - 1] : day.yearKey
    }

    static func monthInitial(_ month: Int) -> String {
        calendar.veryShortStandaloneMonthSymbols[month - 1]
    }

    /// The weekday initials from the first day of the player's week
    static func weekdays(from first: Int) -> [String] {
        let symbols = calendar.veryShortStandaloneWeekdaySymbols
        return (0..<7).map { symbols[(first - 1 + $0) % 7] }
    }

    /// "17h 5m", from 100 hours on only the hours
    static func time(_ seconds: Int) -> String {
        Duration.seconds(seconds).formatted(
            .units(allowed: [.hours, .minutes], width: .narrow, maximumUnitCount: seconds >= 360_000 ? 1 : 2).locale(language)
        )
    }

    /// Pieces: whole up to 99,999, then "812K"
    static func pieces(_ value: Int) -> String {
        value < 100_000 ? WidgetFormat.number(value) : WidgetFormat.compact(value)
    }
}

// MARK: - Views

struct MyPuzzlingView: View {
    let entry: MyPuzzlingEntry
    @Environment(\.widgetFamily) private var family
    @Environment(\.colorScheme) private var scheme

    var body: some View {
        content
            .widgetURL(entry.url)
            .containerBackground(for: .widget) {
                if family == .systemSmall || family == .systemMedium || family == .systemLarge {
                    WidgetBrand.ground(scheme)
                } else {
                    Color.clear
                }
            }
    }

    @ViewBuilder
    private var content: some View {
        switch family {
        case .accessoryCircular:
            StatsCircular(content: entry.content)
        case .accessoryRectangular:
            StatsRectangular(content: entry.content)
        default:
            if case .moment(let moment) = entry.content {
                switch family {
                case .systemMedium: StatsMedium(moment: moment).padding(14)
                case .systemLarge: StatsLarge(moment: moment).padding(16)
                default: StatsSmall(moment: moment).padding(14)
                }
            } else {
                StatsMessage(signedOut: entry.content == .signedOut).padding(family == .systemLarge ? 20 : 14)
            }
        }
    }
}

/// No numbers: signed out, or still waiting for the first ones
private struct StatsMessage: View {
    let signedOut: Bool
    @Environment(\.widgetFamily) private var family
    @Environment(\.colorScheme) private var scheme

    var body: some View {
        VStack(alignment: .leading, spacing: 0) {
            StatsMark(size: family == .systemLarge ? 56 : 30)
            Spacer(minLength: 6)
            Text("stats.name")
                .font(.system(size: family == .systemLarge ? 26 : 17, weight: .heavy, design: .rounded))
                .foregroundStyle(WidgetBrand.ink(scheme))
                .lineLimit(1)
                .minimumScaleFactor(0.6)
            Text(signedOut ? "stats.signed_out" : "stats.waiting")
                .font(.system(size: family == .systemLarge ? 17 : 13, weight: .medium, design: .rounded))
                .foregroundStyle(WidgetBrand.secondary(scheme))
                .minimumScaleFactor(0.7)
        }
        .frame(maxWidth: .infinity, maxHeight: .infinity, alignment: .topLeading)
        .accessibilityElement(children: .combine)
    }
}

private struct StatsMark: View {
    var size: CGFloat = 22

    var body: some View {
        mark.frame(width: size, height: size).accessibilityHidden(true)
    }

    /// On a tinted home screen the logo keeps its shape instead of turning into a white blot
    @ViewBuilder
    private var mark: some View {
        if #available(iOS 18.0, *) {
            Image("WidgetMark").resizable().widgetAccentedRenderingMode(.accentedDesaturated).scaledToFit()
        } else {
            Image("WidgetMark").resizable().scaledToFit()
        }
    }
}

private struct StatsHeader: View {
    let moment: PuzzlingMoment
    @Environment(\.colorScheme) private var scheme

    var body: some View {
        HStack(spacing: 6) {
            StatsMark()
            Text(verbatim: StatsFormat.title(moment.period, moment.today))
                .font(.system(size: 11, weight: .bold, design: .rounded))
                .textCase(.uppercase)
                .foregroundStyle(WidgetBrand.secondary(scheme))
                .lineLimit(1)
                .minimumScaleFactor(0.7)
            Spacer(minLength: 0)
        }
    }
}

/// The period's solved count - or, before its first puzzle, a friendly start
private struct StatsHero: View {
    let moment: PuzzlingMoment
    var size: CGFloat = 36
    @Environment(\.colorScheme) private var scheme

    var body: some View {
        VStack(alignment: .leading, spacing: 0) {
            if let totals = moment.totals, totals.solved > 0 {
                Text(verbatim: WidgetFormat.number(totals.solved))
                    .font(.system(size: size, weight: .heavy, design: .rounded))
                    .monospacedDigit()
                    .foregroundStyle(WidgetBrand.numberGradient)
                    .lineLimit(1)
                    .minimumScaleFactor(0.5)
                    .contentTransition(.numericText())
                    .widgetAccentable()
                Text("stats.solved \(totals.solved)")
                    .font(.system(size: size * 0.36, weight: .semibold, design: .rounded))
                    .foregroundStyle(WidgetBrand.ink(scheme))
                    .lineLimit(1)
                    .minimumScaleFactor(0.7)
            } else {
                Text(moment.period == .month ? "stats.fresh_month" : "stats.fresh_year")
                    .font(.system(size: size * 0.53, weight: .heavy, design: .rounded))
                    .foregroundStyle(WidgetBrand.numberGradient)
                    .lineLimit(2)
                    .minimumScaleFactor(0.6)
                    .widgetAccentable()
                Text("stats.fresh_text")
                    .font(.system(size: size * 0.36, weight: .semibold, design: .rounded))
                    .foregroundStyle(WidgetBrand.ink(scheme))
                    .lineLimit(2)
                    .minimumScaleFactor(0.7)
            }
        }
        .privacySensitive()
        .accessibilityElement(children: .combine)
    }
}

private struct StatsLine: View {
    enum Kind { case streak(Int), pieces(Int), time(Int), other(StatsPeriod, PuzzlingDay, Int) }

    let kind: Kind
    var size: CGFloat = 12
    @Environment(\.colorScheme) private var scheme

    var body: some View {
        HStack(spacing: 4) {
            Image(systemName: symbol)
                .font(.system(size: size - 2, weight: .bold))
                .foregroundStyle(WidgetBrand.coral)
                .frame(width: size + 2)
                .widgetAccentable()
                .accessibilityHidden(true)
            text
                .font(.system(size: size, design: .rounded))
                .foregroundStyle(WidgetBrand.secondary(scheme))
                .lineLimit(1)
                .minimumScaleFactor(0.6)
        }
        .privacySensitive()
        .accessibilityElement(children: .combine)
    }

    private var symbol: String {
        switch kind {
        case .streak: "flame.fill"
        case .pieces: "puzzlepiece.fill"
        case .time: "stopwatch.fill"
        case .other: "calendar"
        }
    }

    private var text: Text {
        switch kind {
        case .streak(let days):
            Text("stats.streak \(days)").fontWeight(.bold)
        case .pieces(let pieces):
            Text(verbatim: StatsFormat.pieces(pieces) + " ").fontWeight(.bold) + Text("stats.pieces \(pieces)")
        case .time(let seconds):
            Text(verbatim: StatsFormat.time(seconds)).fontWeight(.bold)
        case .other(let period, let day, let solved):
            Text(verbatim: StatsFormat.title(period, day) + ": ") + Text(verbatim: WidgetFormat.number(solved)).fontWeight(.bold)
        }
    }
}

extension PuzzlingMoment {
    fileprivate var otherPeriod: StatsPeriod { period == .month ? .year : .month }

    /// Pieces and time of the period - only what there is (a solve without a measured time has none)
    fileprivate var totalLines: [StatsLine.Kind] {
        guard let totals, totals.solved > 0 else { return [] }
        return [totals.pieces > 0 ? .pieces(totals.pieces) : nil, totals.seconds > 0 ? .time(totals.seconds) : nil].compactMap { $0 }
    }

    fileprivate var streakLine: [StatsLine.Kind] { streak.map { [.streak($0)] } ?? [] }

    fileprivate var otherLine: [StatsLine.Kind] {
        guard let otherTotals, otherTotals.solved > 0 else { return [] }
        return [.other(otherPeriod, today, otherTotals.solved)]
    }
}

private struct StatsLines: View {
    let lines: [StatsLine.Kind]

    var body: some View {
        VStack(alignment: .leading, spacing: 2) {
            ForEach(lines.indices, id: \.self) { StatsLine(kind: lines[$0]) }
        }
    }
}

private struct StatsSmall: View {
    let moment: PuzzlingMoment

    var body: some View {
        VStack(alignment: .leading, spacing: 0) {
            StatsHeader(moment: moment)
            Spacer(minLength: 4)
            StatsHero(moment: moment)
            Spacer(minLength: 6)
            StatsLines(lines: Array((moment.streakLine + moment.totalLines + moment.otherLine).prefix(2)))
        }
        .frame(maxWidth: .infinity, maxHeight: .infinity, alignment: .topLeading)
    }
}

/// White on the pastel ground with the soft card shadow, a light veil on navy at night - the quick-add widget's card
private struct StatsCard<Content: View>: View {
    @ViewBuilder let content: Content
    @Environment(\.colorScheme) private var scheme

    var body: some View {
        content
            .padding(10)
            .frame(maxWidth: .infinity, maxHeight: .infinity)
            .background(
                RoundedRectangle(cornerRadius: 14, style: .continuous)
                    .fill(scheme == .dark ? Color.white.opacity(0.10) : Color.white.opacity(0.9))
                    .shadow(color: scheme == .dark ? .clear : WidgetBrand.navy.opacity(0.12), radius: 6, x: 0, y: 2)
            )
    }
}

private struct StatsMedium: View {
    let moment: PuzzlingMoment

    private var hasChart: Bool { moment.period == .month ? moment.activeDays != nil : moment.perMonth != nil }

    var body: some View {
        HStack(spacing: 12) {
            VStack(alignment: .leading, spacing: 0) {
                StatsHeader(moment: moment)
                Spacer(minLength: 4)
                StatsHero(moment: moment)
                Spacer(minLength: 6)
                StatsLines(lines: Array((hasChart ? moment.totalLines + (moment.isFresh ? moment.otherLine : []) : moment.otherLine).prefix(2)))
            }
            .frame(maxWidth: .infinity, maxHeight: .infinity, alignment: .topLeading)
            if hasChart {
                StatsCard {
                    VStack(alignment: .leading, spacing: 6) {
                        ForEach(moment.streakLine.indices, id: \.self) { StatsLine(kind: moment.streakLine[$0]) }
                        StatsChart(moment: moment, detailed: false)
                    }
                }
            } else if !moment.totalLines.isEmpty {
                StatsCard { StatsFigures(totals: moment.totals, stacked: true) }
            }
        }
    }
}

private struct StatsLarge: View {
    let moment: PuzzlingMoment
    @Environment(\.colorScheme) private var scheme

    private var hasChart: Bool { moment.period == .month ? moment.activeDays != nil : moment.perMonth != nil }

    var body: some View {
        VStack(alignment: .leading, spacing: 10) {
            HStack(alignment: .top, spacing: 12) {
                VStack(alignment: .leading, spacing: 8) {
                    StatsHeader(moment: moment)
                    StatsHero(moment: moment, size: 44)
                }
                if moment.streak != nil || moment.longestStreak != nil {
                    streak
                }
            }
            if !moment.totalLines.isEmpty {
                StatsCard { StatsFigures(totals: moment.totals, stacked: false) }
                    .frame(height: hasChart ? 54 : nil)
            }
            if hasChart {
                StatsCard { StatsChart(moment: moment, detailed: true) }
            }
            if let other = moment.otherTotals, other.solved > 0 {
                if hasChart {
                    StatsLine(kind: .other(moment.otherPeriod, moment.today, other.solved))
                        .frame(maxWidth: .infinity)
                } else {
                    StatsCard {
                        VStack(alignment: .leading, spacing: 8) {
                            Text(verbatim: StatsFormat.title(moment.otherPeriod, moment.today))
                                .font(.system(size: 11, weight: .bold, design: .rounded))
                                .textCase(.uppercase)
                                .foregroundStyle(WidgetBrand.secondary(scheme))
                            StatsFigures(totals: other, stacked: false, withSolved: true)
                        }
                    }
                }
            }
        }
        .frame(maxWidth: .infinity, maxHeight: .infinity, alignment: .topLeading)
    }

    private var streak: some View {
        VStack(alignment: .trailing, spacing: 2) {
            ForEach(moment.streakLine.indices, id: \.self) { StatsLine(kind: moment.streakLine[$0], size: 15) }
            if let longest = moment.longestStreak {
                Text("stats.longest \(longest)")
                    .font(.system(size: 12, weight: .medium, design: .rounded))
                    .foregroundStyle(WidgetBrand.secondary(scheme))
                    .lineLimit(1)
                    .minimumScaleFactor(0.7)
                    .privacySensitive()
            }
        }
        .padding(.top, 3)
    }
}

/// The totals as figures with their words under them
private struct StatsFigures: View {
    let totals: PuzzlingMoment.Totals?
    let stacked: Bool
    var withSolved = false

    var body: some View {
        let layout = stacked ? AnyLayout(VStackLayout(alignment: .leading, spacing: 8)) : AnyLayout(HStackLayout(spacing: 10))
        if let totals {
            layout {
                if withSolved {
                    StatsFigure(value: WidgetFormat.number(totals.solved), label: Text("stats.solved \(totals.solved)"))
                }
                if totals.pieces > 0 {
                    StatsFigure(value: StatsFormat.pieces(totals.pieces), label: Text("stats.pieces \(totals.pieces)"))
                }
                if totals.seconds > 0 {
                    StatsFigure(value: StatsFormat.time(totals.seconds), label: Text("stats.time"))
                }
            }
            .frame(maxWidth: .infinity, maxHeight: .infinity, alignment: .leading)
        }
    }
}

private struct StatsFigure: View {
    let value: String
    let label: Text
    @Environment(\.colorScheme) private var scheme

    var body: some View {
        VStack(alignment: .leading, spacing: 0) {
            Text(verbatim: value)
                .font(.system(size: 22, weight: .heavy, design: .rounded))
                .monospacedDigit()
                .foregroundStyle(WidgetBrand.ink(scheme))
                .lineLimit(1)
                .minimumScaleFactor(0.5)
                .widgetAccentable()
            label
                .font(.system(size: 12, weight: .medium, design: .rounded))
                .foregroundStyle(WidgetBrand.secondary(scheme))
                .lineLimit(1)
                .minimumScaleFactor(0.6)
        }
        .frame(maxWidth: .infinity, alignment: .leading)
        .privacySensitive()
        .accessibilityElement(children: .combine)
    }
}

/// The month's active days or the year's bars (members)
private struct StatsChart: View {
    let moment: PuzzlingMoment
    /// Large: the days' and months' names and numbers too
    let detailed: Bool
    @Environment(\.redactionReasons) private var redaction

    var body: some View {
        // Shapes are not redacted by the system: a locked phone gets the empty calendar or flat bars
        let hidden = redaction.contains(.privacy)
        if moment.period == .month {
            StatsCalendar(today: moment.today, active: hidden ? [] : moment.activeDays ?? [], detailed: detailed)
        } else {
            StatsBars(months: hidden ? Array(repeating: 0, count: 12) : moment.perMonth ?? [], current: moment.today.month, detailed: detailed)
        }
    }
}

private struct StatsCalendar: View {
    let today: PuzzlingDay
    let active: Set<Int>
    let detailed: Bool
    @Environment(\.colorScheme) private var scheme
    @Environment(\.widgetRenderingMode) private var rendering

    var body: some View {
        // The week starts where the player's phone starts it
        let first = Calendar.current.firstWeekday
        let offset = (PuzzlingDay(year: today.year, month: today.month, day: 1).weekday - first + 7) % 7
        let days = today.daysInMonth
        let weeks = (offset + days + 6) / 7

        VStack(spacing: detailed ? 3 : 4) {
            if detailed {
                HStack(spacing: 0) {
                    ForEach(Array(StatsFormat.weekdays(from: first).enumerated()), id: \.offset) { _, name in
                        Text(verbatim: name)
                            .font(.system(size: 10, weight: .bold, design: .rounded))
                            .foregroundStyle(WidgetBrand.secondary(scheme))
                            .frame(maxWidth: .infinity)
                    }
                }
            }
            ForEach(0..<weeks, id: \.self) { week in
                HStack(spacing: 0) {
                    ForEach(0..<7, id: \.self) { column in
                        let day = week * 7 + column - offset + 1
                        cell(day, exists: (1 ... days).contains(day)).frame(maxWidth: .infinity, maxHeight: .infinity)
                    }
                }
            }
        }
        .accessibilityElement(children: .ignore)
        .accessibilityLabel(Text("stats.active_days \(active.count)"))
    }

    @ViewBuilder
    private func cell(_ day: Int, exists: Bool) -> some View {
        if exists {
            let solved = active.contains(day)
            ZStack {
                if solved {
                    // Tinted: every colour becomes one, so the fill steps back and the number stays readable
                    Circle().fill(WidgetBrand.coral.opacity(rendering == .fullColor || !detailed ? 1 : 0.35)).widgetAccentable()
                } else if !detailed {
                    Circle().fill(WidgetBrand.ink(scheme).opacity(day > today.day ? 0.07 : 0.14))
                }
                if day == today.day {
                    Circle().strokeBorder(WidgetBrand.ink(scheme), lineWidth: 1.5)
                }
                if detailed {
                    Text(verbatim: String(day))
                        .font(.system(size: 11, weight: solved ? .heavy : .medium, design: .rounded))
                        .monospacedDigit()
                        .foregroundStyle(solved && rendering == .fullColor ? WidgetBrand.navyInk : WidgetBrand.ink(scheme).opacity(day > today.day ? 0.4 : 0.85))
                        .minimumScaleFactor(0.6)
                }
            }
            .aspectRatio(1, contentMode: .fit)
        } else {
            Color.clear
        }
    }
}

private struct StatsBars: View {
    let months: [Int]
    let current: Int
    let detailed: Bool
    @Environment(\.colorScheme) private var scheme

    var body: some View {
        let top = max(months.max() ?? 0, 1)
        HStack(alignment: .bottom, spacing: detailed ? 6 : 4) {
            ForEach(Array(months.enumerated()), id: \.offset) { index, solved in
                VStack(spacing: 3) {
                    if detailed {
                        Text(verbatim: solved > 0 ? String(solved) : " ")
                            .font(.system(size: 10, weight: .bold, design: .rounded))
                            .monospacedDigit()
                            .foregroundStyle(WidgetBrand.ink(scheme))
                            .lineLimit(1)
                            .minimumScaleFactor(0.5)
                    }
                    GeometryReader { space in
                        VStack(spacing: 0) {
                            Spacer(minLength: 0)
                            RoundedRectangle(cornerRadius: 3, style: .continuous)
                                .fill(index + 1 == current ? WidgetBrand.coral : WidgetBrand.ink(scheme).opacity(solved > 0 ? 0.35 : 0.12))
                                .frame(height: max(3, space.size.height * CGFloat(solved) / CGFloat(top)))
                                .widgetAccentable(index + 1 == current)
                        }
                    }
                    Text(verbatim: StatsFormat.monthInitial(index + 1))
                        .font(.system(size: detailed ? 10 : 8, weight: .bold, design: .rounded))
                        .foregroundStyle(WidgetBrand.secondary(scheme))
                        .lineLimit(1)
                        .minimumScaleFactor(0.6)
                }
                .frame(maxWidth: .infinity)
            }
        }
        .accessibilityElement(children: .ignore)
        .accessibilityLabel(Text("stats.year_bars \(months.filter { $0 > 0 }.count)"))
    }
}

extension WidgetBrand {
    /// The number on a coral day: navy reads on coral (5:1), white does not (2.8:1)
    fileprivate static let navyInk = Color(red: 24 / 255, green: 28 / 255, blue: 72 / 255)
}

// MARK: - Lock screen

/// A member's streak, else the period's solved count
private struct StatsCircular: View {
    let content: MyPuzzlingEntry.Content

    var body: some View {
        ZStack {
            AccessoryWidgetBackground()
            if case .moment(let moment) = content {
                let streak = moment.streak
                VStack(spacing: 0) {
                    Image(systemName: streak == nil ? "puzzlepiece.fill" : "flame.fill")
                        .font(.system(size: 14, weight: .bold))
                        .widgetAccentable()
                    Text(verbatim: WidgetFormat.compact(streak ?? moment.totals?.solved ?? 0))
                        .font(.system(size: 20, weight: .heavy, design: .rounded))
                        .monospacedDigit()
                        .lineLimit(1)
                        .minimumScaleFactor(0.5)
                        .padding(.horizontal, 6)
                        .privacySensitive()
                }
                .accessibilityElement(children: .ignore)
                .accessibilityLabel(streak.map { Text("stats.streak \($0)") } ?? solved(moment))
                .privacySensitive()
            } else {
                Image(systemName: "puzzlepiece.fill")
                    .font(.system(size: 22, weight: .bold))
                    .widgetAccentable()
                    .accessibilityLabel(Text("stats.name"))
            }
        }
    }

    private func solved(_ moment: PuzzlingMoment) -> Text {
        let count = moment.totals?.solved ?? 0
        return Text(verbatim: "\(StatsFormat.title(moment.period, moment.today)): \(count) ") + Text("stats.solved \(count)")
    }
}

private struct StatsRectangular: View {
    let content: MyPuzzlingEntry.Content

    var body: some View {
        VStack(alignment: .leading, spacing: 1) {
            if case .moment(let moment) = content {
                title(Text(verbatim: StatsFormat.title(moment.period, moment.today)))
                Group {
                    if let totals = moment.totals, totals.solved > 0 {
                        (Text(verbatim: WidgetFormat.number(totals.solved) + " ").font(.system(size: 17, weight: .heavy, design: .rounded))
                            + Text("stats.solved \(totals.solved)").font(.system(size: 13, design: .rounded)))
                    } else {
                        Text(moment.period == .month ? "stats.fresh_month" : "stats.fresh_year")
                            .font(.system(size: 15, weight: .heavy, design: .rounded))
                    }
                    if let streak = moment.streak {
                        Text(Image(systemName: "flame.fill")) + Text(verbatim: " ") + Text("stats.streak \(streak)")
                    } else if let totals = moment.totals, totals.pieces > 0 {
                        Text(verbatim: StatsFormat.pieces(totals.pieces) + " ") + Text("stats.pieces \(totals.pieces)")
                    } else {
                        Text("stats.fresh_text")
                    }
                }
                .font(.system(size: 12, design: .rounded))
                .lineLimit(1)
                .minimumScaleFactor(0.6)
                .privacySensitive()
            } else {
                title(Text("stats.name"))
                Text(content == .signedOut ? "stats.signed_out" : "stats.waiting")
                    .font(.system(size: 12, design: .rounded))
                    .lineLimit(2)
                    .minimumScaleFactor(0.7)
            }
        }
        .frame(maxWidth: .infinity, alignment: .leading)
        .accessibilityElement(children: .combine)
    }

    private func title(_ text: Text) -> some View {
        Label { text } icon: { Image(systemName: "puzzlepiece.extension.fill") }
            .font(.system(size: 12, weight: .semibold, design: .rounded))
            .widgetAccentable()
            .lineLimit(1)
            .minimumScaleFactor(0.7)
    }
}
