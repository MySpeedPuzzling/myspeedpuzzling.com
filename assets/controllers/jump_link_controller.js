import { Controller } from '@hotwired/stimulus';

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

        // `behavior: 'instant'` is not known to every browser this site supports - an invalid value throws
        const root = document.documentElement;
        const before = root.style.scrollBehavior;
        root.style.scrollBehavior = 'auto';
        target.scrollIntoView({ block: 'start' });
        root.style.scrollBehavior = before;
        // As the browser's own jump does: a field takes the focus (a list of mistakes), anything else ignores this
        target.focus({ preventScroll: true });

        // The address keeps pointing at it (reload, share), without a history entry Turbo would not know
        if (window.location.hash !== `#${id}`) {
            window.history.replaceState(window.history.state, '', `#${id}`);
        }
    }
}
