import { Controller } from '@hotwired/stimulus';
import { session } from '@hotwired/turbo';

/* stimulusFetch: 'lazy' */

/**
 * A link within the same page (the puzzle page's "solved in relax mode" link and "Jump to me", the mistakes and the bot
 * check of the registration without an account): jumps there at once. The link also carries `data-turbo="false"` - Turbo
 * visits a link to the same page like any other, and a form would lose what was typed. The site scrolls smoothly
 * (Bootstrap's `scroll-behavior: smooth` on :root), which past a long leaderboard is a glide of 10,000 px and more over a
 * second and a half - on a phone a touch or the browser's toolbars folding away stop it half way, and the link then needed
 * a second tap (user feedback 2026-12-06). The target's own `scroll-margin-top` still applies, so it lands below the site
 * header and the compact bar.
 */
export default class extends Controller {
    // The id of a place that is always there, for a target that may not be (nothing of the player's own in this tab)
    static values = { fallback: String };

    /**
     * The calm one, for a page of texts: the browser's own jump. It glides, the keyboard goes on from the place, a folded
     * part opens itself (`hashchange`). In place of the history entry, so Back leaves the page. On the link or on what holds
     * the links. Web only (`is_web()`): in the apps such a tap is the shell's (docs/features/mobile-apps/native-chrome.md).
     * `data-jump-link-instant-param="true"` = the same without the glide, where parts load as they come into view: they
     * grow while it passes them, and it would end beside its place.
     */
    glide(event) {
        const link = event.target.closest('a[href^="#"]');
        const id = decodeURIComponent((link?.getAttribute('href') ?? '').slice(1));
        const target = id === '' ? null : document.getElementById(id);

        if (event.metaKey || event.ctrlKey || event.shiftKey || event.altKey || target === null) {
            return;
        }

        event.preventDefault();
        window.location.replace(`#${encodeURIComponent(id)}`);
        // The entry stays the one Turbo knows, with the place it was scrolled to
        session.history.replace(new URL(window.location.href), session.history.restorationIdentifier);

        if (event.params?.instant) {
            this.atOnce(target);
        }
    }

    jump(event) {
        let id = decodeURIComponent((this.element.getAttribute('href') ?? '').replace(/^#/, ''));
        let target = id === '' ? null : document.getElementById(id);

        if (target === null && this.fallbackValue !== '') {
            id = this.fallbackValue;
            target = document.getElementById(id);
        }

        // No target (yet): the browser's own jump
        if (target === null) {
            return;
        }

        event.preventDefault();
        this.atOnce(target);
        // As the browser's own jump does: a field takes the focus (a list of mistakes), anything else ignores this
        target.focus({ preventScroll: true });

        // The address keeps pointing at it (reload, share), without a history entry Turbo would not know
        if (window.location.hash !== `#${id}`) {
            window.history.replaceState(window.history.state, '', `#${id}`);
        }
    }

    atOnce(target) {
        // `behavior: 'instant'` is not known to every browser this site supports - an invalid value throws
        const root = document.documentElement;
        const before = root.style.scrollBehavior;
        root.style.scrollBehavior = 'auto';
        target.scrollIntoView({ block: 'start' });
        root.style.scrollBehavior = before;
    }
}
