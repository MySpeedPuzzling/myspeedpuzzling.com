import { getComponent } from '@symfony/ux-live-component';

const TRIES = 40;
const PAUSE_MS = 250;

/**
 * The Live Component of an element, once there is one; null when the element left the page first. The library's
 * getComponent() gives up after 55 ms with an error nobody caught (the apps' error beacon, 2026-12: "Component not found",
 * mostly the activity feed on older iPhone apps) - a page swapped at once, or a phone that was slower than that: there the
 * feed never refreshed by itself.
 */
export async function componentOf(element, find = getComponent, pause = (ms) => new Promise((resolve) => setTimeout(resolve, ms))) {
    for (let tried = 0; tried < TRIES && element.isConnected; tried++) {
        try {
            return await find(element);
        } catch {
            await pause(PAUSE_MS);
        }
    }

    return null;
}
