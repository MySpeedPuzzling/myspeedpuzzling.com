import SwiftUI
import WidgetKit

/// The quick-add widget (docs/features/mobile-apps/widget.md "Quick-add widget"): Add time in one tap - small and on
/// the lock screen the whole widget is the button (`widgetURL`), medium adds Stopwatch and Scan (one `Link` each).
/// Nothing is fetched and nothing is personal: a tap opens `com.myspeedpuzzling.app:/widget/shortcut/<name>`, which the
/// app routes exactly like its home-screen quick action of that name (ios/MySpeedPuzzling/WidgetLink.swift).
struct QuickAddWidget: Widget {
    /// Permanent: placed widgets are found by it
    let kind = "QuickAddWidget"

    var body: some WidgetConfiguration {
        StaticConfiguration(kind: kind, provider: QuickAddProvider()) { entry in
            QuickAddWidgetView().environment(\.locale, WidgetLanguage.refresh())
        }
        .configurationDisplayName(Text("quickadd.name"))
        .description(Text("quickadd.description"))
        .supportedFamilies([.systemSmall, .systemMedium, .accessoryCircular])
        .contentMarginsDisabled()
    }
}

struct QuickAddEntry: TimelineEntry {
    let date: Date
}

/// One entry for ever: the widget never changes by itself
struct QuickAddProvider: TimelineProvider {
    func placeholder(in context: Context) -> QuickAddEntry {
        QuickAddEntry(date: Date())
    }

    func getSnapshot(in context: Context, completion: @escaping (QuickAddEntry) -> Void) {
        completion(QuickAddEntry(date: Date()))
    }

    func getTimeline(in context: Context, completion: @escaping (Timeline<QuickAddEntry>) -> Void) {
        completion(Timeline(entries: [QuickAddEntry(date: Date())], policy: .never))
    }
}

/// The three actions - the names are the app's quick actions (IncomingLinks.shortcuts), never a URL of the site
enum QuickAddAction: String, CaseIterable {
    case add, stopwatch, scan

    var url: URL {
        URL(string: "com.myspeedpuzzling.app:/widget/shortcut/\(rawValue)")!
    }

    var label: LocalizedStringKey {
        switch self {
        case .add: "quickadd.add"
        case .stopwatch: "quickadd.stopwatch"
        case .scan: "quickadd.scan"
        }
    }

    /// On a card of the medium widget, about 85 pt wide and one line: a word alone where the full name would be cut (de, es, fr)
    var cardLabel: LocalizedStringKey {
        self == .add ? "quickadd.add_card" : label
    }

    /// The same symbols as the quick actions in Info.plist (UIApplicationShortcutItems)
    var symbol: String {
        switch self {
        case .add: "plus"
        case .stopwatch: "stopwatch"
        case .scan: "barcode.viewfinder"
        }
    }
}

struct QuickAddWidgetView: View {
    @Environment(\.widgetFamily) private var family
    @Environment(\.colorScheme) private var scheme

    var body: some View {
        content
            .containerBackground(for: .widget) {
                if family == .accessoryCircular {
                    Color.clear
                } else {
                    WidgetBrand.ground(scheme)
                }
            }
    }

    @ViewBuilder
    private var content: some View {
        switch family {
        case .accessoryCircular:
            QuickAddCircular()
                .widgetURL(QuickAddAction.add.url)
        case .systemMedium:
            QuickAddMedium()
                .padding(14)
        default:
            // A small widget is one tap target: Link is for medium and larger (WidgetKit)
            QuickAddSmall()
                .padding(16)
                .widgetURL(QuickAddAction.add.url)
        }
    }
}

/// The round icon of an action: Add time filled with the brand's coral → indigo, the others a soft coral
private struct QuickAddDisc: View {
    let action: QuickAddAction
    let primary: Bool
    let size: CGFloat
    @Environment(\.colorScheme) private var scheme

    var body: some View {
        ZStack {
            // Only the fill is accented: on a tinted home screen the disc takes the tint and the symbol stays readable
            if primary {
                Circle().fill(LinearGradient(colors: [WidgetBrand.coral, WidgetBrand.indigo], startPoint: .topLeading, endPoint: .bottomTrailing))
                    .widgetAccentable()
            } else {
                Circle().fill(WidgetBrand.coral.opacity(scheme == .dark ? 0.24 : 0.14))
                    .widgetAccentable()
            }
            Image(systemName: action.symbol)
                .font(.system(size: size * 0.44, weight: .bold))
                .foregroundStyle(primary ? Color.white : WidgetBrand.coral)
        }
        .frame(width: size, height: size)
        .accessibilityHidden(true)
    }
}

/// Small: the familiar shortcut tile - the icon top left, the name bottom left, the logo mark top right
private struct QuickAddSmall: View {
    @Environment(\.colorScheme) private var scheme

    var body: some View {
        VStack(alignment: .leading, spacing: 0) {
            HStack(alignment: .top) {
                QuickAddDisc(action: .add, primary: true, size: 52)
                Spacer(minLength: 0)
                Image("WidgetMark")
                    .resizable()
                    .scaledToFit()
                    .frame(width: 22, height: 22)
                    .accessibilityHidden(true)
            }
            Spacer(minLength: 8)
            Text(QuickAddAction.add.label)
                .font(.system(size: 19, weight: .bold, design: .rounded))
                .foregroundStyle(WidgetBrand.ink(scheme))
                .lineLimit(2)
                .minimumScaleFactor(0.75)
        }
        .frame(maxWidth: .infinity, maxHeight: .infinity, alignment: .topLeading)
        .accessibilityElement(children: .combine)
        .accessibilityAddTraits(.isButton)
    }
}

/// Medium: a quiet header and the three actions as cards, each its own tap target
private struct QuickAddMedium: View {
    @Environment(\.colorScheme) private var scheme

    var body: some View {
        VStack(alignment: .leading, spacing: 10) {
            HStack(spacing: 6) {
                Image("WidgetMark")
                    .resizable()
                    .scaledToFit()
                    .frame(width: 20, height: 20)
                    .accessibilityHidden(true)
                Text("quickadd.name")
                    .font(.system(size: 11, weight: .bold, design: .rounded))
                    .textCase(.uppercase)
                    .foregroundStyle(WidgetBrand.secondary(scheme))
                    .lineLimit(1)
            }
            HStack(spacing: 10) {
                ForEach(QuickAddAction.allCases, id: \.self) { action in
                    Link(destination: action.url) {
                        QuickAddCard(action: action)
                    }
                }
            }
        }
        .frame(maxWidth: .infinity, maxHeight: .infinity, alignment: .topLeading)
    }
}

private struct QuickAddCard: View {
    let action: QuickAddAction
    @Environment(\.colorScheme) private var scheme

    var body: some View {
        VStack(spacing: 8) {
            QuickAddDisc(action: action, primary: action == .add, size: 40)
            Text(action.cardLabel)
                .font(.system(size: 13, weight: .semibold, design: .rounded))
                .foregroundStyle(WidgetBrand.ink(scheme))
                .lineLimit(1)
                .minimumScaleFactor(0.7)
        }
        .padding(.horizontal, 6)
        .frame(maxWidth: .infinity, maxHeight: .infinity)
        .background(
            // White on the pastel ground gets the soft card shadow; at night a light veil on navy
            RoundedRectangle(cornerRadius: 16, style: .continuous)
                .fill(scheme == .dark ? Color.white.opacity(0.10) : Color.white.opacity(0.9))
                .shadow(color: scheme == .dark ? .clear : WidgetBrand.navy.opacity(0.12), radius: 6, x: 0, y: 2)
        )
        .accessibilityElement(children: .ignore)
        .accessibilityLabel(Text(action.label))
        .accessibilityAddTraits(.isButton)
    }
}

/// Lock screen: Add time, monochrome like every accessory
private struct QuickAddCircular: View {
    var body: some View {
        ZStack {
            AccessoryWidgetBackground()
            VStack(spacing: 1) {
                Image(systemName: "plus")
                    .font(.system(size: 20, weight: .bold))
                    .widgetAccentable()
                Text("quickadd.add_short")
                    .font(.system(size: 10, weight: .semibold, design: .rounded))
                    .lineLimit(1)
                    .minimumScaleFactor(0.6)
                    .padding(.horizontal, 6)
            }
        }
        .accessibilityElement(children: .ignore)
        .accessibilityLabel(Text("quickadd.add"))
    }
}

#Preview(as: .systemSmall) {
    QuickAddWidget()
} timeline: {
    QuickAddEntry(date: .now)
}

#Preview(as: .systemMedium) {
    QuickAddWidget()
} timeline: {
    QuickAddEntry(date: .now)
}

#Preview(as: .accessoryCircular) {
    QuickAddWidget()
} timeline: {
    QuickAddEntry(date: .now)
}
