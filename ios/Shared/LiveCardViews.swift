import SwiftUI
import WidgetKit

// The lock screen card's own drawing (docs/features/mobile-apps/lock-screen.md "As built on the iPhone"). Used by the widget
// extension; in Shared so that the app's unit tests can measure it (LiveCardViewsTests).

/// The app's palette (MySpeedPuzzling/Palette.swift, which only the app has; LiveCardViewsTests compares the two)
enum LiveCardLook {
    /// White on a light phone, the menu's dark blue on a dark one
    static func ground(_ scheme: ColorScheme) -> Color { scheme == .dark ? hex(0x1C243A) : .white }
    static func ink(_ scheme: ColorScheme) -> Color { scheme == .dark ? hex(0xEEF1FA) : hex(0x1F2A44) }
    static func button(_ scheme: ColorScheme) -> Color { scheme == .dark ? hex(0x7457E0) : hex(0xFE696A) }
    static func bar(_ scheme: ColorScheme) -> Color { scheme == .dark ? hex(0x9D8BFF) : hex(0xFE696A) }
    static func track(_ scheme: ColorScheme) -> Color { scheme == .dark ? .white.opacity(0.17) : hex(0xE3E7EF) }

    static func hex(_ value: UInt32) -> Color {
        Color(red: Double(value >> 16 & 0xFF) / 255, green: Double(value >> 8 & 0xFF) / 255, blue: Double(value & 0xFF) / 255)
    }
}

/// iOS cuts a card off above this
let liveCardMaxHeight: CGFloat = 160

/// Offers its content that height, whatever iOS offers the card: `ViewThatFits` below then picks what really fits
struct AtMostHeight: Layout {
    let height: CGFloat

    func sizeThatFits(proposal: ProposedViewSize, subviews: Subviews, cache: inout ()) -> CGSize {
        subviews.first?.sizeThatFits(ProposedViewSize(width: proposal.width, height: height)) ?? .zero
    }

    func placeSubviews(in bounds: CGRect, proposal: ProposedViewSize, subviews: Subviews, cache: inout ()) {
        subviews.first?.place(at: bounds.origin, proposal: ProposedViewSize(width: bounds.width, height: height))
    }
}

/// A text or a clock that counts by itself. The system's timer text takes all the width it is offered, so its place is
/// held by the widest time it can come to
struct LiveCardValue: View {
    let side: LiveCard.Side
    var alignment: Alignment = .leading

    var body: some View {
        if let clock = side.clock, let range = clock.range {
            Text(verbatim: clock.widest(at: Date()))
                .hidden()
                .overlay(alignment: alignment) {
                    Text(timerInterval: range, countsDown: clock.direction == .down, showsHours: true)
                        .multilineTextAlignment(textAlignment)
                }
                .monospacedDigit()
                .lineLimit(1)
        } else {
            Text(verbatim: side.text ?? "").monospacedDigit().lineLimit(1)
        }
    }

    private var textAlignment: TextAlignment {
        switch alignment {
        case .trailing: .trailing
        case .center: .center
        default: .leading
        }
    }
}

struct LiveCardBar: View {
    let progress: LiveCard.Progress?
    let tint: Color
    let track: Color

    var body: some View {
        if let range = progress?.range {
            ProgressView(timerInterval: range, countsDown: false, label: { EmptyView() }, currentValueLabel: { EmptyView() })
                .progressViewStyle(.linear)
                .tint(tint)
                // The system's bar is 4 points high, the approved one 7
                .scaleEffect(y: 1.75)
                .frame(height: 7)
                .background(track)
                .clipShape(Capsule())
                // The clock says it already
                .accessibilityHidden(true)
        }
    }
}

struct LiveCardMark: View {
    let size: CGFloat

    var body: some View {
        Image("WidgetMark").resizable().scaledToFit().frame(width: size, height: size).accessibilityHidden(true)
    }
}

/// The card on the lock screen
struct LiveCardLockScreen: View {
    let card: LiveCard
    /// Its time is over and nobody has taken it away yet
    var isStale = false
    @SwiftUI.Environment(\.colorScheme) private var scheme

    var body: some View {
        AtMostHeight(height: liveCardMaxHeight) {
            // From the approved look to less: what a long note or large letters leave no room for goes, the clock last
            ViewThatFits(in: .vertical) {
                LiveCardContent(card: card)
                LiveCardContent(card: card, buttonBeside: true)
                LiveCardContent(card: card, buttonBeside: true, showsBar: false)
                LiveCardContent(card: card, buttonBeside: true, showsBar: false, showsNote: false)
                LiveCardContent(card: card, buttonBeside: true, showsBar: false, showsNote: false, small: true)
            }
        }
        .foregroundStyle(LiveCardLook.ink(scheme))
        .opacity(isStale ? 0.6 : 1)
        .dynamicTypeSize(...DynamicTypeSize.accessibility2)
        .widgetURL(LiveCardLink(card: card).url)
    }
}

private struct LiveCardContent: View {
    let card: LiveCard
    var buttonBeside = false
    var showsBar = true
    var showsNote = true
    var small = false

    @SwiftUI.Environment(\.colorScheme) private var scheme
    @ScaledMetric(relativeTo: .footnote) private var titleSize: CGFloat = 13.5
    @ScaledMetric(relativeTo: .footnote) private var labelSize: CGFloat = 13
    @ScaledMetric(relativeTo: .largeTitle) private var bigSize: CGFloat = 36
    @ScaledMetric(relativeTo: .body) private var sideSize: CGFloat = 18
    @ScaledMetric(relativeTo: .subheadline) private var buttonSize: CGFloat = 15

    var body: some View {
        VStack(alignment: .leading, spacing: 0) {
            HStack(spacing: 8) {
                LiveCardMark(size: 22)
                Text(verbatim: card.title).font(.system(size: titleSize, weight: .medium)).lineLimit(1)
                Spacer(minLength: 0)
                if buttonBeside { button(wide: false) }
            }
            HStack(alignment: .lastTextBaseline, spacing: 10) {
                side(card.left, size: small ? 28 : bigSize, weight: .semibold, alignment: .leading)
                    .layoutPriority(1)
                Spacer(minLength: 0)
                if let right = card.right {
                    side(right, size: small ? 17 : sideSize, weight: .medium, alignment: .trailing)
                }
            }
            .padding(.top, 2)
            if showsBar, card.progress?.range != nil {
                LiveCardBar(progress: card.progress, tint: LiveCardLook.bar(scheme), track: LiveCardLook.track(scheme))
                    .padding(.top, 5)
            }
            if showsNote, let note = card.note, !note.isEmpty {
                Text(verbatim: note).font(.system(size: labelSize)).opacity(0.85).lineLimit(1).minimumScaleFactor(0.8)
                    .padding(.top, 3)
            }
            if !buttonBeside { button(wide: true).padding(.top, 6) }
        }
        .padding(.horizontal, 16)
        // Ten: with a note or a bar and the wide button the card then stays just under iOS's limit
        .padding(.vertical, 10)
    }

    private func side(_ side: LiveCard.Side, size: CGFloat, weight: Font.Weight, alignment: Alignment) -> some View {
        VStack(alignment: alignment == .trailing ? .trailing : .leading, spacing: 0) {
            Text(verbatim: side.label ?? "").font(.system(size: labelSize)).opacity(0.85).lineLimit(1).minimumScaleFactor(0.75)
            LiveCardValue(side: side, alignment: alignment)
                .font(.system(size: size, weight: weight, design: .rounded))
                .minimumScaleFactor(0.6)
        }
        .accessibilityElement(children: .combine)
    }

    @ViewBuilder
    private func button(wide: Bool) -> some View {
        if let words = card.button, !words.isEmpty, let url = LiveCardLink(buttonOf: card).url {
            Link(destination: url) {
                Text(verbatim: words)
                    .font(.system(size: buttonSize, weight: .semibold))
                    .lineLimit(1)
                    .minimumScaleFactor(0.7)
                    .foregroundStyle(.white)
                    .padding(.horizontal, 14)
                    .padding(.vertical, wide ? 6 : 5)
                    .frame(maxWidth: wide ? .infinity : nil)
                    .background(LiveCardLook.button(scheme), in: Capsule())
            }
        }
    }
}

/// StandBy: a clock for the table. iOS draws it at twice the size
struct LiveCardTable: View {
    let card: LiveCard

    var body: some View {
        VStack(spacing: 2) {
            Text(verbatim: card.title).font(.system(size: 13, weight: .medium)).lineLimit(1).minimumScaleFactor(0.7)
            VStack(spacing: 0) {
                if let label = card.glance.label {
                    Text(verbatim: label).font(.system(size: 11)).opacity(0.85).lineLimit(1)
                }
                LiveCardValue(side: card.glance, alignment: .center)
                    .font(.system(size: 44, weight: .semibold, design: .rounded))
                    .minimumScaleFactor(0.5)
            }
            .accessibilityElement(children: .combine)
            if let other = card.besideGlance { LiveCardLine(side: other).font(.system(size: 13, weight: .medium)) }
        }
        .frame(maxWidth: .infinity)
        .padding(12)
        .foregroundStyle(.white)
        .widgetURL(LiveCardLink(card: card).url)
    }
}

/// The Smart Stack of a paired Apple Watch, and CarPlay: no button in either
struct LiveCardSmall: View {
    let card: LiveCard
    @SwiftUI.Environment(\.colorScheme) private var scheme

    var body: some View {
        VStack(alignment: .leading, spacing: 0) {
            Text(verbatim: card.glance.label ?? card.title).font(.system(size: 13)).opacity(0.85).lineLimit(1).minimumScaleFactor(0.8)
            LiveCardValue(side: card.glance)
                .font(.system(size: 28, weight: .semibold, design: .rounded))
                .minimumScaleFactor(0.6)
            if let other = card.besideGlance { LiveCardLine(side: other).font(.system(size: 14, weight: .medium)) }
        }
        .frame(maxWidth: .infinity, alignment: .leading)
        .padding(10)
        .foregroundStyle(LiveCardLook.ink(scheme))
        .widgetURL(LiveCardLink(card: card).url)
    }
}

/// "Your best 1:21:05" in one line
struct LiveCardLine: View {
    let side: LiveCard.Side

    var body: some View {
        HStack(spacing: 4) {
            if let label = side.label { Text(verbatim: label).lineLimit(1).opacity(0.85) }
            LiveCardValue(side: side).layoutPriority(1)
        }
        .minimumScaleFactor(0.7)
        .accessibilityElement(children: .combine)
    }
}
