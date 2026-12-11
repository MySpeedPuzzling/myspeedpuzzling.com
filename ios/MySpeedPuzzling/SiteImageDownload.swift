import HotwireNative
import UIKit
import UniformTypeIdentifiers

/// A picture of the app's own site for the share sheet (ShareComponent) and Copy image / Save image
/// (ImageActionsComponent): downloaded from a path of the site only - never from a URL a page hands over (Android
/// SiteImages.kt). The shells download without the web view's cookies: the URL carries its own key or signature.
enum SiteImageDownload {
    struct Picture {
        let data: Data
        let type: UTType
    }

    /// The site's address of a path the page names - nil for anything that is not a path of this site
    static func siteURL(path: String, baseURL: URL = Environment.baseURL) -> URL? {
        guard path.hasPrefix("/"), !path.hasPrefix("//"), !path.contains("\\"),
              let url = URL(string: path, relativeTo: baseURL)?.absoluteURL,
              url.host == baseURL.host, url.scheme == baseURL.scheme else { return nil }

        return url
    }

    /// The picture's bytes and type (from the answer: the cards are JPEG, an older card PNG)
    static func picture(path: String) async -> Picture? {
        guard let url = siteURL(path: path) else { return nil }

        var request = URLRequest(url: url, cachePolicy: .reloadIgnoringLocalCacheData, timeoutInterval: 15)
        request.setValue(Hotwire.config.userAgent, forHTTPHeaderField: "User-Agent")

        guard let (data, response) = try? await URLSession.shared.data(for: request),
              let http = response as? HTTPURLResponse, http.statusCode == 200, !data.isEmpty else { return nil }

        return Picture(data: data, type: type(of: http.mimeType))
    }

    static func type(of mimeType: String?) -> UTType {
        switch mimeType?.lowercased() {
        case "image/png": return .png
        case "image/webp": return .webP
        case "image/gif": return .gif
        default: return .jpeg
        }
    }

    /// The picture saved as a temporary file named after the title - what the share sheet hands on
    static func temporaryFile(path: String, title: String?) async -> URL? {
        guard let picture = await picture(path: path) else { return nil }

        let fileExtension = picture.type.preferredFilenameExtension ?? "jpg"
        let name = (title ?? "MySpeedPuzzling").components(separatedBy: CharacterSet(charactersIn: "/\\:?%*|\"<>")).joined()
        let file = FileManager.default.temporaryDirectory.appendingPathComponent("\(name.isEmpty ? "MySpeedPuzzling" : name).\(fileExtension)")

        do {
            try picture.data.write(to: file, options: .atomic)
            return file
        } catch {
            return nil
        }
    }
}
