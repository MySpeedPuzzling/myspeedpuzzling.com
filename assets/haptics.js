import { hasNativeBridgeComponent, sendToNative } from './native_bridge.js';

/**
 * A haptic tap at a moment that matters (V1-PLAN WP17, docs/features/mobile-apps/native-chrome.md): a saved time, a
 * scanner hit or miss, the stopwatch starting and stopping. Only in an app whose shell advertises the `haptic` bridge
 * component (iOS has no navigator.vibrate) - never on the web, which keeps its own vibrations where it has them.
 *
 * kind: 'success' | 'warning' | 'error' | 'light' | 'selection'
 */
export function haptic(kind) {
    if (!hasNativeBridgeComponent('haptic')) {
        return false;
    }

    sendToNative('haptic', 'feedback', { kind });

    return true;
}
