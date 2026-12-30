/**
 * The website's bar on a phone (templates/phone_bar/, docs/design-system/phone-bar.md) leaves while the keyboard is up: Safari
 * and Chrome lay the keyboard over the page, a bar at its end would float above it. <html> gets `is-typing`, the styles do the
 * rest (_phone-bar.scss).
 *
 * The Android app has no such bar, but its web view becomes lower with the keyboard and the pills at the page's end come up with
 * it: the class is set there too (`with-the-keyboard` in _comparison-entry.scss). The iPhone app says it with a class of its own.
 */
import { KEYBOARD_UP } from './native_keyboard_keep.js';

const TYPED_INTO = 'textarea, [contenteditable=""], [contenteditable="true"], input:not([type="checkbox"], [type="radio"], [type="button"], [type="submit"], [type="reset"], [type="file"], [type="range"], [type="color"], [type="image"])';

/** Focus alone is not enough: with a keyboard of its own, or after its "Done", nothing covers the page */
export function isTyping(field, viewport, layoutHeight, tallest) {
    if (!field?.matches?.(TYPED_INTO)) {
        return false;
    }

    // Zoomed in: the visual viewport is smaller for another reason. Its offset does not count: Safari moves its view up for a
    // field at the page's end, and the bar would stand on the keyboard
    const covered = viewport.scale > 1.01 ? 0 : layoutHeight - viewport.height;

    // Some browsers make the page itself lower instead of covering it
    return Math.max(covered, tallest - layoutHeight) > KEYBOARD_UP;
}

export function installPhoneBar() {
    const viewport = window.visualViewport;
    const androidApp = window.nativePlatform === 'android';

    if (!viewport || (window.isNativeApp === true && !androidApp)) {
        return;
    }

    let tallest = window.innerHeight;

    const update = () => {
        const field = document.activeElement;

        if (!field?.matches?.(TYPED_INTO)) {
            tallest = window.innerHeight;
        }

        document.documentElement.classList.toggle(
            'is-typing',
            (androidApp || document.body.classList.contains('has-phone-bar')) && isTyping(field, viewport, window.innerHeight, tallest),
        );
    };

    viewport.addEventListener('resize', update);
    viewport.addEventListener('scroll', update);
    document.addEventListener('focusin', update);
    // The next field has the focus only after this one lost it
    document.addEventListener('focusout', () => window.setTimeout(update, 60));
    document.addEventListener('turbo:load', update);

    if (androidApp) {
        return;
    }

    const fit = () => window.fitPhoneBar?.();
    window.addEventListener('resize', fit);
    document.fonts?.ready.then(fit);
}
