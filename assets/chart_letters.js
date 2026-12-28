// The words of a chart (axes, tooltip, legend) in the letters of the page. Chart.js has a default of its own (Helvetica).
//
// Our letters are `font-display: optional` (base.html.twig): the page decides in its first moment whether it has them, and a
// canvas draws what the page draws, so letters that come late never change a chart. Only a chart made inside that first
// moment would keep the wrong ones: it starts in the letters the page has until then and is laid out again when ours are
// there. (Not with our name at once: Chart.js remembers how wide a word is per name of the letters.)
//
// For the charts of ux-chartjs (`chartjs:init`, app.js) and for a controller that builds its own - the same module.
export function useLettersOfThePage(Chart, doc = document) {
    const letters = doc.defaultView.getComputedStyle(doc.body).fontFamily;

    if (letters === '' || Chart.defaults.font.family === letters) {
        return;
    }

    const some = `12px ${letters}`;

    if (doc.fonts === undefined || doc.fonts.check(some)) {
        Chart.defaults.font.family = letters;
        return;
    }

    // `Rubik, sans-serif` without its first name
    Chart.defaults.font.family = letters.replace(/^[^,]*,\s*/, '');

    const then = () => {
        Chart.defaults.font.family = letters;
        Object.values(Chart.instances).forEach((chart) => chart.update());
    };

    doc.fonts.load(some).then(then, then);
}
