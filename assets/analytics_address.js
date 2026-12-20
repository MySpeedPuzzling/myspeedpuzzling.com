/**
 * What Google Analytics may know of an address (.claude/rules/frontend.md "Private addresses"). It never reads one by
 * itself: whatever it is told goes through this file, and a parameter that is not listed here is left out - so a new
 * `?code=`, `?token=` or `?return=` can not leak by being forgotten.
 */

/** Where a visitor came from - the only parameters Google Analytics needs to count a campaign, none of them ours */
export const MEASURED_PARAMETERS = [
    // Campaign links: our QR codes and puzzle boxes (PuzzleQrRedirectController…), newsletters, partners
    'utm_source', 'utm_medium', 'utm_campaign', 'utm_term', 'utm_content', 'utm_id',
    // A click on a Google ad, as Google marks it
    'gclid', 'dclid', 'gbraid', 'wbraid', 'gad_source', 'gad_campaignid',
];

/**
 * Site + path + the parameters above. A secret in the path is not covered: such a page has no analytics at all
 * (base.html.twig)
 *
 * @param {string|URL} address
 * @returns {string}
 */
export function reportedAddress(address) {
    const url = new URL(address);
    const measured = new URLSearchParams([...url.searchParams].filter(([name]) => MEASURED_PARAMETERS.includes(name))).toString();

    return `${url.origin}${url.pathname}${measured === '' ? '' : `?${measured}`}`;
}

/**
 * The page the visitor came from: another site without its parameters, a page of ours only as the site - its path may be
 * a personal link.
 *
 * @param {string} referrer document.referrer
 * @param {string} origin   window.location.origin
 * @returns {string}
 */
export function reportedReferrer(referrer, origin) {
    return referrer === origin || referrer.startsWith(`${origin}/`) ? `${origin}/` : referrer.split(/[?#]/)[0];
}

/**
 * Google's script also listens by itself ("enhanced measurement") and puts what it heard into `dataLayer`, with raw
 * addresses that win over the ones we set:
 * - `gtm.historyChange…` - an address change, sent as a page view with the old and the new address. Dropped: the analytics
 *   controller tells the views.
 * - a sent form, a clicked link, a played video - `gtm.elementUrl` and the like. Another site's address goes through
 *   reportedAddress(), one of ours is only the site (a form's or a link's path may be a personal link).
 *
 * Called once Google's script has put its own push() in place, so nothing passes by.
 *
 * @param {Array} dataLayer
 * @param {string} origin window.location.origin
 */
export function keepAddressesOut(dataLayer, origin) {
    const push = dataLayer.push;

    dataLayer.push = (...entries) => {
        const heard = entries.filter((entry) => !String(entry?.event).startsWith('gtm.historyChange'));

        return heard.length === 0 || push.apply(dataLayer, heard.map((entry) => withoutAddresses(entry, origin)));
    };
}

function withoutAddresses(entry, origin) {
    const names = Object.keys(entry ?? {}).filter((name) => /^gtm\..*Url$/.test(name));

    // Everything else - gtag()'s own `arguments` above all - stays the very object it is
    return names.length === 0 ? entry : { ...entry, ...Object.fromEntries(names.map((name) => [name, heardAddress(entry[name], origin)])) };
}

function heardAddress(address, origin) {
    try {
        const url = new URL(address, origin);

        if (url.origin === origin) {
            return `${origin}/`;
        }

        return /^https?:$/.test(url.protocol) ? reportedAddress(url) : url.protocol;
    } catch {
        return '';
    }
}
