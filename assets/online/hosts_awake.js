/**
 * The hosts' pages (control room, Stage) keep their screen on: a tablet that falls asleep in the middle of a round shows
 * no puzzlers and no messages, and may stop the host's camera. Asked for when the page opens (Chrome grants it then) and
 * with every tap until it is granted (Safari grants it only from one) - wake_lock.js does the rest. Nothing is said
 * where a browser refuses.
 */

import { ScreenWakeLock } from './wake_lock.js';

/** @returns {function(): void} let the screen sleep again (the controller disconnects) */
export function keepHostsAwake({ target = globalThis.document, lock = new ScreenWakeLock({ document: target }) } = {}) {
    const ask = () => {
        if (lock.state !== 'active') {
            lock.request();
        }
    };

    lock.attach();
    ask();
    target.addEventListener('pointerup', ask);
    target.addEventListener('keydown', ask);

    return () => {
        target.removeEventListener('pointerup', ask);
        target.removeEventListener('keydown', ask);
        lock.release();
        lock.detach();
    };
}
