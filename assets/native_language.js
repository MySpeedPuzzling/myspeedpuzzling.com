// The language of the apps (docs/features/mobile-apps/native-chrome.md "Choosing the language"). Every tab and the menu
// sheet have a WebView of their own: the language is chosen in the sheet, and the page under it loads again at once
// (NativeLanguageController). Every other tab still shows the language before - it loads its page again when it is
// shown, and the server answers in the chosen language (NativeLanguageRedirectSubscriber).
//
// The server writes the chosen language a page was rendered for into `<meta name="msp-language">`; the last one heard
// is kept in localStorage, shared by all the app's WebViews. A page whose meta differs from it is from before the choice.
// Never reloaded: a page with something typed, or one the server marks (`data-keeps-page`: a running clock, the camera,
// a draft - NativePathConfiguration::NO_PULL_TO_REFRESH_EXACT_ROUTES). The sheet cannot see the page under it, so that
// page notes it when its ☰ is tapped and the language form sends it along (`keep`).

import { hasTouchedField, LIVE_ROOT, OPEN_OVER_THE_PAGE, restoredFromSnapshot, WIDGETS } from './native_page_cache.js';

export const LANGUAGE_KEY = 'msp-native-language';
export const KEEP_KEY = 'msp-native-menu-over-kept-page';
const MENU_BUTTON = '[data-native-nav-buttons-target][data-id="menu"]';
const LANGUAGE_FORM = 'form[data-msp-language]';

export function installNativeLanguage(Turbo, win = window) {
    const doc = win.document;
    const meta = () => doc.querySelector('meta[name="msp-language"]');
    // A Live Component fills its fields by script (the Puzzles filters), so they always look touched: not counted - its
    // filters are in the URL, its typed forms are in a modal or on a marked page
    const keepsPage = () => meta()?.hasAttribute('data-keeps-page')
        || doc.body.querySelector(OPEN_OVER_THE_PAGE) !== null
        || hasTouchedField(doc.body, `${WIDGETS}, ${LIVE_ROOT}`);
    const read = (key) => {
        try {
            return win.localStorage.getItem(key);
        } catch {
            return null;
        }
    };
    const write = (key, value) => {
        try {
            win.localStorage.setItem(key, value);
        } catch {
            // Storage off: the other tabs follow with their next page
        }
    };

    // The menu whose choice was just saved is on its way out. On Android it shares the WebView with the page under it and
    // stays loaded for a moment: reloading itself would open the menu again
    let closing = false;

    const followChoice = () => {
        if (closing) {
            return;
        }

        const chosen = read(LANGUAGE_KEY);
        const rendered = meta()?.getAttribute('content');

        if (!chosen || rendered === undefined || rendered === chosen || doc.visibilityState === 'hidden' || keepsPage()) {
            return;
        }

        Turbo.visit(win.location.href, { action: 'replace' });
    };

    doc.addEventListener('turbo:load', () => {
        closing = false;
        // A copy shown on Back may be older than the choice
        if (restoredFromSnapshot(doc)) {
            followChoice();
            return;
        }

        const rendered = meta()?.getAttribute('content');
        if (rendered) {
            write(LANGUAGE_KEY, rendered);
        }
    });
    // iOS: a tab shown again; Android keeps hidden tabs `visible` and says it itself (bridge component `shown-again`)
    doc.addEventListener('visibilitychange', followChoice);
    doc.addEventListener('msp:shown-again', followChoice);

    doc.addEventListener('click', (event) => {
        if (event.target.closest?.(MENU_BUTTON)) {
            write(KEEP_KEY, keepsPage() ? '1' : '0');
        }
    }, true);
    doc.addEventListener('submit', (event) => {
        const keep = event.target.matches?.(LANGUAGE_FORM) ? event.target.querySelector('input[name="keep"]') : null;
        if (keep) {
            keep.value = read(KEEP_KEY) === '1' ? '1' : '0';
        }
    }, true);
    // Saved: the other tabs know it even when the page under the sheet was kept as it is
    doc.addEventListener('turbo:submit-end', (event) => {
        const chosen = event.detail?.formSubmission?.submitter?.getAttribute('lang');
        if (event.target.matches?.(LANGUAGE_FORM) && event.detail.success && chosen) {
            write(LANGUAGE_KEY, chosen);
            closing = true;
        }
    });
}
