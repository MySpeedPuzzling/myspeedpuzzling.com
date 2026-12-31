/**
 * Asks the service worker to keep the page for a moment without a signal (public/service-worker.js "Puzzle chess offline copy").
 * Every time the page is opened, so that the copy is as new as the page. Nobody waits for it.
 */
export function askForCopy(serviceWorker, locale) {
    if (!serviceWorker?.ready) {
        return;
    }

    serviceWorker.ready.then((registration) => {
        (serviceWorker.controller ?? registration.active)?.postMessage({ type: 'puzzle-chess-copy:prepare', locale });
    }).catch(() => {});
}
