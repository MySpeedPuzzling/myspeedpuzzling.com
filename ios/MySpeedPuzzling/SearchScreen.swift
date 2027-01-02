import HotwireNative
import UIKit
import WebKit

/// The native search screen (docs/features/site-search.md): the path configuration opens the search page
/// (`/native/{locale}/search`, `view_controller: search`, a full-screen modal - SceneController) here. The system's
/// search bar in the navigation bar with Cancel, the scan as its trailing icon - it becomes first responder before the
/// screen fades in, so the keyboard comes up with it every time (a script focus in a web view needs a touch first). The web page below
/// shows the empty state and the results; the bridge component `search` (SearchComponent) connects the two. A tapped
/// result is an ordinary visit: Hotwire closes this screen and pushes the page on the tab it was opened from.
final class SearchScreen: HotwireWebViewController, UISearchBarDelegate, HasPageLook {
    private(set) lazy var pageLook = PageLook(self)
    /// The path-configuration property `view_controller` of the search page (NativePathConfiguration)
    static let viewControllerName = "search"

    private let searchBar = UISearchBar()
    private weak var component: SearchComponent?
    private var scanLocked = false
    private var scanTitle = AppLanguage.text("search.scan")
    /// The app's loading state (LoadingState, as MspWebViewController): white, the logo only on a slow load - never
    /// Hotwire's grey spinner over the empty page
    private let loading = LoadingState()

    override func viewDidLoad() {
        super.viewDidLoad()
        view.backgroundColor = Palette.page
        paintGround()
        loading.install(in: visitableView)
        // The page starts below the bar (the field sits in it) and runs to the bottom - a full-screen modal has no tab bar
        edgesForExtendedLayout = []

        // The system's search bar as Mail, Notes or Settings show it: the field with Cancel beside it, the scan as the
        // field's own trailing icon (the bookmark slot - it gives way to the clear button while there is text)
        searchBar.placeholder = AppLanguage.text("search.placeholder")
        searchBar.searchBarStyle = .minimal
        // An iPad ignores this one, and the screen covers everything: nobody would get out (ipad.md)
        searchBar.showsCancelButton = !Self.needsOwnClose(on: traitCollection.userInterfaceIdiom)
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
        if Self.needsOwnClose(on: traitCollection.userInterfaceIdiom) {
            navigationItem.rightBarButtonItem = UIBarButtonItem(systemItem: .close, primaryAction: UIAction { [weak self] _ in
                self?.close()
            })
        }
    }

    /// Apple shows a search bar's Cancel on the iPhone only
    static func needsOwnClose(on idiom: UIUserInterfaceIdiom) -> Bool {
        idiom == .pad
    }

    private func close() {
        searchBar.resignFirstResponder()
        dismiss(animated: true)
    }

    /// Added to the modal's navigation controller before it is presented: it fades in where the bar already is
    override func didMove(toParent parent: UIViewController?) {
        super.didMove(toParent: parent)
        parent?.modalTransitionStyle = .crossDissolve
    }

    override func viewWillAppear(_ animated: Bool) {
        super.viewWillAppear(animated)
        pageLook.wear()
        // Before the animation: the keyboard rises together with the screen
        searchBar.becomeFirstResponder()
    }

    override func viewDidAppear(_ animated: Bool) {
        super.viewDidAppear(animated)
        // Scrolling the results puts the keyboard away
        visitableView.webView?.scrollView.keyboardDismissMode = .onDrag
        // Back from the scanner or the members-only modal, the field without the keyboard
        keepCancelEnabled()
    }

    override func viewWillDisappear(_ animated: Bool) {
        super.viewWillDisappear(animated)
        searchBar.resignFirstResponder()
    }

    override func visitableWillDeactivateWebView() {
        loading.webViewWillLeave()
        super.visitableWillDeactivateWebView()
    }

    override func visitableDidActivateWebView(_ webView: WKWebView) {
        super.visitableDidActivateWebView(webView)
        loading.webViewActivated(webView)
    }

    override func visitableDidRender() {
        super.visitableDidRender()
        loading.pageRendered(in: visitableView.webView)
    }

    override func showVisitableActivityIndicator() {
        loading.loadingStarted()
    }

    override func hideVisitableActivityIndicator() {
        loading.loadingEnded()
        super.hideVisitableActivityIndicator()
    }

    // MARK: - The page (SearchComponent)

    func connected(to component: SearchComponent, data: SearchBridge.ConnectData) {
        self.component = component
        if let placeholder = data.placeholder, !placeholder.isEmpty {
            searchBar.placeholder = placeholder
        }
        scanLocked = data.scanLocked == true
        if let title = data.scanTitle, !title.isEmpty {
            scanTitle = title
        }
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
        nameScanButton()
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
        close()
    }

    func searchBarTextDidEndEditing(_ searchBar: UISearchBar) {
        // After the bar has finished: it disables its Cancel as the field gives up the keyboard
        DispatchQueue.main.async { [weak self] in
            self?.keepCancelEnabled()
        }
    }

    /// Cancel (✕ on iOS 26+) closes the screen with the first tap, keyboard up or not (F19). A bare UISearchBar disables
    /// its Cancel whenever the field stops editing - a tap outside, Search, the scan, a drag of the results - and a tap
    /// on the disabled button falls through to the field: it only brings the keyboard back, the second tap closes. The
    /// system's search screens (UISearchController) keep it enabled while they are shown - so does this one.
    private func keepCancelEnabled() {
        guard searchBar.showsCancelButton else { return }
        Self.cancelButton(in: searchBar)?.isEnabled = true
    }

    /// The bar's own Cancel: its one button outside the text field (the field's own are the clear and scan buttons)
    private static func cancelButton(in searchBar: UISearchBar) -> UIButton? {
        let field = searchBar.searchTextField
        var queue: [UIView] = [searchBar]
        while !queue.isEmpty {
            let view = queue.removeFirst()
            if view === field {
                continue
            }
            if let button = view as? UIButton {
                return button
            }
            queue.append(contentsOf: view.subviews)
        }

        return nil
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
            nameScanButton()
            return
        }

        let size = CGSize(width: barcode.size.width + 4, height: barcode.size.height + 2)
        let image = LookPicture.draw {
            UIGraphicsImageRenderer(size: size).image { _ in
                barcode.draw(at: CGPoint(x: 0, y: 2))
                lock.draw(at: CGPoint(x: size.width - lock.size.width, y: 0))
            }
        }
        searchBar.setImage(image, for: .bookmark, state: .normal)
        nameScanButton()
    }

    /// VoiceOver reads the scan, not the system's "Bookmarks": the bookmark button is the field's right view
    private func nameScanButton() {
        guard let button = searchBar.searchTextField.rightView as? UIButton else { return }
        button.accessibilityLabel = scanTitle
    }
}
