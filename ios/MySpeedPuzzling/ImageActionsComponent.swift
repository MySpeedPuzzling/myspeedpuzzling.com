import HotwireNative
import Photos
import UIKit

/// Bridge component "image-actions" (docs/features/mobile-apps/native-chrome.md "Image actions", web:
/// result_share_controller.js - a result's share sheet, Jan 2026-12-11; Android ImageActionsComponent.kt): Copy image
/// and Save image of a picture the page names. The page sends `copy` or `save` {imageUrl, title}; the picture is
/// downloaded from a path of the site only (SiteImageDownload - never a URL a page hands over), then put on the
/// pasteboard as it is (its bytes and type) or added to Photos (add-only access - `NSPhotoLibraryAddUsageDescription`).
/// The answer goes back to the same event {result: copied|saved|denied|failed}; the page says it in its own toast.
final class ImageActionsComponent: BridgeComponent {
    override class var name: String { "image-actions" }

    override func onReceive(message: Message) {
        let event = message.event
        guard event == ImageActions.copy || event == ImageActions.save else { return }
        let data: ActionData? = message.data()

        Task { @MainActor in
            let result = await self.perform(event, path: data?.imageUrl)
            _ = try? await self.reply(to: event, with: Reply(result: result))
        }
    }

    @MainActor private func perform(_ event: String, path: String?) async -> String {
        guard let path, let picture = await SiteImageDownload.picture(path: path) else { return ImageActions.failed }

        if event == ImageActions.copy {
            UIPasteboard.general.setData(picture.data, forPasteboardType: picture.type.identifier)

            return ImageActions.copied
        }

        let access = await PHPhotoLibrary.requestAuthorization(for: .addOnly)
        guard ImageActions.maySave(access) else { return ImageActions.denied }

        do {
            try await PHPhotoLibrary.shared().performChanges {
                PHAssetCreationRequest.forAsset().addResource(with: .photo, data: picture.data, options: nil)
            }

            return ImageActions.saved
        } catch {
            return ImageActions.failed
        }
    }

    struct ActionData: Decodable {
        let imageUrl: String?
        let title: String?
    }

    struct Reply: Encodable {
        let result: String
    }
}

/// The contract's words (NativeContractTest, native-chrome.md "Contract") and the one decision (unit-tested)
enum ImageActions {
    static let copy = "copy"
    static let save = "save"

    static let copied = "copied"
    static let saved = "saved"
    static let denied = "denied"
    static let failed = "failed"

    /// Add-only access given in full or limited - limited still adds
    static func maySave(_ status: PHAuthorizationStatus) -> Bool {
        status == .authorized || status == .limited
    }
}
