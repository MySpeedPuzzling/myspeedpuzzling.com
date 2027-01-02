import AppIntents

/// The app's one App Shortcut: found by Siri, Spotlight, the Shortcuts app and the Action button without any setting up.
/// The phrases of the other languages are in `AppShortcuts.strings`. Siri listens in its own language, not in the app's,
/// and it speaks no Czech: there the shortcut is found by its name.
struct StopwatchShortcuts: AppShortcutsProvider {
    static var appShortcuts: [AppShortcut] {
        AppShortcut(
            intent: StartStopwatchIntent(),
            phrases: [
                "Start stopwatch in \(.applicationName)",
                "Start the \(.applicationName) stopwatch",
                "Time my puzzle with \(.applicationName)",
            ],
            shortTitle: LocalizedStringResource("Start stopwatch", table: "Shortcuts"),
            systemImageName: "stopwatch"
        )
    }
}
