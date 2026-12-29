/**
 * The apps keep a picture of the page they leave and show it on the way back until the page itself is there. So a question
 * that was answered with "Discard" is gone from the screen before they leave, else it would stand in that picture.
 *
 * @param {Element|null|undefined} question the window of the question, already told to close
 * @param {function(): void} leave
 */
export function onceGone(question, leave) {
    if (window.isNativeApp && question?.isConnected) {
        question.addEventListener('hidden.bs.modal', () => requestAnimationFrame(() => requestAnimationFrame(leave)), { once: true });
    } else {
        leave();
    }
}
