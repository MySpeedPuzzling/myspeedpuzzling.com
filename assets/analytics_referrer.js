/**
 * The page the visitor came from, as Google Analytics may know it (analytics_controller.js): another site as it is, a
 * page of ours only as the site - its address may carry a token (a personal competition link, a claim link:
 * .claude/rules/frontend.md "Private addresses"), and the pages that do load no analytics themselves.
 *
 * @param {string} referrer document.referrer
 * @param {string} origin   window.location.origin
 * @returns {string}
 */
export function reportedReferrer(referrer, origin) {
    return referrer === origin || referrer.startsWith(`${origin}/`) ? `${origin}/` : referrer;
}
