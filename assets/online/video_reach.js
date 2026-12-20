/**
 * When a video page stops saying "Connecting…" and says it cannot reach the video server instead (README §5.12): after
 * UNREACHABLE_AFTER failed joins in a row. A join that cannot get a media path fails after the SDK's own
 * timeout, so two of them with the first wait between are well under a minute. The page keeps
 * trying by itself and offers "Try again"; the first join that connects clears it. Shared by the moderators' console
 * and the host's studio (console_room.js), the watch page (watch_view.js) and the participant's phone
 * (compete_video_runtime.js).
 */

export const UNREACHABLE_AFTER = 2;

/**
 * @param {number} failures  failed joins in a row
 */
export function isUnreachable(failures) {
    return Number.isInteger(failures) && failures >= UNREACHABLE_AFTER;
}
