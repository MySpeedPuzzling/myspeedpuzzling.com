/**
 * lightGallery 2.7.2's zoom plugin measures the viewer only once the picture has loaded (`setZoomEssentials()`), but a double
 * tap or a pinch asks for the measures at once: over a picture still loading it threw (the apps' error beacon, 2026-12:
 * "Cannot read properties of undefined (reading 'height')"). Until then the viewer is what it always is: the whole window.
 */
export function readyToZoom(gallery, view = window) {
    for (const plugin of gallery.plugins || []) {
        if (plugin && typeof plugin.setZoomEssentials === 'function' && !plugin.containerRect) {
            plugin.containerRect = { top: 0, left: 0, width: view.innerWidth, height: view.innerHeight };
        }
    }
}
