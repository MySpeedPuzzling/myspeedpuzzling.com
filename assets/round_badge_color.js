// Which colour counts as the organiser's: the browser half of src/Value/RoundBadgeColor.php, for the live preview in the round's
// form - keep the two in step (tests/RoundBadgeColorParityTest.php runs both).

// Lowercase #rrggbb, or null for anything that is not a hex colour
export function normalizeColor(color) {
    const match = /^#?([0-9a-f]{3}|[0-9a-f]{6})$/i.exec(String(color ?? '').trim());

    if (match === null) {
        return null;
    }

    let hex = match[1].toLowerCase();

    if (hex.length === 3) {
        hex = hex[0] + hex[0] + hex[1] + hex[1] + hex[2] + hex[2];
    }

    return '#' + hex;
}

// The organiser's colour, null when there is none (nothing, not a hex colour, or the old form default)
export function chosenColor(color, roundFormDefault) {
    const chosen = normalizeColor(color);

    return chosen === normalizeColor(roundFormDefault) ? null : chosen;
}
