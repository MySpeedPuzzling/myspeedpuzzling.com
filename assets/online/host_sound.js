/**
 * The two rules of a host's voice on a participant's page that wait for a decision
 * (docs/features/online-competitions/join-link.md "The host's voice: two open rules"). Both answers are built and tested
 * (tests/online-compete-harness.mjs, tests/online-host-voices-harness.mjs); a yes is the one word below.
 */

/**
 * A host's voice counts as an alarm: it plays through the iPhone's silent mode, as the beeps before GO and the time's-up
 * alarm do (puzzler_away.js AudioSessionHold). While a host talks the person's own music stops, that is the price.
 * false = the voice follows silent mode and mixes with the music (Jan, 2026-12-22).
 */
export const HOST_VOICE_COUNTS_AS_ALARM = false;

/**
 * The hosts standing on the Stage are heard by everybody who puzzles; "Hear the stage" then decides about the guests only
 * (lounge_talk_panel.js). Every page that puzzles then reads the stage, and a simple timer's page joins the video hall
 * while the stage is on air (a connection each).
 * false = while puzzling the whole stage waits for "Hear the stage", off by default.
 */
export const STAGE_HOSTS_ALWAYS_HEARD = false;
