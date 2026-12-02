import HotwireNative
import UIKit

/// Bridge component "share" (docs/features/mobile-apps/native-chrome.md WP13, web: assets/native_bridge.js
/// `sendToNative('share', ...)` from share_link_controller.js / share_image_controller.js): the native share sheet for
/// a link (a puzzle, a profile) or for an image of this site (the result card). An image is downloaded from the app's
/// own site only (a path the page names), never from a URL the page hands over.
final class ShareComponent: BridgeComponent {
    override class var name: String { "share" }

    override func onReceive(message: Message) {
        guard message.event == "share", let data: ShareData = message.data() else { return }

        Task { @MainActor in
            await self.share(data)
        }
    }

    @MainActor private func share(_ data: ShareData) async {
        guard let viewController = delegate?.destination as? UIViewController else { return }
        var items: [Any] = []

        if let path = data.imageUrl, let fileURL = await Self.downloadImage(path: path, title: data.title) {
            items.append(fileURL)
        } else if let link = data.url, let url = URL(string: link), ["https", "http"].contains(url.scheme) {
            items.append(url)
        }

        guard !items.isEmpty else { return }

        let sheet = UIActivityViewController(activityItems: items, applicationActivities: nil)
        sheet.popoverPresentationController?.sourceView = viewController.view
        sheet.popoverPresentationController?.sourceRect = CGRect(x: viewController.view.bounds.midX, y: viewController.view.bounds.midY, width: 0, height: 0)
        viewController.present(sheet, animated: true)
    }

    /// The image at a path of the app's own site, saved as a temporary file named after the title.
    private static func downloadImage(path: String, title: String?) async -> URL? {
        guard path.hasPrefix("/"), !path.hasPrefix("//"),
              let url = URL(string: path, relativeTo: Environment.baseURL)?.absoluteURL,
              url.host == Environment.baseURL.host else { return nil }

        var request = URLRequest(url: url, timeoutInterval: 15)
        request.setValue(Hotwire.config.userAgent, forHTTPHeaderField: "User-Agent")

        guard let (data, response) = try? await URLSession.shared.data(for: request),
              (response as? HTTPURLResponse)?.statusCode == 200 else { return nil }

        let fileExtension = (response as? HTTPURLResponse)?.mimeType == "image/png" ? "png" : "jpg"
        let name = (title ?? "MySpeedPuzzling").components(separatedBy: CharacterSet(charactersIn: "/\\:?%*|\"<>")).joined()
        let file = FileManager.default.temporaryDirectory.appendingPathComponent("\(name.isEmpty ? "MySpeedPuzzling" : name).\(fileExtension)")

        do {
            try data.write(to: file, options: .atomic)
            return file
        } catch {
            return nil
        }
    }

    struct ShareData: Decodable {
        let url: String?
        let title: String?
        let imageUrl: String?
    }
}
