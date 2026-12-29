import SwiftUI
import WidgetKit

/// "People you follow" (docs/features/mobile-apps/widget.md "Puzzlers I follow on iOS"): the newest results of the
/// puzzlers the signed-in player follows - small 1, medium 2, large 5, the lock screen 1 - as Android's FollowingWidget.
/// The rows are `following[]` of the same answer as My puzzling (`me_v1.json`, the token of the shared Keychain); the server
/// leaves out what the player may not see (private players, blocks, secret puzzles, hidden results). A tap opens the
/// catch-up feed of the followed puzzlers in the Home tab (ios/MySpeedPuzzling/WidgetLink.swift).
struct FollowingWidget: Widget {
    let kind = WidgetKinds.following

    var body: some WidgetConfiguration {
        StaticConfiguration(kind: kind, provider: FollowingProvider()) { entry in
            FollowingView(entry: entry).environment(\.locale, WidgetLanguage.refresh())
        }
        .configurationDisplayName(Text("following.name"))
        .description(Text("following.description"))
        .supportedFamilies([.systemSmall, .systemMedium, .systemLarge, .accessoryRectangular])
        .contentMarginsDisabled()
    }
}

// MARK: - Timeline

struct FollowingEntry: TimelineEntry {
    typealias Content = FollowingContent

    let date: Date
    let content: Content

    var url: URL { content.link }

    static func from(_ result: PuzzlingStatsLoader.Result, at date: Date) -> FollowingEntry {
        FollowingEntry(date: date, content: .of(result))
    }

    /// The gallery and the placeholder: made-up puzzlers, never anybody's real results
    static func example(now: Date = Date()) -> FollowingEntry {
        let stamp = { (minutes: Double) in now.addingTimeInterval(-minutes * 60).formatted(.iso8601) }
        return FollowingEntry(date: now, content: .results([
            FollowedResult(players: ["Anna"], groupSize: 1, country: "cz", puzzle: "Sunset Harbour", brand: "Ravensburger", pieces: 500, seconds: 2843, at: stamp(12)),
            FollowedResult(players: ["Ben", "Clara"], groupSize: 2, country: nil, puzzle: "Alpine Lake", brand: "Pintoo", pieces: 1000, seconds: 6125, at: stamp(48)),
            FollowedResult(players: ["Daniel"], groupSize: 1, country: "de", puzzle: "Spring Meadow", brand: "Schmidt", pieces: 500, seconds: 3310, at: stamp(95)),
            FollowedResult(players: ["Eva"], groupSize: 1, country: "fr", puzzle: "Old Town", brand: "Clementoni", pieces: 1000, seconds: nil, piecesPlaced: 640, at: stamp(140)),
            FollowedResult(players: ["Finn"], groupSize: 1, country: "dk", puzzle: "Night Train", brand: "Trefl", pieces: 500, seconds: 4021, at: stamp(180)),
        ]))
    }
}

struct FollowingProvider: TimelineProvider {
    func placeholder(in context: Context) -> FollowingEntry {
        .example()
    }

    func getSnapshot(in context: Context, completion: @escaping (FollowingEntry) -> Void) {
        // The gallery never waits for the network: the player's own last rows, else the example
        if context.isPreview {
            if let following = PuzzlingStatsLoader.live.rememberedPayload()?.following, !following.isEmpty {
                completion(FollowingEntry(date: Date(), content: .results(following)))
            } else {
                completion(.example())
            }
            return
        }
        Task {
            completion(.from(await PuzzlingStatsLoader.live.load(), at: Date()))
        }
    }

    func getTimeline(in context: Context, completion: @escaping (Timeline<FollowingEntry>) -> Void) {
        Task {
            let result = await PuzzlingStatsLoader.live.load()
            // Now and the next midnight: a time of yesterday then shows its day instead of its clock time
            let now = Date()
            let midnight = Calendar.current.startOfDay(for: now).addingTimeInterval(86_400 + 60)
            let dates = midnight < result.nextRefresh ? [now, midnight] : [now]
            completion(Timeline(entries: dates.map { FollowingEntry.from(result, at: $0) }, policy: .after(result.nextRefresh)))
        }
    }
}

// MARK: - Words

enum FollowingFormat {
    /// The time, "640/1000" for an unfinished result, nil for a relax solve - as Android
    static func value(_ result: FollowedResult) -> String? {
        if let seconds = result.seconds { return WidgetFormat.duration(seconds) }
        if let placed = result.piecesPlaced { return "\(WidgetFormat.number(placed))/\(WidgetFormat.number(result.pieces))" }
        return nil
    }

    /// When it was added: the clock time today, else the day ("18 Dec")
    static func when(_ result: FollowedResult, now: Date) -> String? {
        guard let date = result.addedAt else { return nil }
        if Calendar.current.isDate(date, inSameDayAs: now) {
            return date.formatted(Date.FormatStyle(date: .omitted, time: .shortened).locale(WidgetLanguage.current))
        }
        return date.formatted(Date.FormatStyle().day().month(.abbreviated).locale(WidgetLanguage.current))
    }

    static func who(_ result: FollowedResult) -> String {
        WidgetFormat.flag(result.country) + result.names
    }
}

// MARK: - Views

struct FollowingView: View {
    let entry: FollowingEntry
    @Environment(\.widgetFamily) private var family
    @Environment(\.colorScheme) private var scheme

    var body: some View {
        content
            .widgetURL(entry.url)
            .containerBackground(for: .widget) {
                if family == .accessoryRectangular {
                    Color.clear
                } else {
                    WidgetBrand.ground(scheme)
                }
            }
    }

    @ViewBuilder
    private var content: some View {
        switch family {
        case .accessoryRectangular:
            FollowingRectangular(entry: entry)
        default:
            if case .results(let results) = entry.content, !results.isEmpty {
                switch family {
                case .systemMedium: FollowingList(results: Array(results.prefix(2)), now: entry.date).padding(14)
                case .systemLarge: FollowingList(results: Array(results.prefix(5)), now: entry.date).padding(16)
                default: FollowingSmall(result: results[0], now: entry.date).padding(14)
                }
            } else {
                FollowingMessage(content: entry.content).padding(14)
            }
        }
    }
}

private struct FollowingHeader: View {
    @Environment(\.colorScheme) private var scheme
    @Environment(\.widgetFamily) private var family

    var body: some View {
        HStack(spacing: 6) {
            FollowingMark()
            // The small widget has room for one short word ("Following")
            Text(family == .systemSmall ? "following.short" : "following.name")
                .font(.system(size: 11, weight: .bold, design: .rounded))
                .textCase(.uppercase)
                .foregroundStyle(WidgetBrand.secondary(scheme))
                .lineLimit(1)
                .minimumScaleFactor(0.7)
            Spacer(minLength: 0)
        }
    }
}

private struct FollowingMark: View {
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

/// Signed out, nothing yet, or nobody followed has a new result
private struct FollowingMessage: View {
    let content: FollowingEntry.Content
    @Environment(\.widgetFamily) private var family
    @Environment(\.colorScheme) private var scheme

    var body: some View {
        VStack(alignment: .leading, spacing: 0) {
            FollowingHeader()
            Spacer(minLength: 8)
            Image(systemName: "person.2.fill")
                .font(.system(size: family == .systemSmall ? 22 : 30, weight: .semibold))
                .foregroundStyle(WidgetBrand.numberGradient)
                .widgetAccentable()
                .accessibilityHidden(true)
            // Icon and words stay together in the middle of the tall one
            if family == .systemLarge { Spacer().frame(height: 12) } else { Spacer(minLength: 6) }
            Text(words)
                .font(.system(size: family == .systemSmall ? 13 : 15, weight: .medium, design: .rounded))
                .foregroundStyle(WidgetBrand.ink(scheme))
                .minimumScaleFactor(0.7)
            if family == .systemLarge { Spacer(minLength: 8) }
        }
        .frame(maxWidth: .infinity, maxHeight: .infinity, alignment: .topLeading)
        .accessibilityElement(children: .combine)
    }

    private var words: LocalizedStringKey {
        switch content {
        case .signedOut: "following.signed_out"
        case .waiting: "following.waiting"
        case .results: "following.empty"
        }
    }
}

/// One result, the time large
private struct FollowingSmall: View {
    let result: FollowedResult
    let now: Date
    @Environment(\.colorScheme) private var scheme

    var body: some View {
        VStack(alignment: .leading, spacing: 0) {
            FollowingHeader()
            Spacer(minLength: 4)
            Group {
                if let value = FollowingFormat.value(result) {
                    Text(verbatim: value)
                        .font(.system(size: 30, weight: .heavy, design: .rounded))
                        .monospacedDigit()
                        .foregroundStyle(WidgetBrand.numberGradient)
                        .widgetAccentable()
                } else {
                    Image(systemName: "checkmark.circle.fill")
                        .font(.system(size: 28, weight: .semibold))
                        .foregroundStyle(WidgetBrand.numberGradient)
                        .widgetAccentable()
                }
            }
            .lineLimit(1)
            .minimumScaleFactor(0.5)
            Spacer(minLength: 4)
            Text(verbatim: FollowingFormat.who(result))
                .font(.system(size: 13, weight: .semibold, design: .rounded))
                .foregroundStyle(WidgetBrand.ink(scheme))
                .lineLimit(1)
            Text(verbatim: result.puzzle)
                .font(.system(size: 12, design: .rounded))
                .foregroundStyle(WidgetBrand.secondary(scheme))
                .lineLimit(1)
            (Text("widget.fastest_pieces \(WidgetFormat.number(result.pieces))") + Text(verbatim: FollowingFormat.when(result, now: now).map { " · \($0)" } ?? ""))
                .font(.system(size: 11, design: .rounded))
                .foregroundStyle(WidgetBrand.secondary(scheme))
                .lineLimit(1)
                .minimumScaleFactor(0.8)
        }
        .frame(maxWidth: .infinity, maxHeight: .infinity, alignment: .topLeading)
        .privacySensitive()
        .accessibilityElement(children: .combine)
    }
}

/// Two or five results, one card each
private struct FollowingList: View {
    let results: [FollowedResult]
    let now: Date
    @Environment(\.widgetFamily) private var family

    var body: some View {
        VStack(alignment: .leading, spacing: 6) {
            FollowingHeader()
            ForEach(Array(results.enumerated()), id: \.offset) { _, result in
                FollowingRow(result: result, now: now, roomy: family == .systemLarge)
            }
            Spacer(minLength: 0)
        }
        .frame(maxWidth: .infinity, maxHeight: .infinity, alignment: .topLeading)
    }
}

private struct FollowingRow: View {
    let result: FollowedResult
    let now: Date
    let roomy: Bool
    @Environment(\.colorScheme) private var scheme

    var body: some View {
        HStack(spacing: 8) {
            VStack(alignment: .leading, spacing: 1) {
                Text(verbatim: FollowingFormat.who(result))
                    .font(.system(size: 13, weight: .semibold, design: .rounded))
                    .foregroundStyle(WidgetBrand.ink(scheme))
                    .lineLimit(1)
                (Text(verbatim: result.puzzle + " · ") + Text("widget.fastest_pieces \(WidgetFormat.number(result.pieces))"))
                    .font(.system(size: 11, design: .rounded))
                    .foregroundStyle(WidgetBrand.secondary(scheme))
                    .lineLimit(1)
            }
            .frame(maxWidth: .infinity, alignment: .leading)
            VStack(alignment: .trailing, spacing: 1) {
                if let value = FollowingFormat.value(result) {
                    Text(verbatim: value)
                        .font(.system(size: 15, weight: .heavy, design: .rounded))
                        .monospacedDigit()
                        .foregroundStyle(WidgetBrand.ink(scheme))
                        .widgetAccentable()
                }
                if let when = FollowingFormat.when(result, now: now) {
                    Text(verbatim: when)
                        .font(.system(size: 11, design: .rounded))
                        .foregroundStyle(WidgetBrand.secondary(scheme))
                }
            }
            .lineLimit(1)
            .fixedSize()
        }
        .padding(.horizontal, 10)
        .padding(.vertical, 6)
        // The large one shares its height between the cards: five fill it on every iPhone, a few stay cards
        .frame(maxHeight: roomy ? 64 : nil)
        .background(RoundedRectangle(cornerRadius: 12, style: .continuous).fill(WidgetBrand.card(scheme)))
        .privacySensitive()
        .accessibilityElement(children: .combine)
    }
}

/// The lock screen: the newest result in three lines
private struct FollowingRectangular: View {
    let entry: FollowingEntry

    var body: some View {
        VStack(alignment: .leading, spacing: 0) {
            Label("following.short", systemImage: "person.2.fill")
                .font(.system(size: 12, weight: .semibold, design: .rounded))
                .widgetAccentable()
                .lineLimit(1)
            if case .results(let results) = entry.content, let result = results.first {
                (Text(verbatim: FollowingFormat.value(result).map { $0 + " " } ?? "").fontWeight(.bold) + Text(verbatim: FollowingFormat.who(result)))
                    .font(.system(size: 14, design: .rounded))
                    .lineLimit(1)
                    .privacySensitive()
                Text(verbatim: result.puzzle)
                    .font(.system(size: 12, design: .rounded))
                    .foregroundStyle(.secondary)
                    .lineLimit(1)
                    .privacySensitive()
            } else {
                Text(entry.content == .signedOut ? "following.signed_out" : entry.content == .waiting ? "following.waiting" : "following.empty")
                    .font(.system(size: 12, design: .rounded))
                    .foregroundStyle(.secondary)
                    .lineLimit(3)
                    .minimumScaleFactor(0.75)
            }
        }
        .frame(maxWidth: .infinity, alignment: .leading)
        .accessibilityElement(children: .combine)
    }
}

#Preview(as: .systemSmall) {
    FollowingWidget()
} timeline: {
    FollowingEntry.example()
    FollowingEntry(date: Date(), content: .results([]))
    FollowingEntry(date: Date(), content: .signedOut)
}

#Preview(as: .systemMedium) {
    FollowingWidget()
} timeline: {
    FollowingEntry.example()
}

#Preview(as: .systemLarge) {
    FollowingWidget()
} timeline: {
    FollowingEntry.example()
}
