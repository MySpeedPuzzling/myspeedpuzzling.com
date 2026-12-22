/**
 * The hosts' stage page: the words of its big Start button and the line under it (online_stage_controller.js
 * renderBar()). Pure - venue-parts.md §3 "As built: two hosts".
 *
 * - "Go back on air" after a reload or a long while away (`back` = what comes back, stage_memory.js comeBack()).
 * - Nobody on the stage: "Start camera and microphone" - and this host goes on the stage.
 * - One other host on it: "Join as co-host" + the line "you join them there, side by side" (the two-host layout).
 * - Two or more on it: "Join the hosts" - a third one is welcome, the stage shows the speaker layout then.
 */

/** How many other hosts are on the stage while this one is not - 0 once this one is on it (from here or another tab) */
export function othersOnAir(state) {
    if (state?.me?.onAir === true) {
        return 0;
    }

    return Math.max(0, Number.isInteger(state?.hostsOnAir) ? state.hostsOnAir : 0);
}

export function startWord({ back = null, others = 0 } = {}) {
    if (back !== null) {
        return 'back_on_air';
    }

    if (others >= 2) {
        return 'join_hosts';
    }

    return others === 1 ? 'join_co_host' : 'start';
}

/**
 * The line under it: what comes back before "Go back on air", what the others see with the camera off, the co-host's
 * line before joining a single host - null = no line
 */
export function startLine({ back = null, tapBack = false, started = false, away = false, cameraOff = false, leftStage = false, others = 0 } = {}) {
    if (back !== null && (!started || tapBack)) {
        return !back.known || back.muted ? 'back_on_air_muted' : 'back_on_air_as_it_was';
    }

    if (started && cameraOff && !away) {
        return 'camera_is_off';
    }

    return !started && back === null && others === 1 && !leftStage ? 'co_host_line' : null;
}
