import AppIntents
import Foundation

/// A moment noted outside the page - by voice, the Action button, Control Center or the card's "Continue". The page starts or
/// continues the stopwatch with it (lock-screen.md "Who may change what"); nothing here ever does.
struct LiveCardTap: Codable, Equatable {
    enum Action: String, Codable { case start, `continue` }

    let action: Action
    /// The card's id; null for a start
    let id: String?
    let atMs: Int64

    /// Older than that nobody means it any more
    static let lifetime: TimeInterval = 10 * 60

    func isFresh(at now: Date) -> Bool {
        let age = now.timeIntervalSince(Date(milliseconds: atMs))
        return age <= Self.lifetime && age >= -60
    }

    /// The contract sends `"id": null`, a synthesized encoder would leave it out
    func encode(to encoder: Encoder) throws {
        var container = encoder.container(keyedBy: CodingKeys.self)
        try container.encode(action, forKey: .action)
        try container.encode(id, forKey: .id)
        try container.encode(atMs, forKey: .atMs)
    }
}

/// The way of a start from the intent to the app. In the Keychain group both processes share, so it does not matter in
/// which of them iOS runs the intent (an App Group would need Apple's developer portal).
enum StartTapStore {
    static let item = KeychainValue(service: "com.myspeedpuzzling.app.start-tap", shared: true)

    static func save(_ tap: LiveCardTap, in item: KeychainValue = item) {
        guard let data = try? JSONEncoder().encode(tap) else { return }
        item.save(data)
    }

    /// Given out once
    static func take(from item: KeychainValue = item) -> LiveCardTap? {
        guard let data = item.read() else { return nil }
        item.delete()
        return try? JSONDecoder().decode(LiveCardTap.self, from: data)
    }
}

/// "Start stopwatch" for Siri, Spotlight, the Action button, the Shortcuts app and Control Center. It notes the moment and
/// opens the app; the stopwatch's page does the rest. Never a request to the server, never a card.
///
/// Compiled into the app and the widget extension: Apple opens an app from a control only then.
struct StartStopwatchIntent: AppIntent {
    static let title = LocalizedStringResource("Start stopwatch", table: "Shortcuts")
    static let description = IntentDescription(LocalizedStringResource("Opens your stopwatch and starts it from this moment.", table: "Shortcuts"))

    /// Before iOS 26: the app comes up first and then the moment is noted
    static let openAppWhenRun = true

    /// From iOS 26: the moment is noted at once, the app comes up right after
    @available(iOS 26.0, *)
    static var supportedModes: IntentModes { [.background, .foreground(.deferred)] }

    /// Set by the app: opens the stopwatch when it already is in front (else SceneController does, once it is)
    @MainActor static var noted: (() -> Void)?

    func perform() async throws -> some IntentResult {
        let now = Date()
        StartTapStore.save(LiveCardTap(action: .start, id: nil, atMs: now.milliseconds))
        await MainActor.run { Self.noted?() }
        return .result()
    }
}
