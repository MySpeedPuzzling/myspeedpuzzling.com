// Back to the add form finds what was typed. The page of the form is never kept (no-cache, no-store): Back loads it
// again, with a fresh form - a bell, a message or a link tapped in the middle of a result lost everything. So the filled
// form, the very same elements, is set aside in the page's memory while another page is shown, and takes the place of
// the fresh one when Back brings the same page (.claude/rules/features/add-form.md "Back keeps what was typed").
//
// The form's block says so itself: `data-form-set-aside="<mark>"` - the mark is the server's, of the player, membership,
// language and release it was made for. A block without it is never touched.
//
// Any doubt = the fresh form, as before. The form goes back only on a restore visit, to the same history entry and
// address, with the same mark, within two hours; the swap is the last step, and a controller that fails on the way takes
// the fresh form back. At most one form is kept, and it goes for good when the form was sent (only a save that failed or
// was refused makes it possible again), when the add form is opened fresh, on a sign-out and in another language.
//
// Controllers disconnect when their form is set aside and connect again (the same instance) when it is back. One that
// clears up in disconnect() asks onlySetAside() first.

const BLOCK = '[data-form-set-aside]';
const MARK = 'data-form-set-aside';
// Rendered as the answer to a save (a refused one): what it holds is the player's, although no field was touched since
const REFUSED = 'data-form-refused';
const OWN_DAY = '[data-starts-today]';
const SIGNED_OUT = /(?:^|; )msp_signed_out=(\d+)/;

export const KEPT_FOR_MS = 2 * 60 * 60 * 1000;

let kept = null;

/**
 * For a controller's disconnect(): true when its element is only set aside - what it holds must stay. `release` runs if
 * the form never comes back.
 */
export function onlySetAside(element, release = null) {
    if (kept === null || !kept.block.contains(element)) {
        return false;
    }

    if (release !== null) {
        kept.releases.push(release);
    }

    return true;
}

function drop() {
    const gone = kept;
    kept = null;

    if (gone === null) {
        return;
    }

    gone.forget();

    for (const release of gone.releases) {
        try {
            release();
        } catch {
            // The next one still lets go
        }
    }
}

const FIELDS = 'input[name], textarea[name], select[name]';

/** What the form would send, and the photos of its row (they travel in no field until Save) */
export function valuesOf(block, fields = block.querySelectorAll(FIELDS)) {
    const values = [...fields].filter((field) => field.matches(FIELDS))
        // The day a new result starts with may still move to the player's own today - nobody chose it
        .filter((field) => !(field.matches(OWN_DAY) && field.value === field.dataset.startsToday))
        .map((field) => {
            if (field.type === 'file') {
                return [field.name, [...field.files].map((file) => [file.name, file.size])];
            }
            if (field.type === 'checkbox' || field.type === 'radio') {
                return [field.name, field.value, field.checked];
            }
            if (field.tagName === 'SELECT') {
                return [field.name, [...field.selectedOptions].map((option) => option.value)];
            }

            return [field.name, field.value];
        });

    return JSON.stringify([values, block.querySelectorAll('[data-result-photos-target~="tile"]').length]);
}

/** Save was tapped and is not through: waiting for photos, sending, or about to try once more by itself */
function isBusy(block) {
    return block.querySelector('[data-submit-prevention-is-submitting-value="true"]') !== null;
}

/** A window or menu left open goes shut: Bootstrap's instance went with the page, nothing could close it any more */
function closeWhatIsOpen(block) {
    for (const open of block.querySelectorAll('.modal.show')) {
        open.classList.remove('show');
        open.style.display = 'none';
        open.setAttribute('aria-hidden', 'true');
        open.removeAttribute('aria-modal');
        open.removeAttribute('role');
    }
    for (const menu of block.querySelectorAll('.dropdown-menu.show')) {
        menu.classList.remove('show');
    }
}

const named = (block, name) => [...block.querySelectorAll('input[name]')].find((field) => field.name === name);

/** What only the fresh page knows: the tokens, and the day of a form nobody gave a day yet */
function takeOver(block, fresh) {
    for (const field of fresh.querySelectorAll('input[name$="[_token]"]')) {
        named(block, field.name).value = field.value;
    }
    for (const element of fresh.querySelectorAll('*')) {
        for (const { name, value } of [...element.attributes].filter((attribute) => /^data-.+-token-value$/.test(attribute.name))) {
            block.querySelector(`[${name}]`)?.setAttribute(name, value);
        }
    }
    for (const field of block.querySelectorAll(OWN_DAY)) {
        const today = named(fresh, field.name);

        if (today?.dataset.startsToday && field.value === field.dataset.startsToday) {
            field.value = today.value;
            field.dataset.startsToday = today.dataset.startsToday;
        }
    }
}

export function installFormSetAside({ history, navigator }, application, win = window) {
    const { document: doc } = win;
    // Before the first touch of a form: what it held (a form that came filled in is not one that was filled in)
    const untouched = new WeakMap();
    const changed = new WeakSet();
    const sent = new WeakSet();
    // The page on the screen, as it was when it came: by the time the next one is drawn, Turbo's history has moved on and
    // the head is the next page's already
    let here = null;

    const viewer = () => doc.querySelector('meta[name="msp-native-auth"]')?.getAttribute('data-msp-viewer') ?? null;
    const signedOut = () => SIGNED_OUT.exec(doc.cookie)?.[1] ?? null;
    const addressOf = (location) => location.pathname + location.search;

    const noteUntouched = ({ target }) => {
        try {
            const block = target?.closest?.(BLOCK);

            if (block && !untouched.has(block)) {
                untouched.set(block, valuesOf(block));
            }
        } catch {
            // Counts as never touched: today's way
        }
    };
    for (const type of ['pointerdown', 'keydown', 'focusin', 'dragenter']) {
        doc.addEventListener(type, noteUntouched, { capture: true, passive: true });
    }

    doc.addEventListener('turbo:submit-start', ({ target }) => {
        const block = target.closest?.(BLOCK);
        if (block) {
            sent.add(block);
        }
    });
    doc.addEventListener('turbo:submit-end', ({ target, detail }) => {
        const block = target.closest?.(BLOCK);
        // Only a clear no: a save without an answer (the page was left meanwhile) may be saved
        if (block && detail?.success === false) {
            sent.delete(block);
        }
    });

    const noteHere = () => {
        here = {
            entry: history.restorationIdentifier,
            address: addressOf(doc.location),
            viewer: viewer(),
            language: doc.documentElement.lang,
            signedOut: signedOut(),
        };
    };
    noteHere();
    doc.addEventListener('turbo:load', noteHere);

    const wasFilledIn = (block) => changed.has(block) || block.hasAttribute(REFUSED)
        || (untouched.has(block) && untouched.get(block) !== valuesOf(block));

    const setAside = (block) => {
        if (here === null || sent.has(block) || isBusy(block) || !wasFilledIn(block)) {
            return;
        }

        drop();
        const timer = win.setTimeout(drop, KEPT_FOR_MS);
        kept = {
            ...here,
            block,
            until: Date.now() + KEPT_FOR_MS,
            releases: [],
            forget: () => win.clearTimeout(timer),
        };
    };

    const belongsTo = (fresh) => {
        const visit = navigator.currentVisit;

        return visit?.action === 'restore'
            && visit.restorationIdentifier === kept.entry
            && addressOf(visit.location) === kept.address
            && fresh.getAttribute(MARK) === kept.block.getAttribute(MARK)
            && signedOut() === kept.signedOut
            && Date.now() < kept.until
            && !kept.block.isConnected;
    };

    let stopListening = null;

    /** The set-aside form in the place of the fresh one; returns what looks at it once its controllers are connected */
    const putBack = (fresh) => {
        const { block } = kept;

        if (!belongsTo(fresh)) {
            drop();

            return null;
        }

        try {
            closeWhatIsOpen(block);
            takeOver(block, fresh);
        } catch {
            drop();

            return null;
        }

        const { handleError } = application;
        let failed = false;
        application.handleError = function (error, message, detail) {
            failed ||= block.contains(detail?.element ?? null);

            return handleError.call(application, error, message, detail);
        };
        stopListening = () => {
            application.handleError = handleError;
            stopListening = null;
        };

        fresh.replaceWith(block);

        return () => {
            stopListening?.();

            if (failed || !block.isConnected) {
                block.replaceWith(fresh);
                drop();

                return;
            }

            kept.forget();
            kept = null;
            changed.add(block);
        };
    };

    let check = null;

    doc.addEventListener('turbo:before-render', (event) => {
        const { render } = event.detail;

        if (typeof render !== 'function') {
            return;
        }

        // As late as it gets: until the new page takes its place, the page left stands complete
        event.detail.render = (current, next) => {
            try {
                // A page whose render never came to its end
                stopListening?.();
                check = null;

                const leaving = current.querySelector(BLOCK);
                const coming = next.querySelector(BLOCK);

                if (leaving !== null) {
                    setAside(leaving);
                }
                if (coming !== null && kept !== null) {
                    check = putBack(coming);
                }
            } catch {
                drop();
            }

            return render(current, next);
        };
    });

    doc.addEventListener('turbo:render', () => {
        // Stimulus has connected the form's controllers by now, nothing was drawn yet
        const look = check;
        check = null;
        look?.();

        if (kept === null) {
            return;
        }

        // Another account or another language on the way: the form of the one before never comes back
        if (kept.viewer !== viewer() || kept.language !== doc.documentElement.lang || kept.signedOut !== signedOut()) {
            drop();
        } else if (!kept.block.isConnected) {
            // The page it stood in may go
            kept.block.remove();
        }
    });
}
