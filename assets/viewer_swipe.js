/**
 * lightGallery 2.7.2 remembers which way a finger (or a mouse) went until it has let go - but not when that closed the viewer. A photo
 * pulled away left "vertical" behind: opened again, the first swipe to the next photo was taken for another pull, and the photo
 * stayed. So every opening starts without a direction.
 */
export function swipesAnew(gallery) {
    const { openGallery } = gallery;

    gallery.openGallery = (...asked) => {
        if (!gallery.lgOpened) {
            gallery.swipeDirection = undefined;
        }

        return openGallery.apply(gallery, asked);
    };
}
