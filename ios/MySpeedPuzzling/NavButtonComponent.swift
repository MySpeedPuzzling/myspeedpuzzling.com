import HotwireNative
import UIKit

/// The page's native bar buttons (docs/features/mobile-apps/native-chrome.md, web: native_nav_buttons_controller.js):
/// `connect` brings the list (id, title, side, SF Symbol); a tap replies with the button's id and the page clicks its
/// own element (a link, the search toggle, the share button). Every page sends a list, an empty one too, so a screen
/// never keeps an older page's buttons. Only the items this component added are ever removed - the Done button of a
/// modal and the Back button stay (`leftItemsSupplementBackButton`).
final class NavButtonComponent: BridgeComponent {
    override class var name: String { "button" }

    private var added: [UIBarButtonItem] = []

    override func onReceive(message: Message) {
        guard message.event == "connect", let data: ConnectData = message.data() else { return }

        Task { @MainActor in
            self.show(data.buttons)
        }
    }

    @MainActor private func show(_ buttons: [Button]) {
        guard let viewController = delegate?.destination as? UIViewController else { return }
        let item = viewController.navigationItem

        item.leftBarButtonItems = (item.leftBarButtonItems ?? []).filter { !added.contains($0) }
        item.rightBarButtonItems = (item.rightBarButtonItems ?? []).filter { !added.contains($0) }

        let left = buttons.filter { $0.side == "left" }.map(barItem)
        // The first right button sits at the far right
        let right = buttons.filter { $0.side != "left" }.map(barItem)
        added = left + right

        guard !added.isEmpty else { return }

        item.leftItemsSupplementBackButton = true
        item.leftBarButtonItems = (item.leftBarButtonItems ?? []) + left
        item.rightBarButtonItems = (item.rightBarButtonItems ?? []) + right
    }

    @MainActor private func barItem(_ button: Button) -> UIBarButtonItem {
        let action = UIAction { [weak self] _ in
            self?.tapped(button.id)
        }

        let barItem: UIBarButtonItem
        if let name = button.iosImage, let image = UIImage(systemName: name) {
            barItem = UIBarButtonItem(image: image, primaryAction: action)
        } else {
            barItem = UIBarButtonItem(title: button.title, primaryAction: action)
        }
        barItem.accessibilityLabel = button.title

        return barItem
    }

    private func tapped(_ id: String) {
        Task {
            try? await reply(to: "connect", with: Tap(id: id))
        }
    }

    struct ConnectData: Decodable {
        let buttons: [Button]
    }

    struct Button: Decodable {
        let id: String
        let title: String
        let side: String
        let iosImage: String?
    }

    struct Tap: Encodable {
        let id: String
    }
}
