/**
 * The rule of a host's voice on a participant's page that waits for a decision
 * (docs/features/online-competitions/join-link.md "The host's voice: one open rule"). Both answers are built and tested
 * (tests/online-compete-harness.mjs); a yes is the one word below.
 */

/**
 * A host's voice counts as an alarm: it plays through the iPhone's silent mode, as the beeps before GO and the time's-up
 * alarm do (puzzler_away.js AudioSessionHold). While a host talks the person's own music stops, that is the price.
 * false = the voice follows silent mode and mixes with the music (Jan, 2026-12-22).
 */
export const HOST_VOICE_COUNTS_AS_ALARM = false;
