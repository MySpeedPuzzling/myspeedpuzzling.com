import HotwireNative
import UIKit

/// Bridge component "app-settings" (docs/features/mobile-apps/rc-fixes.md, web: barcode_scanner_controller.js
/// `openAppSettings`): opens this app's page in the Settings app - where a camera refused with "Don't Allow" is allowed
/// again. Takes no data and never opens anything else.
final class AppSettingsComponent: BridgeComponent {
    override class var name: String { "app-settings" }

    override func onReceive(message: Message) {
        guard message.event == "open", let url = URL(string: UIApplication.openSettingsURLString) else { return }

        Task { @MainActor in
            UIApplication.shared.open(url)
        }
    }
}
