import SwiftUI
import WidgetKit

// The lock screen card's own drawing (docs/features/mobile-apps/lock-screen.md "As built on the iPhone"). Used by the widget
// extension; in Shared so that the app's unit tests can measure it (LiveCardViewsTests).

/// The app's palette (MySpeedPuzzling/Palette.swift, which only the app has; LiveCardViewsTests compares the two)
enum LiveCardLook {
    /// One look, the dark one, on every phone. iOS keeps the ground of the look the card was made in and draws the words in the
    /// lock screen's: on a light phone a new card was white on white until its first change (iOS 27.2). So nothing here asks for
    /// the look, and a card stays the same from start to end, also when the phone switches or a push changes it
    static let ground = hex(0x1C243A)
    static let ink = hex(0xEEF1FA)
    static let button = hex(0x7457E0)
    static let bar = hex(0x9D8BFF)
    static let track = Color.white.opacity(0.17)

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

/// A time, a table's number and the button are read whole: as narrow as their letters can shrink, never cut
struct WholeValue: Layout {
    /// Above the 0.6 every text in it may shrink to: small letters stand further apart, so at 0.6 of its size a text still takes up
    /// to 0.645 of its width (`testWhatIsReadWholeFits`)
    static let least: CGFloat = 0.66

    func sizeThatFits(proposal: ProposedViewSize, subviews: Subviews, cache: inout ()) -> CGSize {
        guard let value = subviews.first else { return .zero }
        let ideal = value.sizeThatFits(.unspecified).width
        let width = proposal.width.map { min(ideal, max(ideal * Self.least, $0)) } ?? ideal
        return CGSize(width: width, height: value.sizeThatFits(ProposedViewSize(width: width, height: proposal.height)).height)
    }

    func placeSubviews(in bounds: CGRect, proposal: ProposedViewSize, subviews: Subviews, cache: inout ()) {
        subviews.first?.place(at: bounds.origin, proposal: ProposedViewSize(bounds.size))
    }

    func explicitAlignment(of guide: VerticalAlignment, in bounds: CGRect, proposal: ProposedViewSize, subviews: Subviews, cache: inout ()) -> CGFloat? {
        subviews.first.map { bounds.minY + $0.dimensions(in: ProposedViewSize(bounds.size))[guide] }
    }
}

/// The big side and the small one. Where both do not fit, first the small side's label gives way, then the big letters
struct LiveCardSides: Layout {
    private static let gap: CGFloat = 10

    private func widths(_ width: CGFloat?, _ sides: Subviews) -> [CGFloat] {
        let ideal = sides.map { $0.sizeThatFits(.unspecified).width }
        guard let width, width.isFinite else { return ideal }
        guard ideal.count == 2 else { return ideal.map { min($0, width) } }
        let (big, small) = Self.share(width - Self.gap, big: ideal[0], small: ideal[1], smallAtLeast: sides[1].sizeThatFits(ProposedViewSize(width: 0, height: nil)).width)
        return [big, small]
    }

    static func share(_ room: CGFloat, big: CGFloat, small: CGFloat, smallAtLeast: CGFloat) -> (big: CGFloat, small: CGFloat) {
        // A label shrinks that far and is still whole; then the big letters shrink
        let shrunk = min(small, max(small * 0.87, room - big))
        let small = min(shrunk, max(room - big * WholeValue.least, smallAtLeast))
        return (min(big, max(0, room - small)), small)
    }

    private func placed(_ width: CGFloat?, _ sides: Subviews) -> (views: [ViewDimensions], baseline: CGFloat, height: CGFloat) {
        let views = zip(sides, widths(width, sides)).map { $0.dimensions(in: ProposedViewSize(width: $1, height: nil)) }
        let baseline = views.map { $0[VerticalAlignment.lastTextBaseline] }.max() ?? 0
        return (views, baseline, views.map { baseline - $0[VerticalAlignment.lastTextBaseline] + $0.height }.max() ?? 0)
    }

    func sizeThatFits(proposal: ProposedViewSize, subviews: Subviews, cache: inout ()) -> CGSize {
        let placed = placed(proposal.width, subviews)
        let ideal = placed.views.map(\.width).reduce(0, +) + (subviews.count > 1 ? Self.gap : 0)
        return CGSize(width: proposal.width.map { $0.isFinite ? $0 : ideal } ?? ideal, height: placed.height)
    }

    func placeSubviews(in bounds: CGRect, proposal: ProposedViewSize, subviews: Subviews, cache: inout ()) {
        let placed = placed(bounds.width, subviews)
        for (index, view) in placed.views.enumerated() {
            let top = bounds.minY + placed.baseline - view[VerticalAlignment.lastTextBaseline]
            subviews[index].place(at: CGPoint(x: index == 0 ? bounds.minX : bounds.maxX - view.width, y: top),
                                  proposal: ProposedViewSize(width: view.width, height: nil))
        }
    }
}

/// A text or a clock that counts by itself. The system's timer text takes all the width it is offered, so its place is
/// held by the widest time it can come to
struct LiveCardValue: View {
    let side: LiveCard.Side
    var alignment: Alignment = .leading
    /// For a text; a clock is always one line
    var lines = 1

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
            Text(verbatim: side.text ?? "").monospacedDigit().multilineTextAlignment(textAlignment).lineLimit(lines)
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
        .foregroundStyle(LiveCardLook.ink)
        .opacity(isStale ? 0.6 : 1)
        .background(LiveCardLook.ground)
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
            LiveCardSides {
                side(card.left, size: small ? 28 : bigSize, weight: .semibold, alignment: .leading)
                if let right = card.right {
                    side(right, size: small ? 17 : sideSize, weight: .medium, alignment: .trailing)
                }
            }
            .padding(.top, 2)
            if showsBar, card.progress?.range != nil {
                LiveCardBar(progress: card.progress, tint: LiveCardLook.bar, track: LiveCardLook.track)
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
            WholeValue {
                LiveCardValue(side: side, alignment: alignment)
                    .font(.system(size: size, weight: weight, design: .rounded))
                    .minimumScaleFactor(0.6)
            }
        }
        .accessibilityElement(children: .combine)
    }

    @ViewBuilder
    private func button(wide: Bool) -> some View {
        if let words = card.button, !words.isEmpty, let url = LiveCardLink(buttonOf: card).url {
            Link(destination: url) {
                // Whole beside a long title too: the title is what is shortened
                WholeValue {
                    Text(verbatim: words)
                        .font(.system(size: buttonSize, weight: .semibold))
                        .lineLimit(1)
                        .minimumScaleFactor(0.6)
                }
                .foregroundStyle(.white)
                .padding(.horizontal, 14)
                .padding(.vertical, wide ? 6 : 5)
                .frame(maxWidth: wide ? .infinity : nil)
                .background(LiveCardLook.button, in: Capsule())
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
        .foregroundStyle(LiveCardLook.ink)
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
