/**
 * The page keeps room under its end for the fixed call bar (`.online-stage-bar`, online_rounds.scss): the bar's real
 * height from the bottom of the screen - its own padding over the home indicator, the iOS bar floating above it, a
 * weak-connection hint on two lines - goes into `--online-stage-bar-room` on `<html>`, and the body's bottom padding
 * reads it. So the last thing of the stage or the control room (the camera preview under "Everybody sees what you
 * share…" at 390 px) always scrolls above the bar. Measured whenever the bar changes size or the window does.
 *
 * Returns the function that lets go of the bar (the controller's disconnect()).
 */
export const ROOM_PROPERTY = '--online-stage-bar-room';

export function keepRoomForBar(bar, win = window) {
    if (!bar) {
        return () => {};
    }

    const root = win.document.documentElement;
    // Called by the observers and on resize
    const measure = () => {
        if (bar.hidden || !bar.isConnected) {
            root.style.removeProperty(ROOM_PROPERTY);

            return;
        }

        // The bar's own box, never the viewport (a phone's collapsing address bar moves the visible bottom, not the
        // layout's): its height (its padding over the home indicator included) + how far it floats above the bottom
        const bottom = Number.parseFloat(win.getComputedStyle(bar).bottom);
        const room = Math.ceil(bar.offsetHeight + (Number.isFinite(bottom) ? Math.max(0, bottom) : 0));

        if (room > 0) {
            root.style.setProperty(ROOM_PROPERTY, `${room}px`);
        } else {
            root.style.removeProperty(ROOM_PROPERTY);
        }
    };
    const observer = typeof win.ResizeObserver === 'function' ? new win.ResizeObserver(measure) : null;
    // With its padding: a phone turned round changes the room over the home indicator alone, never the bar's content
    observer?.observe(bar, { box: 'border-box' });
    // `hidden` toggled: no size change of a box that is not drawn reaches the observer
    const hiding = typeof win.MutationObserver === 'function' ? new win.MutationObserver(measure) : null;
    hiding?.observe(bar, { attributes: true, attributeFilter: ['hidden', 'class'] });
    win.addEventListener('resize', measure);
    measure();

    return () => {
        observer?.disconnect();
        hiding?.disconnect();
        win.removeEventListener('resize', measure);
        root.style.removeProperty(ROOM_PROPERTY);
    };
}
