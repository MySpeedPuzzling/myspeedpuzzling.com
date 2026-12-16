/**
 * A photo joined a result in the picture editor: the result page under it (the iOS app keeps it alive in a WebView of its
 * own, behind the full-screen editor) or loaded a moment too early (the editor closed while the photo was on its way) shows
 * itself again. Told through the storage, which every WebView of the app and every tab shares, and in this window, which
 * gets no `storage` event of its own. Both sides know the address the photos are sent to.
 */
const KEY = 'msp-result-photo-joined';

export function tellPhotoJoined(address) {
    const word = JSON.stringify({ address, at: Date.now() });

    try {
        localStorage.setItem(KEY, word);
    } catch {
        // Private browsing: this window still hears it
    }

    window.dispatchEvent(new CustomEvent(KEY, { detail: word }));
}

/** Runs `show` once a photo joined after now, at the latest when this page is seen again. Returns what ends the waiting */
export function onPhotoJoined(address, show) {
    const since = Date.now();
    let joined = false;

    const look = (event) => {
        try {
            const word = JSON.parse(event?.detail ?? localStorage.getItem(KEY) ?? 'null');
            joined ||= word?.address === address && word.at > since;
        } catch {
            // Nothing to read
        }

        // A hidden page waits: a visit now would close the app's window over it
        if (joined && !document.hidden) {
            stop();
            show();
        }
    };

    const events = [[window, 'storage'], [window, KEY], [window, 'pageshow'], [document, 'visibilitychange'], [document, 'msp:shown-again']];
    const stop = () => events.forEach(([target, name]) => target.removeEventListener(name, look));
    events.forEach(([target, name]) => target.addEventListener(name, look));

    return stop;
}
