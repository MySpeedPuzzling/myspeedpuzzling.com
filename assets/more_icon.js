/** The dots on a button a script builds, as in templates/_more_icon.html.twig: ⋮ in the Android app, else ⋯ */
export const moreIcon = () => (document.documentElement.classList.contains('platform-android') ? 'bi-three-dots-vertical' : 'bi-three-dots');
