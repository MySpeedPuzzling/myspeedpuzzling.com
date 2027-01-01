import ActivityKit
import Foundation

/// The lock screen card (docs/features/mobile-apps/lock-screen.md "The contract (v1)"): one format for the page, the
/// server's pushes and both apps. The words come ready made, the app only draws.
///
/// Decoded by ActivityKit with the default strategies, so the property names are the JSON's names, every moment is whole
/// milliseconds since 1970 and never a `Date`. What may be missing is optional. `kind`, `action` and a clock's `mode` stay
/// plain strings: a word this app does not know must not make the whole push unreadable.
struct LiveCard: Codable, Hashable {
    let v: Int?
    let id: String
    let kind: String
    let rev: Int64
    let title: String
    let left: Side
    let right: Side?
    let progress: Progress?
    let note: String?
    let button: String?
    let action: String?
    let path: String
    let goneAtMs: Int64?

    /// A label and either a text or a clock
    struct Side: Codable, Hashable {
        let label: String?
        let text: String?
        let clock: LiveCardClock?
    }

    struct Progress: Codable, Hashable {
        let fromMs: Int64
        let toMs: Int64

        /// Nil when it would run backwards: a `ClosedRange` made of that ends the process
        var range: ClosedRange<Date>? {
            fromMs < toMs ? Date(milliseconds: fromMs)...Date(milliseconds: toMs) : nil
        }
    }

    /// A stopwatch that counts up on this card
    var isRunning: Bool { left.clock?.direction == .up }

    /// The button hands a moment over ("Continue"), it does not only open the page
    var continues: Bool { action == "continue" }

    var goneAt: Date? { goneAtMs.map { Date(milliseconds: $0) } }

    /// The one value for the smallest places: the first side with a clock, else what stands on the left
    var glance: Side {
        if left.clock?.direction != nil { return left }
        if let right, right.clock?.direction != nil { return right }
        return left
    }

    /// The other side, where there is room for a second value
    var besideGlance: Side? { glance == left ? right : left }
}

struct LiveCardClock: Codable, Hashable {
    let mode: String
    let atMs: Int64

    enum Direction { case up, down }

    var direction: Direction? {
        switch mode {
        case "up": .up
        case "down": .down
        default: nil
        }
    }

    /// Longer than any card lives; only the end the system's timer text asks for
    private static let longest: TimeInterval = 99 * 3600

    /// What the system's timer text counts through. Never made from "now", so a clock that has already run out is a valid
    /// range as well and stands at 0:00
    var range: ClosedRange<Date>? {
        let at = Date(milliseconds: atMs)
        return switch direction {
        case .up: at...at.addingTimeInterval(Self.longest)
        case .down: at.addingTimeInterval(-Self.longest)...at
        case nil: nil
        }
    }

    /// The widest the clock gets while the card is up. A card is laid out once and counts on for hours, and the timer text
    /// takes all the width there is, so its place is held by this.
    func widest(at now: Date) -> String {
        let at = Date(milliseconds: atMs)
        // A card lives 8 hours at most
        let seconds = direction == .up ? now.timeIntervalSince(at) + 8 * 3600 : at.timeIntervalSince(now)
        switch seconds {
        case (10 * 3600)...: return "00:00:00"
        case 3600...: return "0:00:00"
        default: return "00:00"
        }
    }
}

extension Date {
    init(milliseconds: Int64) {
        self.init(timeIntervalSince1970: Double(milliseconds) / 1000)
    }

    var milliseconds: Int64 { Int64((timeIntervalSince1970 * 1000).rounded()) }
}

/// What a start push names in `attributes-type`: the type's name and its two fields are part of the wire format, never
/// rename them. Everything that can change is in the card.
struct LiveCardAttributes: ActivityAttributes {
    typealias ContentState = LiveCard

    let id: String
    let kind: String
}
