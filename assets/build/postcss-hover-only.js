/**
 * Hover styles only where something really hovers (2026-12-11, docs/features/mobile-apps/polish.md "Hover on touch").
 *
 * On a touch screen a tap leaves `:hover` stuck on what was tapped until the next tap elsewhere: an Android tester saw
 * event titles turn red while scrolling the events page and wondered what made those events special. Touch has no
 * hover (Material, Apple HIG): pressed feedback comes from `:active` (`_native-app.scss`). So every rule whose selector
 * names `:hover` - Bootstrap's, the theme's and ours - is moved into `@media (hover: hover)`, where the primary input
 * hovers (a mouse or trackpad); a selector list is split, so `a:hover, a:focus` keeps its `:focus` half outside.
 * Desktop CSS is unchanged; phones and tablets (web and apps) lose only the stuck hover.
 *
 * Left as written: a selector whose only `:hover` sits in `:not(…)` (it matches on touch all the time), rules already
 * inside a `(hover: …)` / `(any-hover: …)` query (they chose on purpose) and rules in `@keyframes`. A rule that must keep hover on touch opts out with `--hover-on-touch: 1;` among its declarations (the
 * declaration is removed) - only for something that has no other way to open on touch.
 */
const HOVER = /:hover\b/;
const OPT_OUT = '--hover-on-touch';

// `:not(:hover)` matches on touch all the time (nothing hovers there): such a selector stays as written
const hovers = (selector) => HOVER.test(selector.replace(/:not\([^()]*\)/g, ''));

function insideHoverQuery(node) {
    for (let parent = node.parent; parent; parent = parent.parent) {
        if (parent.type === 'atrule' && /keyframes$/i.test(parent.name)) {
            return true;
        }

        if (parent.type === 'atrule' && parent.name === 'media' && /\((any-)?hover\s*:/.test(parent.params)) {
            return true;
        }
    }

    return false;
}

function optedOut(rule) {
    let found = false;

    rule.each((child) => {
        if (child.type === 'decl' && child.prop === OPT_OUT) {
            found = true;
            child.remove();
        }
    });

    return found;
}

const plugin = () => ({
    postcssPlugin: 'hover-only-where-hover',
    OnceExit(root, { AtRule }) {
        const rules = [];

        root.walkRules((rule) => {
            if (rule.selectors.some(hovers)) {
                rules.push(rule);
            }
        });

        for (const rule of rules) {
            if (insideHoverQuery(rule) || optedOut(rule)) {
                continue;
            }

            const hovering = rule.selectors.filter(hovers);
            const others = rule.selectors.filter((selector) => !hovers(selector));
            const media = new AtRule({ name: 'media', params: '(hover: hover)' });

            if (others.length > 0) {
                // The rest of the list stays where it was; the hover half follows it at once (same cascade order)
                rule.after(media);
                media.append(rule.clone({ selectors: hovering }));
                rule.selectors = others;
            } else {
                rule.replaceWith(media);
                media.append(rule);
            }
        }
    },
});

plugin.postcss = true;

module.exports = plugin;
