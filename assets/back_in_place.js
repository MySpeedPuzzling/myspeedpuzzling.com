// Back and Forward show the page where it was scrolled at once. The site scrolls smoothly (`html { scroll-behavior: smooth }`,
// app.scss) and Turbo puts a page in place with a plain scrollTo: the list came at the wrong place and slid for half a
// second - in Safari it could stop on the way. The apps never slide (`html.native-app`, _native-app.scss).
export function installBackInPlace(doc = document) {
    const root = doc.documentElement;

    doc.addEventListener('turbo:visit', ({ detail }) => {
        root.style.scrollBehavior = detail.action === 'restore' ? 'auto' : '';
    });
    // Turbo has scrolled by now: jumps within the page glide again
    doc.addEventListener('turbo:load', () => {
        root.style.scrollBehavior = '';
    });
}
