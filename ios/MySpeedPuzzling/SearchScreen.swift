import HotwireNative
import UIKit
import WebKit

/// The native search screen (docs/features/site-search.md): the path configuration opens the search page
/// (`/native/{locale}/search`, `view_controller: search`, a full-screen modal - SceneController) here. A native search
/// field in the bar - it becomes first responder before the screen animates in, so the keyboard comes up with it every
/// time (a script focus in a web view needs a touch first) - the scan button next to it, and close. The web page below
/// shows the empty state and the results; the bridge component `search` (SearchComponent) connects the two. A tapped
/// result is an ordinary visit: Hotwire closes this screen and pushes the page on the tab it was opened from.
final class SearchScreen: HotwireWebViewController, UISearchBarDelegate {
    /// The path-configuration property `view_controller` of the search page (NativePathConfiguration)
    static let viewControllerName = "search"

    private let searchBar = UISearchBar()
    private let scanButton = UIButton(type: .system)
    private let scanLock = UIImageView(image: UIImage(systemName: "lock.fill"))
    private weak var component: SearchComponent?

    override func viewDidLoad() {
        super.viewDidLoad()
        view.backgroundColor = .white
        // The page starts below the bar (the field sits in it) and runs to the bottom - a full-screen modal has no tab bar
        edgesForExtendedLayout = []

        searchBar.placeholder = NSLocalizedString("search.placeholder", comment: "Search field placeholder")
        searchBar.searchBarStyle = .minimal
        searchBar.autocapitalizationType = .none
        searchBar.autocorrectionType = .no
        searchBar.spellCheckingType = .no
        searchBar.searchTextField.returnKeyType = .search
        searchBar.searchTextField.enablesReturnKeyAutomatically = false
        searchBar.delegate = self
        navigationItem.titleView = searchBar
        navigationItem.hidesBackButton = true

        scanButton.setImage(UIImage(systemName: "barcode.viewfinder"), for: .normal)
        scanButton.tintColor = .label
        scanButton.accessibilityLabel = NSLocalizedString("search.scan", comment: "Scan button")
        scanButton.addAction(UIAction { [weak self] _ in self?.scanTapped() }, for: .touchUpInside)
        scanLock.tintColor = .secondaryLabel
        scanLock.preferredSymbolConfiguration = UIImage.SymbolConfiguration(pointSize: 9, weight: .bold)
        scanLock.translatesAutoresizingMaskIntoConstraints = false
        scanLock.isHidden = true
        scanButton.addSubview(scanLock)
        NSLayoutConstraint.activate([
            scanLock.topAnchor.constraint(equalTo: scanButton.topAnchor, constant: 2),
            scanLock.trailingAnchor.constraint(equalTo: scanButton.trailingAnchor, constant: -1),
        ])

        let close = UIBarButtonItem(systemItem: .close, primaryAction: UIAction { [weak self] _ in self?.close() })
        navigationItem.rightBarButtonItems = [close, UIBarButtonItem(customView: scanButton)]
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
        if let title = data.scanTitle, !title.isEmpty {
            scanButton.accessibilityLabel = title
        }
        scanLock.isHidden = data.scanLocked != true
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

    private func scanTapped() {
        searchBar.resignFirstResponder()
        component?.send(.scan)
    }

    private func close() {
        searchBar.resignFirstResponder()
        dismiss(animated: true)
    }
}
