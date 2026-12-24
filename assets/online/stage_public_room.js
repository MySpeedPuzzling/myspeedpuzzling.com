/**
 * The public stage meeting `stage:{event}:{day}` beside the hall (venue-parts.md §3 "As built: A0" and the spike
 * "two RealtimeKit meetings on one page"): who is on the Stage publishes into it too, so spectators can watch without
 * ever being in the hall. Empty on purpose - the Spectators' builder (S) fills it; until then nobody joins the
 * second meeting and the call sites below change nothing.
 *
 * The two call sites, made once a page is in the hall:
 * - the hosts' stage page (online_stage_controller.js `joined()`): `role: 'host'`
 * - a compete page (compete_video_runtime.js `hallJoined()`): `role: 'guest'` - only a guest standing on the stage
 *   will publish; everybody else never joins it
 *
 * joinPublicRoom({role, hall}) → null (nothing joined) | {leave(): void}. It never throws: a public room that cannot be
 * reached never touches the hall. The spike's findings for S: send the stage a 720p copy of the camera (track_copies.js)
 * - the host's CPU doubled at 1080p twice -, leave and join each meeting alone, and watch the layer flipping of §3.
 *
 * @param {{role: 'host'|'guest', hall: object}} options  hall = the page's hall session (live_session.js)
 * @returns {null|{leave: function(): void}}
 */
export function joinPublicRoom(options) {
    void options;

    return null;
}
