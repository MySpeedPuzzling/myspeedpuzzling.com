import HotwireNative
import UIKit

/// The top bar of Jan's decision (2026-12-02, docs/features/mobile-apps/native-chrome.md "Top bar"): no title text, on
/// the tab roots the logo left (to Home) and Search, Messages, Notifications / Sign in and the menu ☰ right; the
/// player's picture is the Profile tab's icon. The server sends that bar only to shells advertising this name.
/// Handles no message - NavButtonComponent draws the bar, AuthStateComponent brings the picture.
final class TopBarCapability: BridgeComponent {
    override class var name: String { "top-bar" }

    override func onReceive(message: Message) {}
}

extension HotwireTabBarController {
    /// Selects a tab by its name (`home`, `puzzles`, ...) back on its first screen: the top bar's logo goes to the Hub
    func selectTab(named name: String) {
        guard let index = HotwireTab.all.firstIndex(where: { $0.url.lastPathComponent == name }) else { return }

        if #available(iOS 18.0, *), tabs.indices.contains(index) {
            selectedTab = tabs[index]
        } else {
            selectedIndex = index
        }
        navigator(for: HotwireTab.all[index])?.rootViewController.popToRootViewController(animated: true)
    }
}

/// The Profile tab's icon: the signed-in player's picture (round, cached), the initial on the brand colour until it
/// loads or without a picture, the default person symbol for a guest.
@MainActor
enum ProfileTabAvatar {
    private static let cache = NSCache<NSString, UIImage>()
    private static let size: CGFloat = 28
    private static var shown: String?

    /// A new scene has a new tab bar: the picture is set again by the next auth-state report
    static func forget() {
        shown = nil
    }

    static func apply(signedIn: Bool, avatarURL: String?, initials: String?, to controller: HotwireTabBarController) {
        guard let index = HotwireTab.all.firstIndex(where: { $0.url.lastPathComponent == "profile" }) else { return }

        let key = signedIn ? "\(avatarURL ?? "")|\(initials ?? "")" : "guest"
        guard key != shown else { return }
        shown = key

        guard signedIn else {
            if let image = HotwireTab.all[index].image {
                set(image.withRenderingMode(.alwaysTemplate), at: index, in: controller, original: false)
            }
            return
        }

        set(round(initialsImage(initials ?? "?")), at: index, in: controller)

        guard let avatarURL, let url = URL(string: avatarURL), AvatarButton.isOwnHost(url) else { return }

        if let cached = cache.object(forKey: avatarURL as NSString) {
            set(cached, at: index, in: controller)
            return
        }

        Task {
            var request = URLRequest(url: url, timeoutInterval: 15)
            request.setValue(Hotwire.config.userAgent, forHTTPHeaderField: "User-Agent")
            guard let (data, _) = try? await URLSession.shared.data(for: request), let image = UIImage(data: data) else { return }
            let rounded = round(image)
            cache.setObject(rounded, forKey: avatarURL as NSString)
            // Only if the player has not changed meanwhile
            guard shown == key else { return }
            set(rounded, at: index, in: controller)
        }
    }

    private static func set(_ image: UIImage, at index: Int, in controller: HotwireTabBarController, original keepColours: Bool = true) {
        let original = keepColours ? image.withRenderingMode(.alwaysOriginal) : image
        if #available(iOS 18.0, *), controller.tabs.indices.contains(index) {
            controller.tabs[index].image = original
        } else if let items = controller.tabBar.items, items.indices.contains(index) {
            items[index].image = original
            items[index].selectedImage = original
        }
    }

    private static func round(_ image: UIImage) -> UIImage {
        UIGraphicsImageRenderer(size: CGSize(width: size, height: size)).image { _ in
            UIBezierPath(ovalIn: CGRect(x: 0, y: 0, width: size, height: size)).addClip()
            image.draw(in: CGRect(x: 0, y: 0, width: size, height: size))
        }
    }

    private static func initialsImage(_ initials: String) -> UIImage {
        UIGraphicsImageRenderer(size: CGSize(width: size, height: size)).image { _ in
            Brand.primaryUIColor.setFill()
            UIBezierPath(ovalIn: CGRect(x: 0, y: 0, width: size, height: size)).fill()
            let text = NSAttributedString(string: String(initials.prefix(1)), attributes: [
                .font: UIFont.systemFont(ofSize: 13, weight: .semibold),
                .foregroundColor: UIColor.white,
            ])
            let textSize = text.size()
            text.draw(at: CGPoint(x: (size - textSize.width) / 2, y: (size - textSize.height) / 2))
        }
    }
}
