import ActivityKit
import SwiftUI
import WidgetKit

/// The lock screen card and the Dynamic Island (docs/features/mobile-apps/lock-screen.md "As built on the iPhone"). All its
/// words come ready made in the card; the clocks count by themselves.
struct LiveCardWidget: Widget {
    var body: some WidgetConfiguration { configuration() }

    private func configuration() -> some WidgetConfiguration {
        let card = ActivityConfiguration(for: LiveCardAttributes.self) { context in
            LiveCardSurface(card: context.state, isStale: context.isStale)
                .environment(\.locale, WidgetLanguage.refresh())
        } dynamicIsland: { context in
            LiveCardIsland.island(context.state)
        }
        if #available(iOS 18.0, *) {
            // The Smart Stack of a paired Apple Watch and CarPlay get a layout of their own
            return card.supplementalActivityFamilies([.small, .medium])
        }
        return card
    }
}

/// Lock screen, StandBy, Apple Watch
private struct LiveCardSurface: View {
    let card: LiveCard
    let isStale: Bool

    var body: some View {
        if #available(iOS 18.0, *) {
            LiveCardByFamily(card: card, isStale: isStale)
        } else {
            LiveCardFullSize(card: card, isStale: isStale)
        }
    }
}

@available(iOS 18.0, *)
private struct LiveCardByFamily: View {
    let card: LiveCard
    let isStale: Bool
    @Environment(\.activityFamily) private var family

    var body: some View {
        if family == .small {
            LiveCardSmall(card: card).activityBackgroundTint(LiveCardLook.ground)
        } else {
            LiveCardFullSize(card: card, isStale: isStale)
        }
    }
}

private struct LiveCardFullSize: View {
    let card: LiveCard
    let isStale: Bool
    @Environment(\.isActivityFullscreen) private var isFullscreen

    var body: some View {
        if isFullscreen {
            // StandBy: light on black, as every clock there
            LiveCardTable(card: card).activityBackgroundTint(.black)
        } else {
            LiveCardLockScreen(card: card, isStale: isStale)
                .activityBackgroundTint(LiveCardLook.ground)
                .activitySystemActionForegroundColor(LiveCardLook.ink)
        }
    }
}

/// The Dynamic Island is black on every phone: the dark look's colours
private enum LiveCardIsland {
    static func island(_ card: LiveCard) -> DynamicIsland {
        DynamicIsland {
            DynamicIslandExpandedRegion(.leading) {
                IslandSide(side: card.left, alignment: .leading, size: 26).padding(.leading, 6)
            }
            DynamicIslandExpandedRegion(.trailing) {
                if let right = card.right { IslandSide(side: right, alignment: .trailing, size: 18).padding(.trailing, 6) }
            }
            DynamicIslandExpandedRegion(.bottom) { IslandBottom(card: card) }
        } compactLeading: {
            // The other side says only a time
            LiveCardMark(size: 22).accessibilityHidden(false).accessibilityLabel(Text(verbatim: card.title))
        } compactTrailing: {
            IslandGlance(card: card)
        } minimal: {
            IslandRing(card: card)
        }
        .keylineTint(LiveCardLook.bar)
        .widgetURL(LiveCardLink(card: card).url)
    }
}

private struct IslandSide: View {
    let side: LiveCard.Side
    let alignment: Alignment
    let size: CGFloat

    var body: some View {
        VStack(alignment: alignment == .trailing ? .trailing : .leading, spacing: 0) {
            Text(verbatim: side.label ?? "").font(.system(size: 13)).opacity(0.85).lineLimit(1).minimumScaleFactor(0.7)
            // Beside the camera a long table's name has no room in one line
            LiveCardValue(side: side, alignment: alignment, lines: 2)
                .font(.system(size: size, weight: .semibold, design: .rounded))
                .minimumScaleFactor(0.6)
        }
        .accessibilityElement(children: .combine)
    }
}

private struct IslandBottom: View {
    let card: LiveCard

    var body: some View {
        VStack(alignment: .leading, spacing: 5) {
            LiveCardBar(progress: card.progress, tint: LiveCardLook.bar, track: LiveCardLook.track)
            HStack(spacing: 10) {
                VStack(alignment: .leading, spacing: 0) {
                    Text(verbatim: card.title).font(.system(size: 13, weight: .medium)).lineLimit(1)
                    if let note = card.note, !note.isEmpty {
                        Text(verbatim: note).font(.system(size: 13)).opacity(0.85).lineLimit(1).minimumScaleFactor(0.8)
                    }
                }
                Spacer(minLength: 0)
                if let words = card.button, !words.isEmpty, let url = LiveCardLink(buttonOf: card).url {
                    Link(destination: url) {
                        Text(verbatim: words).font(.system(size: 15, weight: .semibold)).lineLimit(1).minimumScaleFactor(0.7)
                            .foregroundStyle(.white)
                            .padding(.horizontal, 14).padding(.vertical, 6)
                            .background(LiveCardLook.button, in: Capsule())
                    }
                }
            }
        }
        .padding(.horizontal, 6)
    }
}

private struct IslandGlance: View {
    let card: LiveCard

    var body: some View {
#if compiler(>=6.4)
        if #available(iOS 27.0, *) {
            IslandGlanceByWidth(card: card)
        } else {
            IslandGlanceText(card: card)
        }
#else
        IslandGlanceText(card: card)
#endif
    }
}

#if compiler(>=6.4)
/// The narrow Dynamic Island of iOS 27 has room for a circle, not for a clock
@available(iOS 27.0, *)
private struct IslandGlanceByWidth: View {
    let card: LiveCard
    @Environment(\.isDynamicIslandLimitedInWidth) private var isNarrow

    var body: some View {
        if isNarrow { IslandRing(card: card) } else { IslandGlanceText(card: card) }
    }
}
#endif

private struct IslandGlanceText: View {
    let card: LiveCard

    var body: some View {
        LiveCardValue(side: card.glance, alignment: .trailing)
            .font(.system(size: 14, weight: .semibold, design: .rounded))
            .minimumScaleFactor(0.7)
            .frame(maxWidth: 72)
            .fixedSize(horizontal: card.glance.clock != nil, vertical: false)
    }
}

/// The smallest place: our mark, with the way to the best time around it
private struct IslandRing: View {
    let card: LiveCard

    var body: some View {
        if let range = card.progress?.range {
            ProgressView(timerInterval: range, countsDown: false, label: { EmptyView() }, currentValueLabel: { LiveCardMark(size: 13) })
                .progressViewStyle(.circular)
                .tint(LiveCardLook.bar)
                .frame(width: 24, height: 24)
                .accessibilityLabel(Text(verbatim: card.title))
        } else {
            LiveCardMark(size: 22).accessibilityHidden(false).accessibilityLabel(Text(verbatim: card.title))
        }
    }
}
