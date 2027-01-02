import HotwireNative
import UIKit
import WebKit

/// Bridge component "action-list" (docs/design-system/action-lists.md "In the apps", web: assets/native_action_list.js;
/// Android ActionListComponent.kt): the list behind ⋯ as Apple's own menu at the button. The page sends the lines, the
/// reply is the number of the tapped one (none = closed without a choice) and the page clicks its own line.
final class ActionListComponent: BridgeComponent {
    override class var name: String { "action-list" }

    override func onReceive(message: Message) {
        guard message.event == "open" else { return }

        Task { @MainActor [weak self] in
            guard let self else { return }
            guard let list: ActionList = message.data(), !list.lines.isEmpty,
                  let web = (self.delegate?.destination as? Visitable)?.visitableView.webView, web.window != nil else {
                self.answer(message, line: nil)
                return
            }

            ActionListButton.open(list, in: web) { [weak self] line in self?.answer(message, line: line) }
        }
    }

    private func answer(_ message: Message, line: Int?) {
        Task { try? await self.reply(with: message.replacing(data: Answer(line: line))) }
    }

    struct Answer: Encodable {
        let line: Int?
    }
}

/// Only a name, and only an iPad says it: the page gives its lists to Apple's menu in a wide window too, not only in one as narrow
/// as a phone (docs/design-system/action-lists.md "In the apps"). Without it a wide window keeps the page's own list beside the
/// button: an Android tablet, and 1.5.0. Handles no message, the list comes through ActionListComponent.
final class WideActionListCapability: BridgeComponent {
    override class var name: String { "action-list-wide" }

    static func isNeeded(on idiom: UIUserInterfaceIdiom) -> Bool { idiom == .pad }

    override func onReceive(message: Message) {}
}

struct ActionList: Decodable {
    struct Place: Decodable {
        let x, y, width, height: Double
    }

    struct Line: Decodable {
        let label: String
        let note: String?
        /// The note can be left out
        let spare: Bool
        /// The words for a line only members have ("Members only")
        let members: String?
        let icon: String?
        let group: Int
        /// The small words over its group, on the group's first line
        let heading: String?
        let chosen: Bool
        let danger: Bool
        let off: Bool
    }

    /// What the list belongs to, when it is one row among others: the menu covers the row
    let row: String?
    let button: Place
    let lines: [Line]

    /// Pure (ActionListTests): the page's lines as a menu, its groups parted by lines. Apple's menu has no place at a line's end,
    /// so "New" is left out, and the lock of a line for members is on its icon, as on the page's scan button - said in
    /// words to who hears the menu
    func menu(chosen: @escaping (Int) -> Void) -> UIMenu {
        var groups: [(heading: String?, lines: [UIAction])] = []
        var last: Int?

        for (index, line) in lines.enumerated() {
            var attributes: UIMenuElement.Attributes = []
            if line.danger { attributes.insert(.destructive) }
            if line.off { attributes.insert(.disabled) }
            let small = [line.spare ? nil : line.note, UIAccessibility.isVoiceOverRunning ? line.members : nil].compactMap { $0 }.joined(separator: " · ")
            let action = UIAction(
                title: line.label,
                subtitle: small.isEmpty ? nil : small,
                image: line.members == nil ? Self.picture(line.icon) : Self.locked(Self.picture(line.icon)),
                attributes: attributes,
                state: line.chosen ? .on : .off
            ) { _ in chosen(index) }

            if line.group != last { groups.append((line.heading, [])) }
            groups[groups.count - 1].lines.append(action)
            last = line.group
        }

        guard groups.count > 1 else { return UIMenu(title: row ?? "", children: groups.first?.lines ?? []) }
        return UIMenu(title: row ?? "", children: groups.map { UIMenu(title: $0.heading ?? "", options: .displayInline, children: $0.lines) })
    }

    /// The icon with a small lock at its corner, the icon cut out around it
    private static func locked(_ icon: UIImage?) -> UIImage? {
        guard let icon, let lock = UIImage(systemName: "lock.fill", withConfiguration: UIImage.SymbolConfiguration(pointSize: 8, weight: .bold)) else { return icon }
        let place = CGRect(x: icon.size.width - lock.size.width + 1, y: 0, width: lock.size.width, height: lock.size.height)

        return UIGraphicsImageRenderer(size: CGSize(width: icon.size.width + 1, height: icon.size.height)).image { context in
            icon.draw(at: .zero)
            context.cgContext.setBlendMode(.clear)
            context.cgContext.fillEllipse(in: place.insetBy(dx: -2, dy: -2))
            context.cgContext.setBlendMode(.normal)
            lock.draw(in: place)
        }.withRenderingMode(.alwaysTemplate)
    }

    private static func picture(_ address: String?) -> UIImage? {
        guard let address, let comma = address.firstIndex(of: ","), let data = Data(base64Encoded: String(address[address.index(after: comma)...])) else { return nil }
        return UIImage(data: data, scale: 3)?.withRenderingMode(.alwaysTemplate)
    }
}

/// Nothing to see: it lies over the page's ⋯, because Apple opens a menu only from a button
final class ActionListButton: UIButton {
    private var ended: ((Int?) -> Void)?
    private var line: Int?
    private(set) var isMenuOpen = false
    /// Apple opens one menu at a time
    private(set) static weak var shown: ActionListButton?

    /// An iPad was turned or its window resized: the page lays itself out anew and its ⋯ is somewhere else now, so the menu goes,
    /// without a choice (RootController)
    @MainActor static func windowChanged() {
        guard let button = shown else { return }
        if button.isMenuOpen { button.contextMenuInteraction?.dismissMenu() } else { button.end() }
    }

    @MainActor static func open(_ list: ActionList, in web: WKWebView, ended: @escaping (Int?) -> Void) {
        let scale = web.scrollView.zoomScale
        let button = ActionListButton(frame: CGRect(
            x: list.button.x * scale, y: list.button.y * scale, width: list.button.width * scale, height: list.button.height * scale
        ))
        button.ended = ended
        button.isAccessibilityElement = false
        button.showsMenuAsPrimaryAction = true
        // What deletes stays last, also when the menu opens upwards
        button.preferredMenuElementOrder = .fixed
        button.menu = list.menu { [weak button] in button?.line = $0 }
        web.scrollView.addSubview(button)
        shown = button
        button.performPrimaryAction()
    }

    override func contextMenuInteraction(_ interaction: UIContextMenuInteraction, willDisplayMenuFor configuration: UIContextMenuConfiguration, animator: (any UIContextMenuInteractionAnimating)?) {
        super.contextMenuInteraction(interaction, willDisplayMenuFor: configuration, animator: animator)
        isMenuOpen = true
    }

    override func contextMenuInteraction(_ interaction: UIContextMenuInteraction, willEndFor configuration: UIContextMenuConfiguration, animator: (any UIContextMenuInteractionAnimating)?) {
        super.contextMenuInteraction(interaction, willEndFor: configuration, animator: animator)

        if let animator {
            animator.addCompletion { [self] in end() }
        } else {
            end()
        }
    }

    /// The page is answered once, whatever closed the menu
    private func end() {
        removeFromSuperview()
        ended?(line)
        ended = nil
    }
}
