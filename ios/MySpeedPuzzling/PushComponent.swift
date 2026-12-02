import HotwireNative
import UIKit

/// The `push` bridge component (docs/features/mobile-apps/push-notifications.md): the page asks where the permission
/// stands (`status`), asks for it on a tap (`request`) or opens the Settings app after a "Don't Allow" (`settings`). The
/// reply carries the token; the page registers it with the server under the signed-in player's session.
final class PushComponent: BridgeComponent {
    override class var name: String { "push" }

    override func onReceive(message: Message) {
        switch message.event {
        case "status":
            Task { await answer(event: "status", asking: false) }
        case "request":
            Task { await answer(event: "request", asking: true) }
        case "settings":
            if let url = URL(string: UIApplication.openNotificationSettingsURLString) {
                UIApplication.shared.open(url)
            }
        default:
            break
        }
    }

    @MainActor
    private func answer(event: String, asking: Bool) async {
        let push = PushNotifications.shared
        var permission = await push.permission()

        if asking && permission == "undetermined" {
            permission = await push.requestPermission()
        }

        let token = permission == "granted" ? await push.deviceToken() : nil

        _ = try? await reply(to: event, with: Reply(
            permission: permission,
            token: token,
            environment: PushNotifications.environment,
            installationId: push.installationId,
            appVersion: push.appVersion
        ))
    }

    struct Reply: Encodable {
        let permission: String
        let token: String?
        let environment: String
        let installationId: String
        let appVersion: String
    }
}
