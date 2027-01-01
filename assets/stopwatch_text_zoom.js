/**
 * The digits of a stopwatch are already as large as the width allows. A phone's larger text size (Android's WebView scales every
 * font by the system font scale) pushed them past the card: measure the scale once and size the digits back
 * (--stopwatch-text-zoom, _stopwatch.scss). The iOS app's text size is kept off them by CSS, so it measures 1 there.
 *
 * Every page with `.stopwatch-digits` calls it: the own stopwatch, and somebody else's before its start (stopwatch_waiting_controller.js).
 *
 * @param {HTMLElement} digits the element with the class stopwatch-digits
 */
export function undoTextZoom(digits) {
    const probe = document.createElement('span');
    probe.style.cssText = 'position:absolute;visibility:hidden;font-size:100px;line-height:1;';
    probe.textContent = '0';
    digits.appendChild(probe);
    const zoom = probe.getBoundingClientRect().height / 100;
    probe.remove();

    if (zoom > 1.05) {
        digits.style.setProperty('--stopwatch-text-zoom', zoom.toFixed(3));
    }
}
