import HotwireNative
import UIKit

/// The app's web screens (AppDelegate `defaultViewController`): Hotwire's own, with a close (✕) on sheets instead of
/// its Done - on iOS 26 Done is a tinted checkmark in a brand-red circle, which reads as "confirm" on the menu sheet
/// and the sign-in sheet, where nothing is confirmed (Jan's review 2026-12-02). Android's sheets show ✕ too.
final class MspWebViewController: HotwireWebViewController {
    override func viewDidLoad() {
        super.viewDidLoad()

        guard presentingViewController != nil || navigationController?.presentingViewController != nil,
              navigationController?.viewControllers.first === self || navigationController == nil else { return }

        let close = UIBarButtonItem(systemItem: .close, primaryAction: UIAction { [weak self] _ in
            self?.dismiss(animated: true)
        })
        // The system close item carries its own localized "Close" for VoiceOver
        navigationItem.rightBarButtonItem = close
    }
}
