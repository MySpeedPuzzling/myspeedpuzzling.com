/**
 * lightGallery 2.7.2's zoom plugin takes the picture of a slide for granted. While it loads, or when it did not come, two fingers, a
 * double tap or the "actual size" button threw (the apps' error beacon, 2026-12: "Cannot read properties of undefined (reading
 * 'height')", "(reading 'getBoundingClientRect')"). So a slide is zoomed only once its picture is there; swiping and closing go on.
 */
export function readyToZoom(gallery, view = window) {
    const plugin = (gallery.plugins || []).find((one) => typeof one?.setZoomEssentials === 'function');

    if (plugin === undefined) {
        return;
    }

    // It measures the viewer a moment after the picture has loaded, but asks for the measures at once: until then the whole window
    plugin.containerRect ??= { top: 0, left: 0, width: view.innerWidth, height: view.innerHeight };

    const picture = () => gallery.getSlideItem(gallery.index).find('.lg-image').first().get();
    const isThere = () => picture()?.complete === true && picture().naturalWidth > 0;
    const { setActualSize, getDragAllowedAxises } = plugin;

    // The double tap and the button
    plugin.setActualSize = (...asked) => {
        if (isThere()) {
            setActualSize.apply(plugin, asked);
        }
    };
    // A mouse button that goes down
    plugin.getDragAllowedAxises = (...asked) => (picture() ? getDragAllowedAxises.apply(plugin, asked) : { allowX: false, allowY: false });

    // Two fingers, before the plugin hears of them. The page under the viewer is not zoomed instead
    gallery.$container.get().addEventListener('touchstart', (event) => {
        if (event.touches.length > 1 && !isThere()) {
            event.preventDefault();
            event.stopPropagation();
        }
    }, { capture: true, passive: false });
}
