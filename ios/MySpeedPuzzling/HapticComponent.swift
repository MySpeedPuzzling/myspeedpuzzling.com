import HotwireNative
import UIKit

/// Bridge component "haptic" (docs/features/mobile-apps/native-chrome.md WP17, web: assets/haptics.js): a haptic tap
/// at a moment that matters - a saved time (success), a scanner hit or miss, the stopwatch starting and stopping.
final class HapticComponent: BridgeComponent {
    override class var name: String { "haptic" }

    override func onReceive(message: Message) {
        guard message.event == "feedback", let data: FeedbackData = message.data() else { return }

        Task { @MainActor in
            switch data.kind {
            case "success": UINotificationFeedbackGenerator().notificationOccurred(.success)
            case "warning": UINotificationFeedbackGenerator().notificationOccurred(.warning)
            case "error": UINotificationFeedbackGenerator().notificationOccurred(.error)
            case "selection": UISelectionFeedbackGenerator().selectionChanged()
            default: UIImpactFeedbackGenerator(style: .light).impactOccurred()
            }
        }
    }

    struct FeedbackData: Decodable {
        let kind: String
    }
}
