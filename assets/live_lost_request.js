import { say } from './floating_message.js';

// Asks for the same scan again by itself after an error, so it must not hear of a lost one: it could be scanned twice
const LEFT_ALONE = ['MultiscanTray'];
const LEAVING_MS = 10000;

// The element of a component → its request that is on its way
const onTheirWay = new WeakMap();

/** "Try again" of somebody who waits for a part of the page: it answers again, as after a lost request, and nothing is said */
export function askLiveAgain(element) {
    const request = onTheirWay.get(element.closest('[data-controller~="live"]'));
    request?.giveUp();

    return request !== undefined;
}

/**
 * A Live component whose request never came back (weak network, offline) answers again. The library has no path for a fetch
 * that failed: the component stayed busy and ignored every later tap until the page was loaded anew. Here the lost request
 * becomes a 503 answer, so the library does what it does for any refused request: it ends, what the person typed stays and
 * goes along with their next request. Nothing is sent a second time by itself - the lost action may have reached the server.
 *
 * TODO remove once the library does this itself: https://github.com/symfony/ux/issues/1986
 */
export function installLiveLostRequest(doc = document) {
    const netted = new WeakSet();
    const win = doc.defaultView;
    let leftAt = null;

    ['beforeunload', 'pagehide'].forEach((type) => win.addEventListener(type, () => {
        leftAt = win.performance.now();
    }));
    win.addEventListener('pageshow', () => {
        leftAt = null;
    });

    // Leaving cuts off what is on its way, and a page that does not come has its own words (the apps' "no connection")
    const isLeaving = () => (leftAt !== null && win.performance.now() - leftAt < LEAVING_MS)
        || doc.documentElement.getAttribute('aria-busy') === 'true';

    const tell = (component, request) => {
        const polled = component.element.dataset.poll ?? '';
        const byAction = request.actions.some((action) => !polled.includes(action));

        // No action and nothing changed: the page asked by itself (a refresh, a poll)
        if (!component.element.isConnected || isLeaving() || (!byAction && request.updatedModels.length === 0)) {
            return;
        }

        const { lostView, lostAction } = doc.getElementById('toast-container')?.dataset ?? {};
        const text = byAction ? lostAction : lostView;
        const onScreen = [...doc.querySelectorAll('[data-floating-message-text]')].some((shown) => shown.textContent.trim() === text);

        // Somebody types on without a connection: said once, not for every letter
        if (!onScreen) {
            say(text, 'error');
        }
    };

    // On its way down: before the component asks for the first time (`live:connect->live#$render`)
    doc.addEventListener('live:connect', (event) => {
        const component = event.detail?.component;

        if (!component || netted.has(component) || LEFT_ALONE.includes(component.name)) {
            return;
        }

        netted.add(component);

        const { backend } = component;
        const makeRequest = backend.makeRequest.bind(backend);

        backend.makeRequest = (...sent) => {
            const request = makeRequest(...sent);
            let isGivenUp = false;
            const givenUp = new Promise((resolve, reject) => {
                request.giveUp = () => {
                    isGivenUp = true;
                    reject(new Error('Given up'));
                };
            });
            onTheirWay.set(component.element, request);
            const isOver = () => onTheirWay.get(component.element) === request && onTheirWay.delete(component.element);
            request.promise.then(isOver, isOver);

            request.promise = Promise.race([request.promise, givenUp]).catch(() => {
                if (component.backendRequest !== request) {
                    // Given up already, another one is on its way
                    return new Promise(() => {});
                }

                request.isResolved = true;

                // Hooks run in the order they came: this one last, only if no script of the part took care of it
                const last = (response, controls) => {
                    component.off('response:error', last);

                    if (controls.displayError) {
                        controls.displayError = false;

                        if (!isGivenUp) {
                            tell(component, request);
                        }
                    }
                };

                component.on('response:error', last);

                return new Response('', { status: 503 });
            });

            return request;
        };
    }, true);
}
