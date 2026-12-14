import HotwireNative
import StoreKit
import UIKit

/// Bridge component "review-prompt" (docs/features/mobile-apps/review-prompt.md, web: native_review_prompt_controller.js):
/// asks for the App Store's own rating window after a saved result. iOS decides whether it shows (at most three times a
/// year, never in TestFlight) and never tells - so there is no reply. The page decides the moment, never a button.
final class ReviewPromptComponent: BridgeComponent {
    override class var name: String { "review-prompt" }

    override func onReceive(message: HotwireNative.Message) {
        guard message.event == "ask" else { return }

        Task { @MainActor [weak self] in
            // The page must still be the one on the screen, with nothing native over it
            guard let screen = self?.delegate?.destination as? UIViewController,
                  screen.presentedViewController == nil,
                  let scene = screen.view.window?.windowScene,
                  scene.activationState == .foregroundActive else { return }

            AppStore.requestReview(in: scene)
        }
    }
}
