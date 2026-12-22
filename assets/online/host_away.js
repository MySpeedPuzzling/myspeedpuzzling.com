/**
 * A host on air whose phone hides the page (docs/features/online-competitions/venue-parts.md §3 "As built: the host
 * stays on air", the iOS background research of 2026-12-22): iOS mutes the camera of a hidden page (the others get black
 * frames) but Safari keeps capturing and sending the microphone; Android releases the camera. So:
 *
 * - **away** only when the page is hidden **and** the platform stopped the camera (HostPublisher
 *   cameraStoppedByPlatform(): the track muted or ended) - at hiding time, or when the track mutes a moment later
 *   (Android: ~25 frames); on a phone (`isPhone()`: mobile_device.js - never an iPad or a touch laptop) also a host whose camera is off (nothing else
 *   tells). A computer behind another tab keeps its camera: it stays on air, as in Meet;
 * - away = the microphone **stopped** (pause(): nothing of the pocket is heard, the phone may let the page sleep) and
 *   `onAway()` - the page sends its beat at once (keepalive), so the stage falls back now (another host, or "We'll be
 *   right back") instead of a black tile with a live voice;
 * - back within AUTO_BACK_MS: by itself - after RECHECK_MS the camera is taken again if the platform still holds it,
 *   the microphone anew, muted as it was (`onBack()`); later (iOS asks again for a camera idle over a minute, and no
 *   tap is there to answer) or refused: `onNeedsTap()` - the page's one "Go back on air" button calls tap().
 *
 * Away is not left: the host stays the stage's host, nothing is forgotten (stage_memory.js keeps its memory).
 * No DOM, no real clock: `isHidden()`, `now()` and the timers come in (tests/online-on-air-guard-harness.mjs).
 */

// Back by itself only before the iPhone asks again for a capture idle over a minute (WebKit
// UserMediaPermissionRequestManagerProxy: > 1 min) - with RECHECK_MS after it, still under that minute
export const AUTO_BACK_MS = 50_000;
// iOS gives the camera back by itself on return, mostly at once; still muted after this = taken again
export const RECHECK_MS = 2_000;

export class HostAway {
    constructor({ publisher, isOnAir, isHidden, isPhone = () => false, now = () => Date.now(), setTimer = (fn, ms) => setTimeout(fn, ms), clearTimer = (id) => clearTimeout(id), onAway = () => {}, onBack = () => {}, onNeedsTap = () => {} }) {
        this.publisher = publisher;
        this.isOnAir = isOnAir;
        this.isHidden = isHidden;
        this.isPhone = isPhone;
        this.now = now;
        this.setTimer = setTimer;
        this.clearTimer = clearTimer;
        this.onAway = onAway;
        this.onBack = onBack;
        this.onNeedsTap = onNeedsTap;
        this.awaySinceMs = null;
        this.needsTap = false;
        this.error = null;
        this.timer = null;
    }

    get away() {
        return this.awaySinceMs !== null;
    }

    /**
     * visibilitychange (and a track's mute / end while hidden): away, if the platform took the camera - or, on a phone,
     * when the host has no camera on (nothing then tells the page; a phone in a pocket must not keep a live microphone).
     * Everything in this very task: the page may never run again before the person is back
     */
    check() {
        if (this.away || !this.isHidden() || !this.isOnAir()) {
            return false;
        }

        if (!this.publisher.cameraStoppedByPlatform() && !(this.isPhone() && !this.publisher.cameraIsOn())) {
            return false;
        }

        this.awaySinceMs = this.now();
        this.needsTap = false;
        this.error = null;
        this.publisher.pause();
        this.onAway();

        return true;
    }

    /** The page is shown again */
    shown() {
        if (!this.away || this.needsTap) {
            return;
        }

        if (this.now() - this.awaySinceMs > AUTO_BACK_MS) {
            this.askForTap(null);

            return;
        }

        this.clearTimer(this.timer);
        this.timer = this.setTimer(() => {
            this.timer = null;

            if (!this.isHidden()) {
                this.resume();
            }
        }, RECHECK_MS);
    }

    /** The page's "Go back on air" after a long while away or a refusal - inside the tap */
    tap() {
        return this.resume();
    }

    async resume() {
        this.clearTimer(this.timer);
        this.timer = null;
        const result = await this.publisher.resume({ freshCamera: this.publisher.cameraStoppedByPlatform() });

        if (!result.ok) {
            this.askForTap(result.error ?? 'camera_failed');

            return false;
        }

        this.awaySinceMs = null;
        this.needsTap = false;
        this.error = null;
        this.onBack();

        return true;
    }

    askForTap(error) {
        this.needsTap = true;
        this.error = error;
        this.onNeedsTap(error);
    }

    /** The host left, the page goes: nothing comes back by itself */
    stop() {
        this.clearTimer(this.timer);
        this.timer = null;
        this.awaySinceMs = null;
        this.needsTap = false;
    }
}
