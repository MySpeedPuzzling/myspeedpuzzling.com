import { giveFocus } from './give_focus.js';

/**
 * lightGallery 2.7.2 takes the focus into its viewer, and after closing nobody has it: a keyboard and a screen reader started again at
 * the top of the page. It goes back to the picture that was opened - unless something else has taken it meanwhile (the result
 * opened from the viewer's menu). Called for every viewer right after lightGallery() has built it.
 *
 * @param {() => ArrayLike<HTMLElement>} pictures in the order of the viewer
 */
export function focusComesBack(gallery, element, pictures) {
    const { openGallery } = gallery;

    gallery.openGallery = (index = 0, ...others) => {
        if (!gallery.lgOpened) {
            const picture = pictures()?.[index];

            element.addEventListener('lgAfterClose', () => {
                const has = document.activeElement;

                // Nobody has it: the page, the window the picture is in, or the viewer that has gone
                if (picture?.isConnected && (has === null || has.contains(picture) || has.closest('.lg-container') !== null)) {
                    giveFocus(picture);
                }
            }, { once: true });
        }

        return openGallery.call(gallery, index, ...others);
    };
}
