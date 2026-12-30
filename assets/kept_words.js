// Short words somebody is writing - a comment on a result or a feature request, a chat message, feedback - are kept on this phone or
// computer until they are sent: Back, a pull down that loads the page again, or a look at somebody's profile no longer
// loses them. controllers/kept_words_controller.js keeps and puts back, this file is the drawer.
//
// One entry per player and place, in localStorage only (the server never sees it). Gone when the words were sent, after a
// day, with the sign-out, and as soon as another account is seen here: a place of a player reads that player's entry only.
//
// The add form has its own way (form_set_aside.js): many fields and photos, so its very elements wait in memory.

const PREFIX = 'msp-words:';
const SIGNED_OUT = /(?:^|; )msp_signed_out=(\d+)/;

export const KEPT_FOR_MS = 24 * 60 * 60 * 1000;

const keyOf = (player, place) => `${PREFIX}${player}:${place}`;

/** The mark the last sign-out left on the web (SignedOutMarkSubscriber): another one than when it was written = signed out since */
const signOutMark = () => SIGNED_OUT.exec(document.cookie)?.[1] ?? '';

function read(key) {
    let entry = null;

    try {
        entry = JSON.parse(window.localStorage.getItem(key));
    } catch {
        return null;
    }

    return typeof entry?.text === 'string'
        && entry.signOut === signOutMark()
        && Date.now() - entry.at < KEPT_FOR_MS
        && entry.at <= Date.now()
        ? entry
        : null;
}

/** `also`: fields that belong to the words, name → value ("this answers that comment") */
export function keepWords(player, place, text, also = {}) {
    if (text.trim() === '') {
        forgetWords(player, place);

        return;
    }

    try {
        window.localStorage.setItem(keyOf(player, place), JSON.stringify({ text, also, at: Date.now(), signOut: signOutMark() }));
    } catch {
        // No storage (a private window, a full one): as before, the words live on the page only
    }
}

export function keptWords(player, place) {
    return read(keyOf(player, place));
}

export function forgetWords(player, place) {
    try {
        window.localStorage.removeItem(keyOf(player, place));
    } catch {
        // Nothing was kept there either
    }
}

/** Throws away what may stay no longer. `player`: who is signed in here - '' nobody, null when the page does not say */
export function clearOldWords(player = null) {
    try {
        Object.keys(window.localStorage)
            .filter((key) => key.startsWith(PREFIX))
            .filter((key) => read(key) === null || (player !== null && !(player !== '' && key.startsWith(`${PREFIX}${player}:`))))
            .forEach((key) => window.localStorage.removeItem(key));
    } catch {
        // No storage, nothing kept
    }
}

export function installKeptWords() {
    document.addEventListener('turbo:load', () => {
        // The apps' pages say who is signed in, `<player>:member`; the web's do not, there the sign-out's mark tells
        const viewer = document.querySelector('meta[name="msp-native-auth"]')?.getAttribute('data-msp-viewer');

        clearOldWords(viewer?.split(':')[0] ?? null);
    });
}
