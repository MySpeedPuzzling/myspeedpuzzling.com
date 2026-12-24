// The default collection inside a collection picker (templates/collections/_collection_quick_pick.html.twig,
// docs/features/collections/default-collection.md): an input with `data-default-collection` gets that option listed
// first and marked with the "Default" label (`data-default-label`, the look of _label.html.twig), in the dropdown and as the chosen item.
// Every collection picker also shows each collection's look - an option with `icon` and `color`
// (CollectionLook::pickerLooks(), docs/features/collections/types-and-look.md) gets its small tile.
export const installDefaultOptionBadges = (root = document) => {
    root.addEventListener('autocomplete:pre-connect', (event) => {
        const defaultId = event.target?.dataset?.defaultCollection;
        const label = event.target?.dataset?.defaultLabel;
        const options = event.detail?.options;

        if (!options) {
            return;
        }

        const hasDefault = Boolean(defaultId && label);
        const hasLooks = Array.isArray(options.options) && options.options.some((option) => option.icon && option.color);

        if (!hasDefault && !hasLooks) {
            return;
        }

        if (hasDefault && Array.isArray(options.options)) {
            const index = options.options.findIndex((option) => option.value === defaultId);

            if (index > 0) {
                options.options.unshift(...options.options.splice(index, 1));
            }
        }

        const badge = (data, escape) => (hasDefault && data.value === defaultId
            ? ` <span class="label-pill"><span>${escape(label)}</span></span>`
            : '');

        // A colour is a hex of our fixed set, the icon a name of it - still escaped
        const tile = (data, escape) => (data.icon && data.color
            ? `<span class="collection-tile collection-tile-xs me-2" style="--collection-color: ${escape(data.color)}" aria-hidden="true"><i class="${escape(data.icon)}"></i></span>`
            : '');

        options.render = options.render || {};
        options.render.option = (data, escape) => `<div>${tile(data, escape)}${escape(data.text)}${badge(data, escape)}</div>`;
        // Name and label are one box between the tile and the ×: on a narrow phone the label goes under the name
        options.render.item = (data, escape) => `<div>${tile(data, escape)}<span>${escape(data.text)}${badge(data, escape)}</span></div>`;
    });
};
