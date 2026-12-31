import UIKit
import WebKit

/// The system's share sheet. On an iPad it is a popover, and a popover without a source ends the app - so this is the only
/// place that makes one, and it cannot be made without a place (ios/check-popovers.sh, docs/features/mobile-apps/ipad.md).
/// The iPhone shows the same sheet from the bottom as ever.
final class SharePopover: UIActivityViewController, UIPopoverPresentationControllerDelegate {
    /// Where it comes from: at a point of a view, with an arrow - or in the middle of the view, without one
    struct Place: Equatable {
        let rect: CGRect
        let arrow: Bool

        /// Pure: at the finger that asked for it, as long as that was just now and is still in sight
        static func of(touch: CGPoint?, age: TimeInterval, in bounds: CGRect) -> Place {
            guard let touch, age <= patience, bounds.contains(touch) else { return middle(of: bounds) }
            return Place(rect: CGRect(x: touch.x - 1, y: touch.y - 1, width: 2, height: 2), arrow: true)
        }

        static func middle(of bounds: CGRect) -> Place {
            Place(rect: CGRect(x: bounds.midX, y: bounds.midY, width: 1, height: 1), arrow: false)
        }

        /// A picture is fetched first, so some seconds may lie between the tap and the sheet
        static let patience: TimeInterval = 15
    }

    /// `screen`: whose page asked; its web view knows where it was touched last
    @MainActor static func make(_ items: [Any], for screen: UIViewController, web: WKWebView?) -> SharePopover {
        let sheet = SharePopover(activityItems: items, applicationActivities: nil)
        // A tab has one web view for all its screens: one that is not on the screen now is no source either
        let web = web?.window == nil ? nil : web
        let source: UIView = web ?? screen.view
        let touch = (web as? MspWebView)?.lastTouch
        let place = Place.of(touch: touch?.point, age: touch.map { ProcessInfo.processInfo.systemUptime - $0.at } ?? 0, in: source.bounds)
        sheet.come(from: place, of: source)
        return sheet
    }

    private func come(from place: Place, of source: UIView) {
        guard let popover = popoverPresentationController else { return }
        popover.sourceView = source
        popover.sourceRect = place.rect
        popover.permittedArrowDirections = place.arrow ? .any : []
        popover.delegate = self
    }

    /// The window was turned or resized: what was touched is somewhere else now
    func popoverPresentationController(_ controller: UIPopoverPresentationController, willRepositionPopoverTo rect: UnsafeMutablePointer<CGRect>, in view: AutoreleasingUnsafeMutablePointer<UIView>) {
        controller.permittedArrowDirections = []
        rect.pointee = Place.middle(of: view.pointee.bounds).rect
    }
}
