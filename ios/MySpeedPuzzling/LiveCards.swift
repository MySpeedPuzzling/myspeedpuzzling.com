import ActivityKit
import HotwireNative
import UIKit

/// The cards on the lock screen and in the Dynamic Island (docs/features/mobile-apps/lock-screen.md "As built on the
/// iPhone"). The page says what stands on a card (LiveCardComponent) or our server does by a push, which iOS shows by itself;
/// this only starts, changes and ends Apple's Live Activities by the contract's rules. It starts no stopwatch and stops none.
@MainActor
final class LiveCards {
    static let shared = LiveCards()

    private typealias Card = Activity<LiveCardAttributes>

    /// Activities whose token and state are already followed
    private var followed: Set<String> = []
    private var memory = LiveCardMemory()
    /// One change after the other, in the order the page sent them
    private var last: Task<Void, Never>?

    /// Whether the phone lets the app show cards (Settings, the app, Live Activities)
    var allowed: Bool { ActivityAuthorizationInfo().areActivitiesEnabled }

    /// From launch on, also when a push started the app in the background without any screen: that is when the token of the
    /// card it started arrives
    func start() {
        Card.activities.forEach(follow)
        Task {
            for await card in Card.activityUpdates { self.appeared(card) }
        }
        if let token = Card.pushToStartToken {
            LiveCardTokens.shared.arrived(token, card: nil)
        }
        Task {
            for await token in Card.pushToStartTokenUpdates { LiveCardTokens.shared.arrived(token, card: nil) }
        }
        sweep()
    }

    // MARK: What a page asks for

    /// `tapped`: this follows a start or continue on this phone
    func show(_ card: LiveCard, tapped: Bool) {
        // The path is where a tap leads: like a push's, only on our own site
        guard LiveCardPath.url(card.path, baseURL: Environment.baseURL) != nil else { return }
        enqueue {
            await self.sweepNow()
            let sameKind = Card.activities.filter { $0.attributes.kind == card.kind }
            let up = sameKind.first(where: Self.isUp)
            let step = LiveCardRules.step(
                for: card,
                tapped: tapped,
                shown: up.map { (id: $0.attributes.id, card: $0.content.state) },
                gone: self.memory.isAway(card.id, now: Date()),
                now: Date()
            )
            switch step {
            case .nothing:
                break
            case .change:
                // With the moment: a push sent before this is then older, and iOS drops it
                await up?.update(Self.content(card), alertConfiguration: nil, timestamp: Date())
            case .start:
                for old in sameKind { await self.end(old) }
                self.request(card)
            }
        }
    }

    /// Finished, reset, deleted or switched off
    func end(id: String) {
        enqueue {
            self.memory.forget(id)
            for card in Card.activities where card.attributes.id == id { await self.end(card) }
        }
    }

    // MARK: Whose cards they are

    private static let ownerKey = "MSPLiveCardOwner"

    /// Every page's `auth-state`: signed out, or somebody else, takes every card away at once - also when it happened before
    /// this launch, so the owner is kept
    func heard(signedIn: Bool, account: String?, defaults: UserDefaults = .standard) {
        let owner = defaults.string(forKey: Self.ownerKey)
        switch LiveCardRules.owner(stored: owner, signedIn: signedIn, account: account) {
        case .same:
            return
        case .new(let account):
            defaults.set(account, forKey: Self.ownerKey)
        case .left(let next):
            next.map { defaults.set($0, forKey: Self.ownerKey) } ?? defaults.removeObject(forKey: Self.ownerKey)
            LiveCardTokens.shared.forgetOwner()
            enqueue {
                self.memory.forgetAll()
                for card in Card.activities { await self.end(card) }
            }
        }
    }

    // MARK: Apple's side

    /// A card whose time is over goes when the app gets to run: iOS ends nothing by itself at a moment we name without
    /// also taking the card out of the Dynamic Island before (our server's delayed push does it in time)
    func sweep() {
        enqueue { await self.sweepNow() }
    }

    private func sweepNow() async {
        let now = Date()
        for card in Card.activities {
            if let goneAt = card.content.state.goneAt, goneAt <= now { await end(card) }
        }
    }

    private func request(_ card: LiveCard) {
        guard allowed else { return }
        let attributes = LiveCardAttributes(id: card.id, kind: card.kind)
        let content = Self.content(card)
        do {
            let new: Card
            do {
                new = try Card.request(attributes: attributes, content: content, pushType: .token)
            } catch {
                // A build that may not get pushes (a simulator without signing) still shows the card
                new = try Card.request(attributes: attributes, content: content, pushType: nil)
            }
            memory.shown(card.id, at: Date())
            follow(new)
        } catch {
            CrashReporting.breadcrumb("live-card", "not shown \((error as NSError).code)")
        }
    }

    private func end(_ card: Card) async {
        memory.forget(card.attributes.id)
        LiveCardTokens.shared.gone(card: card.attributes.id)
        await card.end(nil, dismissalPolicy: .immediate)
    }

    /// One that this app did not start itself: by a push
    private func appeared(_ card: Card) {
        guard !followed.contains(card.id) else { return }
        guard UserDefaults.standard.string(forKey: Self.ownerKey) != nil else {
            // The push was on its way while the player signed out
            enqueue { await self.end(card) }
            return
        }
        memory.shown(card.attributes.id, at: Date())
        follow(card)
        enqueue {
            for other in Card.activities where other.attributes.kind == card.attributes.kind && other.id != card.id {
                // Not through `end(_:)`: it would forget the new one when both carry the same id
                await other.end(nil, dismissalPolicy: .immediate)
            }
        }
    }

    private func follow(_ card: Card) {
        guard followed.insert(card.id).inserted else { return }
        let id = card.attributes.id
        if let token = card.pushToken {
            LiveCardTokens.shared.arrived(token, card: id)
        }
        Task {
            for await token in card.pushTokenUpdates { LiveCardTokens.shared.arrived(token, card: id) }
        }
        Task {
            for await state in card.activityStateUpdates {
                // `stale` comes at goneAtMs, when the app happens to run
                if state == .stale { self.sweep() }
                // Ended by a push, not by the person (that is `dismissed`)
                if state == .ended { self.memory.forget(id) }
            }
        }
    }

    private static func isUp(_ card: Card) -> Bool {
        card.activityState != .ended && card.activityState != .dismissed
    }

    private static func content(_ card: LiveCard) -> ActivityContent<LiveCard> {
        // A round matters more than a stopwatch that runs beside it: it gets the Dynamic Island
        ActivityContent(state: card, staleDate: card.goneAt, relevanceScore: card.kind == "round" ? 100 : 50)
    }

    private func enqueue(_ work: @escaping @MainActor () async -> Void) {
        let before = last
        last = Task {
            await before?.value
            await work()
        }
    }
}

/// The contract's rules, without ActivityKit (LiveCardRulesTests)
enum LiveCardRules {
    enum Step: Equatable { case nothing, change, start }

    /// - shown: the card of this kind that is up
    /// - gone: this one was up and is not any more, and not because we took it away: swiped away
    static func step(for card: LiveCard, tapped: Bool, shown: (id: String, card: LiveCard)?, gone: Bool, now: Date) -> Step {
        if let goneAt = card.goneAt, goneAt <= now { return .nothing }
        if let shown, shown.id == card.id {
            // The person's own tap is always the newest there is
            guard tapped || card.rev >= shown.card.rev else { return .nothing }
            return card == shown.card ? .nothing : .change
        }
        if tapped { return .start }
        return shown == nil && !gone ? .start : .nothing
    }

    enum Owner: Equatable {
        case same
        /// Nobody was known before
        case new(String)
        /// Signed out (nil) or somebody else
        case left(String?)
    }

    static func owner(stored: String?, signedIn: Bool, account: String?) -> Owner {
        guard signedIn else { return stored == nil ? .same : .left(nil) }
        // A page that does not say whose it is changes nothing
        guard let account, !account.isEmpty, account != stored else { return .same }
        return stored == nil ? .new(account) : .left(account)
    }
}

/// Which cards were up and were not taken away by us. Kept over launches: a swipe is only seen by the card not being there
/// any more. After eight hours iOS takes a card away itself, so older ones say nothing about the person.
struct LiveCardMemory {
    static let lifetime: TimeInterval = 8 * 3600

    private static let key = "MSPLiveCardsShown"
    private let defaults: UserDefaults

    init(defaults: UserDefaults = .standard) {
        self.defaults = defaults
    }

    private var times: [String: Double] {
        get { defaults.dictionary(forKey: Self.key) as? [String: Double] ?? [:] }
        nonmutating set { defaults.set(newValue, forKey: Self.key) }
    }

    func isAway(_ id: String, now: Date) -> Bool {
        times[id].map { now.timeIntervalSince1970 - $0 < Self.lifetime } ?? false
    }

    func shown(_ id: String, at now: Date) {
        var all = times.filter { now.timeIntervalSince1970 - $0.value < Self.lifetime }
        all[id] = now.timeIntervalSince1970
        times = all
    }

    func forget(_ id: String) {
        guard times[id] != nil else { return }
        times[id] = nil
    }

    func forgetAll() {
        defaults.removeObject(forKey: Self.key)
    }
}

@MainActor
enum LiveCardPath {
    /// The page of a card's path on our own site, or nil. The same check as a push's path
    static func url(_ path: String, baseURL: URL) -> URL? {
        guard PushNotifications.isSafePath(path), let url = URL(string: path, relativeTo: baseURL)?.absoluteURL,
              url.scheme == baseURL.scheme, url.host == baseURL.host, url.port == baseURL.port else { return nil }
        return url
    }
}
