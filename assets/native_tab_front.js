// Which tab of the Android app is in front - for the barcode scanner's camera (docs/features/barcode-scanner/README.md
// §5.12). The Android shell keeps one WebView per tab and only hides the tab's container: every tab's page stays
// `visible` to itself, a tab switch fires no `visibilitychange`, so a scanner left open in a tab the player switched away
// from kept the camera running (Asma's multiscan sessions of 4-26 minutes, 2026-12-18). The shell tells only the tab
// it shows (`msp:shown-again`, ShownAgain.kt - on a tab selected and on the app back in front), never the one it hides.
// So the page shown says it to the other tabs' pages (same origin, one browser profile: BroadcastChannel reaches every
// WebView of the app), and a page that hears another page was shown knows it is behind. Shells without `shown-again`
// (iOS reports hidden tabs as hidden itself, the web has one page per tab) never send the word: nothing changes there.

export const SHOWN_AGAIN_EVENT = 'msp:shown-again';
// Dispatched on the document of a page whose tab another tab's page just replaced in front
export const TAB_LEFT_EVENT = 'msp:tab-left';
export const CHANNEL_NAME = 'msp-tab-front';

const installed = new WeakMap();

/**
 * Starts listening (once per document). Returns `{ behind() }`: true while another tab's page was shown after this
 * page's own last "shown again" - the page is not what the player sees, whatever `document.visibilityState` says.
 */
export function installNativeTabFront(doc = globalThis.document, Channel = globalThis.BroadcastChannel) {
    if (installed.has(doc)) {
        return installed.get(doc);
    }

    let behind = false;
    const id = `${Date.now().toString(36)}-${Math.random().toString(36).slice(2)}`;
    const channel = typeof Channel === 'function' ? new Channel(CHANNEL_NAME) : null;

    doc.addEventListener(SHOWN_AGAIN_EVENT, () => {
        behind = false;
        channel?.postMessage({ shown: id });
    });

    // A touch proves the page is in front - a "shown again" the shell could not deliver (its tab not ready yet) never
    // keeps a page behind: the player's own tap on the scanner always gets the camera
    doc.addEventListener('pointerdown', () => {
        behind = false;
    }, { capture: true, passive: true });

    if (channel) {
        channel.onmessage = (event) => {
            const shown = event?.data?.shown;
            if (typeof shown !== 'string' || shown === id || behind) {
                return;
            }
            behind = true;
            doc.dispatchEvent(new (doc.defaultView?.Event ?? Event)(TAB_LEFT_EVENT));
        };
    }

    const state = { behind: () => behind };
    installed.set(doc, state);

    return state;
}
