/**
 * A field with a long list of its own, country or time zone (profile_country_controller.js, timezone_select_controller.js): each
 * time the list opens, what is chosen stands in view and is the marked row, also far down. Tom Select alone went on from the row
 * the mouse or the arrows were last on, and lost the chosen one when the list got its room above the keyboard a moment later.
 * The rows are as high as a finger needs (`ts-long-list`, _tom-select.scss).
 */
export function installLongList(tomSelect) {
    const { dropdown_content: list } = tomSelect;
    // Whoever scrolls the list is not pulled back
    let follows = false;
    const stop = () => { follows = false; };

    tomSelect.wrapper.classList.add('ts-long-list');
    tomSelect.on('dropdown_open', () => { follows = true; });
    tomSelect.on('dropdown_close', () => tomSelect.clearActiveOption());
    list.addEventListener('wheel', stop, { passive: true });
    list.addEventListener('touchmove', stop, { passive: true });
    list.addEventListener('mousedown', stop);

    new ResizeObserver(() => {
        if (follows && tomSelect.isOpen) {
            tomSelect.scrollToOption(tomSelect.activeOption, 'auto');
        }
    }).observe(list);
}
