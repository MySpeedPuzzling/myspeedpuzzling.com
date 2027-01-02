const LETTERS = { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' };

// "#" and "." only at the start: lightGallery would look such a caption up in the page
const written = (words) => String(words ?? '')
    .replace(/[&<>"']/g, (letter) => LETTERS[letter])
    .replace(/^[.#]/, (letter) => `&#${letter.charCodeAt(0)};`);

// What every page says for its viewers, in its language (base.html.twig)
const wordsOfThePage = () => JSON.parse(document.body.dataset.galleryTextsValue || '{}');

/**
 * lightGallery's settings with the words of the viewer's buttons for a screen reader, its own are English. All of `strings`,
 * or it has none at all. A word the viewer does not bring itself is the page's.
 */
export function wordsOfButtons(ownTexts) {
    const texts = { ...wordsOfThePage(), ...ownTexts };

    return {
        strings: {
            closeGallery: texts.close || 'Close',
            previousSlide: texts.previous || 'Previous',
            nextSlide: texts.next || 'Next',
            download: '',
            playVideo: '',
            mediaLoadingFailed: texts.failed || '',
            toggleMaximize: '',
        },
        // One button for there and back: its word never changes, so not "Zoom in"
        zoomPluginStrings: { viewActualSize: texts.zoom || 'Zoom' },
        // Drawn only where the browser can do it (a computer)
        fullscreenPluginStrings: { toggleFullscreen: texts.fullscreen || 'Full screen' },
    };
}

/**
 * The photo viewer shows a photo's name and caption whole, as they were typed: of "Sheep <Valais Blacknose>" lightGallery
 * 2.7.2 shows "Sheep". Called for every viewer right after lightGallery() has built it, before anything is drawn.
 */
export function wordsAsTyped(gallery) {
    for (const item of gallery.galleryItems || []) {
        item.alt = written(item.alt);
        item.subHtml = written(item.subHtml);
    }
}
