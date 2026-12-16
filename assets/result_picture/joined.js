/**
 * What an editor tells the page under it. A photo joined a result in the picture editor: the result page under it (the iOS app keeps it alive in a WebView of its
 * own, behind the full-screen editor) or loaded a moment too early (the editor closed while the photo was on its way) shows
 * itself again. Told through the storage, which every WebView of the app and every tab shares, and in this window, which
 * gets no `storage` event of its own. Both sides know the address the photos are sent to. The month recap's card leaves Home
 * the same way once the month was shared.
 */
const PHOTO = 'msp-result-photo-joined';
const MONTH = 'msp-month-shared';

function tell(key, address) {
    const word = JSON.stringify({ address, at: Date.now() });

    try {
        localStorage.setItem(key, word);
    } catch {
        // Private browsing: this window still hears it
    }

    window.dispatchEvent(new CustomEvent(key, { detail: word }));
}

const lastWord = (key) => {
    try {
        return localStorage.getItem(key);
    } catch {
        return null;
    }
};

/** Runs `show` once it was told after now, at the latest when this page is seen again. Returns what ends the waiting */
function onTold(key, address, show) {
    // Compared by the word, not by the time: a phone's clock may be set back
    const known = lastWord(key);
    let joined = false;

    const look = (event) => {
        const word = event?.detail ?? lastWord(key);

        try {
            joined ||= word !== known && JSON.parse(word)?.address === address;
        } catch {
            // Nothing to read
        }

        // A hidden page waits until it is seen
        if (joined && !document.hidden) {
            stop();
            show();
        }
    };

    const events = [[window, 'storage'], [window, key], [window, 'pageshow'], [document, 'visibilitychange'], [document, 'msp:shown-again']];
    const stop = () => events.forEach(([target, name]) => target.removeEventListener(name, look));
    events.forEach(([target, name]) => target.addEventListener(name, look));

    return stop;
}

export const tellPhotoJoined = (address) => tell(PHOTO, address);
export const onPhotoJoined = (address, show) => onTold(PHOTO, address, show);
export const tellMonthShared = (month) => tell(MONTH, month);
export const onMonthShared = (month, show) => onTold(MONTH, month, show);
