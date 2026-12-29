/**
 * The hosts' stage page: the word of its one "Go live" button and the line under it (online_stage_controller.js
 * renderBar()). Pure - venue-parts.md §3 "As built: one live sign", "As built: two hosts".
 *
 * - "Go live again" after a reload or a long while away (`back` = what comes back, stage_memory.js comeBack()).
 * - Else "Go live", also beside other hosts: one other host on the stage gets the line "you join them there, side by side"
 *   (the two-host layout).
 */

/** How many other hosts are on the stage while this one is not - 0 once this one is on it (from here or another tab) */
export function othersOnAir(state) {
    if (state?.me?.onAir === true) {
        return 0;
    }

    return Math.max(0, Number.isInteger(state?.hostsOnAir) ? state.hostsOnAir : 0);
}

export function startWord({ back = null } = {}) {
    return back === null ? 'start' : 'back_on_air';
}

/**
 * The line under it: what comes back before "Go live again", what the others see with the camera off, that the camera
 * stays off (chosen last time in this browser), the line before joining a single host, that the live ended by "Stop live"
 * - null = no line
 */
export function startLine({ back = null, tapBack = false, started = false, away = false, cameraOff = false, withoutCamera = false, leftStage = false, others = 0 } = {}) {
    if (back !== null && (!started || tapBack)) {
        return !back.known || back.muted ? 'back_on_air_muted' : 'back_on_air_as_it_was';
    }

    if (started) {
        return cameraOff && !away ? 'camera_is_off' : null;
    }

    if (withoutCamera) {
        return 'camera_stays_off';
    }

    if (leftStage) {
        return 'left_stage';
    }

    return others === 1 ? 'co_host_line' : null;
}
