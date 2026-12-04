import { Controller } from '@hotwired/stimulus';

/**
 * The conversation page is exactly as high as what the visitor sees (_conversation-page.scss). `100dvh` covers
 * Safari's toolbars but not the on-screen keyboard: iPhone Safari and Android Chrome lay the page out as if the
 * keyboard were not there and pan the page up to the input, so the chat header slid off the top. The visual
 * viewport is what is left above the keyboard - the page takes its height, and the composer sits on the keyboard.
 */
export default class extends Controller {
    connect() {
        this.viewport = window.visualViewport;
        if (!this.viewport) return;

        this.update = () => {
            // Pinch zoom shrinks the visual viewport too - the page must not shrink with it
            if (Math.abs(this.viewport.scale - 1) > 0.01) return;

            document.documentElement.style.setProperty('--chat-viewport-height', `${Math.round(this.viewport.height)}px`);

            // Safari panned the page to show the input; it fits above the keyboard now, so pan back. Measured on the body
            // (the chat itself), never the document: on iOS the document stays as high as the page without the keyboard,
            // so the old `documentElement.scrollHeight` test never passed there - the app's WKWebView kept the pan, the
            // composer sat at the top under the bar and the space down to the keyboard stayed blank (R4-1). A body
            // taller than what is left (landscape, the card's min-height) keeps the pan: then the page scrolls on purpose.
            // Instant: the site scrolls smoothly (Bootstrap's `scroll-behavior: smooth`), and every frame of a smooth
            // scroll fired this handler again, which started the scroll over - the pan crawled back for seconds.
            if ((window.scrollY > 0 || this.viewport.offsetTop > 0) && document.body.scrollHeight <= Math.ceil(this.viewport.height) + 1) {
                window.scrollTo({ top: 0, left: 0, behavior: 'instant' });
            }
        };

        this.viewport.addEventListener('resize', this.update);
        this.viewport.addEventListener('scroll', this.update);
        this.update();
    }

    disconnect() {
        if (!this.viewport) return;

        this.viewport.removeEventListener('resize', this.update);
        this.viewport.removeEventListener('scroll', this.update);
        document.documentElement.style.removeProperty('--chat-viewport-height');
    }
}
