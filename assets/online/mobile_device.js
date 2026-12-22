/**
 * A phone, not a touch screen: an iPad or a touch laptop has a coarse pointer too, and a host there switching tabs with
 * the camera off stays on air (host_away.js, console_video.js). The browser's own answer where it has one
 * (`userAgentData.mobile`, Chromium), else the phone's user agent (iPhone, an Android phone - "Mobile" - never an
 * Android tablet or an iPad, which says it is a Mac).
 */
export function isMobileDevice(nav = globalThis.navigator) {
    if (typeof nav?.userAgentData?.mobile === 'boolean') {
        return nav.userAgentData.mobile;
    }

    const agent = String(nav?.userAgent ?? '');

    return /iPhone|iPod/.test(agent) || (/Android/.test(agent) && /Mobile/.test(agent));
}
