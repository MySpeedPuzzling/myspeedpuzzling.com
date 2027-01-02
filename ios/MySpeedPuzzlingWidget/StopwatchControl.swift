import AppIntents
import SwiftUI
import WidgetKit

/// "Start stopwatch" for Control Center, the lock screen's corners and the Action button (iOS 18+)
@available(iOS 18.0, *)
struct StopwatchControl: ControlWidget {
    var body: some ControlWidgetConfiguration {
        StaticControlConfiguration(kind: "StopwatchControl") {
            ControlWidgetButton(action: StartStopwatchIntent()) {
                // In the app's language; the gallery's name below is iOS's to look up, in the phone's
                Label {
                    Text(verbatim: AppLanguage.text("Start stopwatch", table: "Shortcuts", language: WidgetLanguage.read()))
                } icon: {
                    Image(systemName: "stopwatch")
                }
            }
        }
        .displayName(LocalizedStringResource("Start stopwatch", table: "Shortcuts"))
        .description(LocalizedStringResource("Opens your stopwatch and starts it from this moment.", table: "Shortcuts"))
    }
}
