import { Controller } from '@hotwired/stimulus';
import { giveFocus } from '../give_focus.js';

/**
 * "Who applauded" from a feed post's count on the web (docs/features/home-feed/phase-3-reactions-share.md "Who
 * applauded"): on a desktop (a fine pointer, ≥ 992 px) a small popover under the count with the first 8 rows and
 * "Show all N" (the site modal); everywhere else the link's own target - the site modal, a sheet on phones. The apps
 * never get this controller: their count link opens the native sheet.
 *
 * One popover on the page at a time; it closes on Escape (focus back on the count), an outside click, "Show all" and
 * a Turbo visit. Its content is the same route's `?popover=1` answer (ResultReactionsController) - the server keeps
 * every rule: You first, then the people you follow, newest; private players one unnamed line, blocked ones never.
 */
const DESKTOP = '(min-width: 992px) and (hover: hover) and (pointer: fine)';
let openPopover = null;

export default class extends Controller {
    static values = {
        popoverUrl: String,
    };

    disconnect() {
        if (openPopover?.owner === this.element) {
            closePopover(false);
        }
    }

    async open(event) {
        if (!window.matchMedia?.(DESKTOP).matches || !this.popoverUrlValue) {
            // Phones and tablets: the link's own target (the site modal, a sheet on phones)
            return;
        }

        event.preventDefault();
        event.stopPropagation();

        if (openPopover?.owner === this.element) {
            closePopover(true);

            return;
        }

        closePopover(false);

        const link = this.element;
        const panel = document.createElement('div');
        panel.className = 'rx-popover';
        panel.id = `rx-popover-${Math.random().toString(36).slice(2)}`;
        panel.setAttribute('role', 'dialog');
        panel.setAttribute('aria-label', link.getAttribute('aria-label') ?? '');
        panel.innerHTML = '<div class="rx-popover-loading" aria-hidden="true"><span></span><span></span><span></span></div>';
        document.body.append(panel);
        place(panel, link);

        link.setAttribute('aria-expanded', 'true');
        link.setAttribute('aria-controls', panel.id);
        openPopover = { owner: link, panel };

        try {
            const response = await fetch(this.popoverUrlValue, {
                headers: { Accept: 'text/html', 'Turbo-Frame': 'rx-popover' },
                credentials: 'same-origin',
            });

            if (openPopover?.panel !== panel) {
                return;
            }

            if (!response.ok) {
                throw new Error(`HTTP ${response.status}`);
            }

            // Our own server's markup (the who list template) - never anything a player typed unescaped
            panel.innerHTML = await response.text();
            place(panel, link);
            giveFocus(panel.querySelector('a, button'));
        } catch (error) {
            // The popover cannot load: the site modal instead, as on a phone
            closePopover(false);
            link.removeAttribute('data-controller');
            link.click();
        }
    }
}

function place(panel, link) {
    const rect = link.getBoundingClientRect();
    const width = panel.offsetWidth || 280;
    const left = Math.min(Math.max(8, rect.left + window.scrollX - 12), window.scrollX + document.documentElement.clientWidth - width - 8);
    panel.style.left = `${left}px`;
    panel.style.top = `${rect.bottom + window.scrollY + 6}px`;
}

function closePopover(returnFocus) {
    if (!openPopover) {
        return;
    }

    const { owner, panel } = openPopover;
    openPopover = null;
    panel.remove();
    owner.setAttribute('aria-expanded', 'false');
    owner.removeAttribute('aria-controls');

    if (returnFocus) {
        giveFocus(owner);
    }
}

document.addEventListener('keydown', (event) => {
    if (event.key === 'Escape' && openPopover) {
        closePopover(true);
    }
});

document.addEventListener('click', (event) => {
    if (!openPopover) {
        return;
    }

    // "Show all" opens the site modal - the popover makes way; a click elsewhere closes it
    if (event.target.closest('.rx-popover [data-rx-see-all]') || !event.target.closest('.rx-popover')) {
        closePopover(false);
    }
});

document.addEventListener('turbo:visit', () => closePopover(false));
