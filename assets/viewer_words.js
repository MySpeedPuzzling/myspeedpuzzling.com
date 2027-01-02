const LETTERS = { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' };

// "#" and "." only at the start: lightGallery would look such a caption up in the page
const written = (words) => String(words ?? '')
    .replace(/[&<>"']/g, (letter) => LETTERS[letter])
    .replace(/^[.#]/, (letter) => `&#${letter.charCodeAt(0)};`);

/** The words of the viewer's buttons for a screen reader; lightGallery's own are English. All of them, or it has none at all */
export const wordsOfButtons = (texts) => ({
    closeGallery: texts.close || 'Close',
    previousSlide: texts.previous || 'Previous',
    nextSlide: texts.next || 'Next',
    download: '',
    playVideo: '',
    mediaLoadingFailed: texts.failed || '',
    toggleMaximize: '',
});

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
