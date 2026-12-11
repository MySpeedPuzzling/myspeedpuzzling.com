/**
 * The visitor asked their system for less motion: Android's "Remove animations", iOS "Reduce Motion", the desktop
 * settings - the WebView and the browsers report it as `prefers-reduced-motion: reduce`. The stylesheet's global reset
 * (assets/styles/_reduced-motion.scss) covers CSS; scripts ask here before a smooth scroll or a Web Animation
 * (docs/features/mobile-apps/research/I-native-menu-and-motion.md §3.3, Jan 2026-12-11: the apps follow the system).
 */
export function prefersReducedMotion() {
    return typeof window !== 'undefined'
        && typeof window.matchMedia === 'function'
        && window.matchMedia('(prefers-reduced-motion: reduce)').matches;
}

/** `behavior` for scrollIntoView / scrollTo: a jump instead of a glide when less motion is asked for */
export function scrollBehavior() {
    return prefersReducedMotion() ? 'auto' : 'smooth';
}
