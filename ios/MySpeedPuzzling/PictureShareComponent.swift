import HotwireNative
import Photos
import UIKit

/// Bridge component "picture-share" (docs/features/mobile-apps/share-studio.md, web: assets/native_pictures.js; Android
/// PictureShareComponent.kt): pictures drawn in the page come straight here, in parts (PictureInbox), then one `share`,
/// `save` or `story` for all of them. Every message is answered by its own id (`replacing`): the library remembers only the
/// last one per event. `share` is answered twice: `opened`, then what came of it once the window is closed.
final class PictureShareComponent: BridgeComponent {
    override class var name: String { "picture-share" }

    private let inbox = PictureInbox()

    override func onReceive(message: Message) {
        Task { @MainActor in
            switch message.event {
            case "connect":
                await self.answer(message, Abilities(saves: true, stories: InstagramStory.isThere))
            case "picture":
                let part: PictureInbox.Part? = message.data()
                var received = false
                if let part {
                    received = await self.inbox.receive(part)
                }
                await self.answer(message, Answer(result: received ? PictureShare.received : PictureShare.refused))
            case "share", "save", "story":
                await self.handOn(message)
            default:
                break
            }
        }
    }

    private func handOn(_ message: Message) async {
        guard let order: Order = message.data(), let files = await inbox.pictures(order.batch) else {
            await answer(message, Answer(result: PictureShare.failed))
            return
        }

        switch message.event {
        case "share":
            await share(files, for: message)
        case "save":
            await answer(message, Answer(result: PictureShare.save(files)))
        default:
            await answer(message, Answer(result: InstagramStory.open(files, appId: order.appId ?? "")))
        }
    }

    private func share(_ files: [URL], for message: Message) async {
        // Closed meanwhile, or another window is there already: nothing would open
        guard let screen = delegate?.destination as? UIViewController, screen.viewIfLoaded?.window != nil, screen.presentedViewController == nil else {
            await answer(message, Answer(result: PictureShare.failed))
            return
        }

        let sheet = UIActivityViewController(activityItems: files, applicationActivities: nil)
        var told = false
        let tell = { [weak self] (result: String) in
            guard !told else { return }
            told = true
            Task { await self?.answer(message, Answer(result: result)) }
        }
        sheet.completionWithItemsHandler = { [weak sheet] activity, completed, _, _ in
            if let result = PictureShare.outcome(completed: completed, chosen: activity != nil) {
                tell(result)
                return
            }
            // An app was chosen and left: usually the window is back for another try, then it is asked again
            Task { @MainActor in
                try? await Task.sleep(for: .seconds(1))
                if sheet?.presentingViewController == nil {
                    tell(PictureShare.cancelled)
                }
            }
        }
        sheet.popoverPresentationController?.sourceView = screen.view
        sheet.popoverPresentationController?.sourceRect = CGRect(x: screen.view.bounds.midX, y: screen.view.bounds.midY, width: 0, height: 0)
        screen.present(sheet, animated: true)
        await answer(message, Answer(result: PictureShare.opened, tells: true))
    }

    private func answer<Reply: Encodable>(_ message: Message, _ reply: Reply) async {
        _ = try? await self.reply(with: message.replacing(data: reply))
    }

    struct Order: Decodable {
        let batch: String
        let appId: String?
    }

    struct Abilities: Encodable {
        let saves: Bool
        let stories: Bool
    }

    struct Answer: Encodable {
        let result: String
        var tells: Bool?
    }
}

/// The contract's words and what needs no screen
enum PictureShare {
    static let received = "received"
    static let refused = "refused"
    static let opened = "opened"
    static let completed = "completed"
    static let cancelled = "cancelled"
    static let saved = "saved"
    static let denied = "denied"
    static let failed = "failed"

    /// nil = an app was chosen and left again; the window may still be there
    static func outcome(completed: Bool, chosen: Bool) -> String? {
        if completed {
            return Self.completed
        }

        return chosen ? nil : cancelled
    }

    /// All of them or none (one change of the library), a second apart so Photos keeps their order
    static func save(_ files: [URL], now: Date = Date()) async -> String {
        guard ImageActions.maySave(await PHPhotoLibrary.requestAuthorization(for: .addOnly)) else { return denied }

        do {
            try await PHPhotoLibrary.shared().performChanges {
                for (index, file) in files.enumerated() {
                    let request = PHAssetCreationRequest.forAsset()
                    request.creationDate = now.addingTimeInterval(TimeInterval(index))
                    request.addResource(with: .photo, fileURL: file, options: nil)
                }
            }

            return saved
        } catch {
            return failed
        }
    }
}

/// Instagram's own story editor (share-studio.md "Instagram stories", Meta's "Sharing to stories"): the photo as the
/// background, our label as a sticker the player can move. The App ID comes from the page (`INSTAGRAM_STORIES_APP_ID`).
@MainActor
enum InstagramStory {
    static let unavailable = "unavailable"

    /// Needs `instagram-stories` in LSApplicationQueriesSchemes
    static var isThere: Bool {
        UIApplication.shared.canOpenURL(URL(string: "instagram-stories://share")!)
    }

    nonisolated static func url(appId: String) -> URL? {
        guard (1...32).contains(appId.count), appId.allSatisfy({ ("0"..."9").contains($0) }) else { return nil }

        return URL(string: "instagram-stories://share?source_application=\(appId)")
    }

    nonisolated static func pasteboardItem(ground: Data, sticker: Data?) -> [String: Any] {
        var item: [String: Any] = ["com.instagram.sharedSticker.backgroundImage": ground]
        item["com.instagram.sharedSticker.stickerImage"] = sticker

        return item
    }

    static func open(_ files: [URL], appId: String) async -> String {
        guard let url = url(appId: appId), files.count <= 2, let first = files.first, let ground = try? Data(contentsOf: first) else { return PictureShare.failed }
        guard isThere else { return unavailable }

        let sticker = files.dropFirst().first.flatMap { try? Data(contentsOf: $0) }
        UIPasteboard.general.setItems([pasteboardItem(ground: ground, sticker: sticker)], options: [.expirationDate: Date().addingTimeInterval(5 * 60)])

        return await UIApplication.shared.open(url) ? PictureShare.opened : unavailable
    }
}
