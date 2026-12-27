import UIKit

/// The window's root: today only the card, the tab bar controller with everything of the app in it. The menu "the page
/// slides aside" (docs/features/mobile-apps/native-chrome.md "The card") comes under the card, and moves it as one piece.
///
/// Two views around the content, because a shadow and cut corners exclude each other on one: `card` is moved and carries
/// the shadow, `clip` in it cuts the corners. At rest neither does anything, the app looks as if the content were the root.
/// The content is never resized for a movement, so its insets and the page's height stay as they are.
final class RootController: UIViewController {
    let content: UIViewController
    let card = UIView()
    let clip = UIView()

    init(content: UIViewController) {
        self.content = content
        super.init(nibName: nil, bundle: nil)
    }

    @available(*, unavailable)
    required init?(coder: NSCoder) {
        fatalError("init(coder:) is not used")
    }

    override func viewDidLoad() {
        super.viewDidLoad()
        view.backgroundColor = Palette.page

        addChild(content)
        fill(view, with: card)
        fill(card, with: clip)
        fill(clip, with: content.view)
        content.didMove(toParent: self)
    }

    /// Constraints, not frames: a frame set while the card is moved aside would fight with its transform
    private func fill(_ outer: UIView, with inner: UIView) {
        inner.translatesAutoresizingMaskIntoConstraints = false
        outer.addSubview(inner)
        NSLayoutConstraint.activate([
            inner.topAnchor.constraint(equalTo: outer.topAnchor),
            inner.bottomAnchor.constraint(equalTo: outer.bottomAnchor),
            inner.leadingAnchor.constraint(equalTo: outer.leadingAnchor),
            inner.trailingAnchor.constraint(equalTo: outer.trailingAnchor),
        ])
    }

    // What the system asks the window's root is the content's to answer
    override var childForStatusBarStyle: UIViewController? { content }
    override var childForStatusBarHidden: UIViewController? { content }
    override var childForHomeIndicatorAutoHidden: UIViewController? { content }
    override var childForScreenEdgesDeferringSystemGestures: UIViewController? { content }
}
