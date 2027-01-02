import SwiftUI
import WidgetKit

/// The home-screen widget: the community's last 24 hours (docs/features/mobile-apps/widget.md). It fetches the public
/// snapshot itself every ~30 minutes (the server can ask for less often), nothing personal.
@main
struct MySpeedPuzzlingWidgets: WidgetBundle {
    var body: some Widget {
        CommunityWidget()
        QuickAddWidget()
        MyPuzzlingWidget()
        FollowingWidget()
        LiveCardWidget()
        if #available(iOS 18.0, *) {
            StopwatchControl()
        }
    }
}

struct CommunityWidget: Widget {
    let kind = "CommunityWidget"

    var body: some WidgetConfiguration {
        StaticConfiguration(kind: kind, provider: CommunityProvider()) { entry in
            CommunityWidgetView(entry: entry).environment(\.locale, WidgetLanguage.refresh())
        }
        .configurationDisplayName(Text("widget.name"))
        .description(Text("widget.description"))
        .supportedFamilies([.systemSmall, .systemMedium, .systemLarge, .accessoryRectangular, .accessoryInline])
        .contentMarginsDisabled()
    }
}

struct CommunityEntry: TimelineEntry {
    let date: Date
    let snapshot: CommunitySnapshot?
}

struct CommunityProvider: TimelineProvider {
    func placeholder(in context: Context) -> CommunityEntry {
        CommunityEntry(date: Date(), snapshot: .preview)
    }

    func getSnapshot(in context: Context, completion: @escaping (CommunityEntry) -> Void) {
        if context.isPreview {
            completion(CommunityEntry(date: Date(), snapshot: CommunitySnapshotLoader.cached() ?? .preview))
            return
        }
        Task {
            let result = await CommunitySnapshotLoader.load()
            completion(CommunityEntry(date: Date(), snapshot: result.snapshot))
        }
    }

    func getTimeline(in context: Context, completion: @escaping (Timeline<CommunityEntry>) -> Void) {
        Task {
            let result = await CommunitySnapshotLoader.load()
            completion(Timeline(entries: [CommunityEntry(date: Date(), snapshot: result.snapshot)], policy: .after(result.nextRefresh)))
        }
    }
}

// MARK: - Look

/// The brand (assets/styles/_variables.scss, tools/store-assets): coral, indigo, navy; the light ground is the
/// Prism tint of the app icon, the dark one a deep navy
enum WidgetBrand {
    static let coral = Color(red: 254 / 255, green: 105 / 255, blue: 106 / 255)
    static let indigo = Color(red: 78 / 255, green: 84 / 255, blue: 200 / 255)
    static let navy = Color(red: 44 / 255, green: 54 / 255, blue: 121 / 255)

    static func ground(_ scheme: ColorScheme) -> LinearGradient {
        let colors: [Color] = scheme == .dark
            ? [Color(red: 0.16, green: 0.15, blue: 0.33), Color(red: 0.10, green: 0.13, blue: 0.30), Color(red: 0.07, green: 0.08, blue: 0.20)]
            : [Color(red: 1.0, green: 0.894, blue: 0.918), Color(red: 0.886, green: 0.957, blue: 0.976), Color(red: 0.918, green: 0.878, blue: 1.0)]
        return LinearGradient(colors: colors, startPoint: .topLeading, endPoint: .bottomTrailing)
    }

    static func ink(_ scheme: ColorScheme) -> Color {
        scheme == .dark ? .white : navy
    }

    static func secondary(_ scheme: ColorScheme) -> Color {
        scheme == .dark ? Color.white.opacity(0.72) : navy.opacity(0.72)
    }

    static func card(_ scheme: ColorScheme) -> Color {
        scheme == .dark ? Color.white.opacity(0.09) : Color.white.opacity(0.62)
    }

    static let numberGradient = LinearGradient(colors: [coral, indigo], startPoint: .leading, endPoint: .trailing)
}

enum WidgetFormat {
    /// 31:43 or 1:02:03
    static func duration(_ seconds: Int) -> String {
        let hours = seconds / 3600
        let minutes = (seconds % 3600) / 60
        let rest = seconds % 60
        return hours > 0
            ? String(format: "%d:%02d:%02d", hours, minutes, rest)
            : String(format: "%d:%02d", minutes, rest)
    }

    /// The flag of a two-letter country code, nothing for anything else
    static func flag(_ code: String?) -> String {
        guard let code, code.count == 2, code.allSatisfy({ $0.isASCII && $0.isLetter }) else { return "" }
        let scalars = code.uppercased().unicodeScalars.compactMap { UnicodeScalar(127_397 + $0.value) }
        return String(String.UnicodeScalarView(scalars)) + " "
    }

    static func number(_ value: Int) -> String {
        PlainNumber.text(value)
    }

    static func compact(_ value: Int) -> String {
        value.formatted(.number.notation(.compactName).precision(.fractionLength(0 ... 1)).locale(WidgetLanguage.current))
    }
}

// MARK: - Views

struct CommunityWidgetView: View {
    let entry: CommunityEntry
    @Environment(\.widgetFamily) private var family
    @Environment(\.colorScheme) private var scheme

    var body: some View {
        content
            .widgetURL(WidgetEnvironment.communityTabURL)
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
        case .accessoryInline:
            InlineView(snapshot: entry.snapshot)
        case .accessoryRectangular:
            RectangularView(snapshot: entry.snapshot)
        case .systemMedium:
            MediumView(snapshot: entry.snapshot).padding(14)
        case .systemLarge:
            LargeView(snapshot: entry.snapshot).padding(16)
        default:
            SmallView(snapshot: entry.snapshot).padding(14)
        }
    }
}

private struct Header: View {
    @Environment(\.colorScheme) private var scheme

    var body: some View {
        HStack(spacing: 6) {
            Image("WidgetMark")
                .resizable()
                .scaledToFit()
                .frame(width: 22, height: 22)
            Text("widget.last24h")
                .font(.system(size: 11, weight: .bold, design: .rounded))
                .textCase(.uppercase)
                .foregroundStyle(WidgetBrand.secondary(scheme))
                .lineLimit(1)
                .minimumScaleFactor(0.7)
            Spacer(minLength: 0)
        }
    }
}

private struct SolvedNumber: View {
    let numbers: CommunitySnapshot.Numbers
    var size: CGFloat = 36
    @Environment(\.colorScheme) private var scheme

    var body: some View {
        VStack(alignment: .leading, spacing: 0) {
            Text(verbatim: WidgetFormat.number(numbers.solved))
                .font(.system(size: size, weight: .heavy, design: .rounded))
                .monospacedDigit()
                .foregroundStyle(WidgetBrand.numberGradient)
                .lineLimit(1)
                .minimumScaleFactor(0.5)
                .contentTransition(.numericText())
            Text("widget.solved")
                .font(.system(size: 13, weight: .semibold, design: .rounded))
                .foregroundStyle(WidgetBrand.ink(scheme))
                .lineLimit(1)
                .minimumScaleFactor(0.7)
        }
    }
}

private struct StatLine: View {
    let symbol: String
    let value: String
    let label: LocalizedStringKey
    @Environment(\.colorScheme) private var scheme

    var body: some View {
        HStack(spacing: 4) {
            Image(systemName: symbol)
                .font(.system(size: 10, weight: .bold))
                .foregroundStyle(WidgetBrand.coral)
                .frame(width: 14)
            (Text(verbatim: value).fontWeight(.bold) + Text(verbatim: " ") + Text(label))
                .font(.system(size: 12, design: .rounded))
                .foregroundStyle(WidgetBrand.secondary(scheme))
                .lineLimit(1)
                .minimumScaleFactor(0.7)
        }
    }
}

private struct Unavailable: View {
    @Environment(\.colorScheme) private var scheme

    var body: some View {
        Text("widget.unavailable")
            .font(.system(size: 13, weight: .medium, design: .rounded))
            .foregroundStyle(WidgetBrand.secondary(scheme))
            .frame(maxWidth: .infinity, maxHeight: .infinity, alignment: .leading)
    }
}

private struct SmallView: View {
    let snapshot: CommunitySnapshot?

    var body: some View {
        VStack(alignment: .leading, spacing: 0) {
            Header()
            if let snapshot {
                Spacer(minLength: 4)
                SolvedNumber(numbers: snapshot.last24h)
                Spacer(minLength: 6)
                StatLine(symbol: "person.2.fill", value: WidgetFormat.number(snapshot.last24h.puzzlers), label: "widget.puzzlers")
                if let fastest = snapshot.fastest, let seconds = fastest.seconds {
                    StatLine(symbol: "bolt.fill", value: WidgetFormat.duration(seconds), label: "widget.fastest_pieces \(WidgetFormat.number(fastest.pieces))")
                } else {
                    StatLine(symbol: "puzzlepiece.fill", value: WidgetFormat.compact(snapshot.last24h.pieces), label: "widget.pieces")
                }
            } else {
                Unavailable()
            }
        }
        .frame(maxWidth: .infinity, maxHeight: .infinity, alignment: .topLeading)
    }
}

private struct HighlightCard: View {
    let snapshot: CommunitySnapshot
    @Environment(\.colorScheme) private var scheme

    var body: some View {
        VStack(alignment: .leading, spacing: 2) {
            if let fastest = snapshot.fastest, let seconds = fastest.seconds {
                Label("widget.fastest", systemImage: "bolt.fill")
                    .font(.system(size: 10, weight: .bold, design: .rounded))
                    .textCase(.uppercase)
                    .foregroundStyle(WidgetBrand.coral)
                    .lineLimit(1)
                Text(verbatim: WidgetFormat.duration(seconds))
                    .font(.system(size: 30, weight: .heavy, design: .rounded))
                    .monospacedDigit()
                    .foregroundStyle(WidgetBrand.ink(scheme))
                    .lineLimit(1)
                    .minimumScaleFactor(0.6)
                SolveCaption(solve: fastest)
            } else if let mostSolved = snapshot.mostSolved {
                Label("widget.most_solved", systemImage: "flame.fill")
                    .font(.system(size: 10, weight: .bold, design: .rounded))
                    .textCase(.uppercase)
                    .foregroundStyle(WidgetBrand.coral)
                    .lineLimit(1)
                Text("widget.solved_times \(WidgetFormat.number(mostSolved.solves))")
                    .font(.system(size: 26, weight: .heavy, design: .rounded))
                    .monospacedDigit()
                    .foregroundStyle(WidgetBrand.ink(scheme))
                    .lineLimit(1)
                    .minimumScaleFactor(0.6)
                Text(verbatim: mostSolved.puzzle)
                    .font(.system(size: 13, weight: .semibold, design: .rounded))
                    .foregroundStyle(WidgetBrand.ink(scheme))
                    .lineLimit(2)
                (Text("widget.fastest_pieces \(WidgetFormat.number(mostSolved.pieces))") + Text(verbatim: mostSolved.brand.map { " · \($0)" } ?? ""))
                    .font(.system(size: 11, design: .rounded))
                    .foregroundStyle(WidgetBrand.secondary(scheme))
                    .lineLimit(1)
            } else if let latest = snapshot.latest.first {
                Label("widget.latest", systemImage: "sparkles")
                    .font(.system(size: 10, weight: .bold, design: .rounded))
                    .textCase(.uppercase)
                    .foregroundStyle(WidgetBrand.coral)
                    .lineLimit(1)
                Spacer(minLength: 2)
                SolveCaption(solve: latest)
            } else {
                Text("widget.quiet")
                    .font(.system(size: 13, weight: .semibold, design: .rounded))
                    .foregroundStyle(WidgetBrand.ink(scheme))
            }
        }
        .padding(10)
        .frame(maxWidth: .infinity, maxHeight: .infinity, alignment: .topLeading)
        .background(RoundedRectangle(cornerRadius: 14, style: .continuous).fill(WidgetBrand.card(scheme)))
    }
}

private struct SolveCaption: View {
    let solve: CommunitySnapshot.Solve
    @Environment(\.colorScheme) private var scheme

    var body: some View {
        VStack(alignment: .leading, spacing: 1) {
            Text(verbatim: solve.puzzle)
                .font(.system(size: 13, weight: .semibold, design: .rounded))
                .foregroundStyle(WidgetBrand.ink(scheme))
                .lineLimit(1)
            Text(verbatim: WidgetFormat.flag(solve.country) + solve.player)
                .font(.system(size: 12, design: .rounded))
                .foregroundStyle(WidgetBrand.secondary(scheme))
                .lineLimit(1)
            (Text("widget.fastest_pieces \(WidgetFormat.number(solve.pieces))") + Text(verbatim: solve.brand.map { " · \($0)" } ?? ""))
                .font(.system(size: 11, design: .rounded))
                .foregroundStyle(WidgetBrand.secondary(scheme))
                .lineLimit(1)
        }
    }
}

private struct MediumView: View {
    let snapshot: CommunitySnapshot?

    var body: some View {
        if let snapshot {
            HStack(spacing: 12) {
                VStack(alignment: .leading, spacing: 0) {
                    Header()
                    Spacer(minLength: 4)
                    SolvedNumber(numbers: snapshot.last24h)
                    Spacer(minLength: 6)
                    StatLine(symbol: "person.2.fill", value: WidgetFormat.number(snapshot.last24h.puzzlers), label: "widget.puzzlers")
                    StatLine(symbol: "puzzlepiece.fill", value: WidgetFormat.compact(snapshot.last24h.pieces), label: "widget.pieces")
                }
                .frame(maxWidth: .infinity, alignment: .leading)
                HighlightCard(snapshot: snapshot)
                    .frame(maxWidth: .infinity)
            }
        } else {
            SmallView(snapshot: nil)
        }
    }
}

private struct LargeView: View {
    let snapshot: CommunitySnapshot?
    @Environment(\.colorScheme) private var scheme

    var body: some View {
        if let snapshot {
            VStack(alignment: .leading, spacing: 10) {
                MediumView(snapshot: snapshot)
                    .frame(height: 140)
                if !snapshot.latest.isEmpty {
                    Label("widget.latest", systemImage: "sparkles")
                        .font(.system(size: 11, weight: .bold, design: .rounded))
                        .textCase(.uppercase)
                        .foregroundStyle(WidgetBrand.coral)
                    ForEach(snapshot.latest, id: \.self) { solve in
                        LatestRow(solve: solve)
                    }
                }
                Spacer(minLength: 0)
                if let allTime = snapshot.allTime {
                    Text("widget.all_time \(WidgetFormat.number(allTime.solved))")
                        .font(.system(size: 11, weight: .medium, design: .rounded))
                        .foregroundStyle(WidgetBrand.secondary(scheme))
                        .frame(maxWidth: .infinity, alignment: .center)
                }
            }
        } else {
            SmallView(snapshot: nil)
        }
    }
}

private struct LatestRow: View {
    let solve: CommunitySnapshot.Solve
    @Environment(\.colorScheme) private var scheme

    var body: some View {
        HStack(alignment: .firstTextBaseline, spacing: 8) {
            VStack(alignment: .leading, spacing: 1) {
                Text(verbatim: WidgetFormat.flag(solve.country) + solve.player)
                    .font(.system(size: 13, weight: .semibold, design: .rounded))
                    .foregroundStyle(WidgetBrand.ink(scheme))
                    .lineLimit(1)
                (Text(verbatim: solve.puzzle + " · ") + Text("widget.fastest_pieces \(WidgetFormat.number(solve.pieces))"))
                    .font(.system(size: 11, design: .rounded))
                    .foregroundStyle(WidgetBrand.secondary(scheme))
                    .lineLimit(1)
            }
            Spacer(minLength: 4)
            VStack(alignment: .trailing, spacing: 1) {
                if let seconds = solve.seconds {
                    Text(verbatim: WidgetFormat.duration(seconds))
                        .font(.system(size: 14, weight: .bold, design: .rounded))
                        .monospacedDigit()
                        .foregroundStyle(WidgetBrand.ink(scheme))
                }
                // The clock time it was added: never wrong between two refreshes, unlike a counting "x min ago"
                Text(solve.at, style: .time)
                    .font(.system(size: 11, design: .rounded))
                    .foregroundStyle(WidgetBrand.secondary(scheme))
                    .lineLimit(1)
            }
        }
        .padding(.vertical, 6)
        .padding(.horizontal, 10)
        .background(RoundedRectangle(cornerRadius: 10, style: .continuous).fill(WidgetBrand.card(scheme)))
    }
}

private struct RectangularView: View {
    let snapshot: CommunitySnapshot?

    var body: some View {
        VStack(alignment: .leading, spacing: 1) {
            Label("widget.last24h", systemImage: "puzzlepiece.extension.fill")
                .font(.system(size: 12, weight: .semibold, design: .rounded))
                .widgetAccentable()
                .lineLimit(1)
            if let snapshot {
                (Text(verbatim: WidgetFormat.number(snapshot.last24h.solved) + " ").font(.system(size: 17, weight: .heavy, design: .rounded))
                    + Text("widget.solved").font(.system(size: 13, design: .rounded)))
                    .lineLimit(1)
                    .minimumScaleFactor(0.7)
                if let fastest = snapshot.fastest, let seconds = fastest.seconds {
                    (Text(Image(systemName: "bolt.fill")) + Text(verbatim: " " + WidgetFormat.duration(seconds) + " · ") + Text("widget.fastest_pieces \(WidgetFormat.number(fastest.pieces))"))
                        .font(.system(size: 12, design: .rounded))
                        .lineLimit(1)
                } else {
                    (Text(verbatim: WidgetFormat.number(snapshot.last24h.puzzlers) + " ") + Text("widget.puzzlers"))
                        .font(.system(size: 12, design: .rounded))
                        .lineLimit(1)
                }
            } else {
                Text(verbatim: "–")
            }
        }
        .frame(maxWidth: .infinity, alignment: .leading)
    }
}

private struct InlineView: View {
    let snapshot: CommunitySnapshot?

    var body: some View {
        if let snapshot {
            Text(Image(systemName: "puzzlepiece.extension.fill")) + Text(verbatim: " " + WidgetFormat.number(snapshot.last24h.solved) + " ") + Text("widget.solved")
        } else {
            Text("widget.name")
        }
    }
}

#Preview(as: .systemMedium) {
    CommunityWidget()
} timeline: {
    CommunityEntry(date: .now, snapshot: .preview)
}
