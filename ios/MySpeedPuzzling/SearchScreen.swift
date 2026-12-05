import HotwireNative
import UIKit
import WebKit

/// The native search screen (docs/features/site-search.md): the path configuration opens the search page
/// (`/native/{locale}/search`, `view_controller: search`, a full-screen modal - SceneController) here. The system's
/// search bar in the navigation bar with Cancel, the scan as its trailing icon - it becomes first responder before the
/// screen fades in, so the keyboard comes up with it every time (a script focus in a web view needs a touch first). The web page below
/// shows the empty state and the results; the bridge component `search` (SearchComponent) connects the two. A tapped
/// result is an ordinary visit: Hotwire closes this screen and pushes the page on the tab it was opened from.
final class SearchScreen: HotwireWebViewController, UISearchBarDelegate {
    /// The path-configuration property `view_controller` of the search page (NativePathConfiguration)
    static let viewControllerName = "search"

    private let searchBar = UISearchBar()
    private weak var component: SearchComponent?
    private var scanLocked = false

    override func viewDidLoad() {
        super.viewDidLoad()
        view.backgroundColor = .white
        // The page starts below the bar (the field sits in it) and runs to the bottom - a full-screen modal has no tab bar
        edgesForExtendedLayout = []

        // The system's search bar as Mail, Notes or Settings show it: the field with Cancel beside it, the scan as the
        // field's own trailing icon (the bookmark slot - it gives way to the clear button while there is text)
        searchBar.placeholder = NSLocalizedString("search.placeholder", comment: "Search field placeholder")
        searchBar.searchBarStyle = .minimal
        searchBar.showsCancelButton = true
        searchBar.showsBookmarkButton = true
        searchBar.autocapitalizationType = .none
        searchBar.autocorrectionType = .no
        searchBar.spellCheckingType = .no
        searchBar.searchTextField.returnKeyType = .search
        searchBar.searchTextField.enablesReturnKeyAutomatically = false
        searchBar.delegate = self
        showScanIcon()
        navigationItem.titleView = searchBar
        navigationItem.hidesBackButton = true
    }

    /// Added to the modal's navigation controller before it is presented: it fades in where the bar already is
    override func didMove(toParent parent: UIViewController?) {
        super.didMove(toParent: parent)
        parent?.modalTransitionStyle = .crossDissolve
    }

    override func viewWillAppear(_ animated: Bool) {
        super.viewWillAppear(animated)
        // Before the animation: the keyboard rises together with the screen
        searchBar.becomeFirstResponder()
    }

    override func viewDidAppear(_ animated: Bool) {
        super.viewDidAppear(animated)
        // Scrolling the results puts the keyboard away
        visitableView.webView?.scrollView.keyboardDismissMode = .onDrag
    }

    override func viewWillDisappear(_ animated: Bool) {
        super.viewWillDisappear(animated)
        searchBar.resignFirstResponder()
    }

    // MARK: - The page (SearchComponent)

    func connected(to component: SearchComponent, data: SearchBridge.ConnectData) {
        self.component = component
        if let placeholder = data.placeholder, !placeholder.isEmpty {
            searchBar.placeholder = placeholder
        }
        scanLocked = data.scanLocked == true
        showScanIcon()
        visitableView.webView?.scrollView.keyboardDismissMode = .onDrag

        switch SearchBridge.onConnect(fieldText: searchBar.text ?? "", pageQuery: data.query) {
        case .showInField(let text):
            searchBar.text = text
        case .sendToPage(let text):
            component.send(.query(text))
        case nil:
            break
        }
    }

    func fill(_ query: String) {
        guard let text = SearchBridge.fillText(current: searchBar.text ?? "", incoming: query) else { return }
        searchBar.text = text
    }

    // MARK: - The field

    func searchBar(_ searchBar: UISearchBar, textDidChange searchText: String) {
        component?.send(.query(searchText))
    }

    func searchBar(_ searchBar: UISearchBar, shouldChangeTextIn range: NSRange, replacementText text: String) -> Bool {
        let current = (searchBar.text ?? "") as NSString
        return current.replacingCharacters(in: range, with: text).count <= SearchBridge.maxLength
    }

    func searchBarSearchButtonClicked(_ searchBar: UISearchBar) {
        component?.send(.submit(searchBar.text ?? ""))
        searchBar.resignFirstResponder()
    }

    func searchBarBookmarkButtonClicked(_ searchBar: UISearchBar) {
        searchBar.resignFirstResponder()
        component?.send(.scan)
    }

    func searchBarCancelButtonClicked(_ searchBar: UISearchBar) {
        searchBar.resignFirstResponder()
        dismiss(animated: true)
    }

    /// The barcode symbol in the field - with a small padlock while the scanner is for members only (the page decides
    /// what a tap opens)
    private func showScanIcon() {
        let configuration = UIImage.SymbolConfiguration(pointSize: 17, weight: .regular)
        guard let barcode = UIImage(systemName: "barcode.viewfinder", withConfiguration: configuration)?
            .withTintColor(.secondaryLabel, renderingMode: .alwaysOriginal) else { return }

        guard scanLocked, let lock = UIImage(systemName: "lock.fill", withConfiguration: UIImage.SymbolConfiguration(pointSize: 8, weight: .bold))?
            .withTintColor(.secondaryLabel, renderingMode: .alwaysOriginal) else {
            searchBar.setImage(barcode, for: .bookmark, state: .normal)
            return
        }

        let size = CGSize(width: barcode.size.width + 4, height: barcode.size.height + 2)
        let image = UIGraphicsImageRenderer(size: size).image { _ in
            barcode.draw(at: CGPoint(x: 0, y: 2))
            lock.draw(at: CGPoint(x: size.width - lock.size.width, y: 0))
        }
        searchBar.setImage(image, for: .bookmark, state: .normal)
    }
}
