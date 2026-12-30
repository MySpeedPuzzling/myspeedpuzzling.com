<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value;

use InvalidArgumentException;

/**
 * MySpeedPuzzling's own icon set, printed in Twig with `own_icon()`. Which icon means what, and how to use them:
 * docs/design-system/icons.md - one icon has one meaning, so a new drawing gets its row there first.
 *
 * Drawn on a 24 × 24 grid with a line of 1.5 and round ends. An element without a class is a plain line;
 * `own-icon__tone` is the shape that takes the filling (with `stroke="none"` where the filling and the line are two
 * shapes), `own-icon__in` a line that lies on the filling and turns white when the icon is on. A drawing holds no id
 * (an icon is printed many times on a page) and no colour of its own - a gap is a real gap, never a white shape.
 *
 * `puzzle` is Lucide's `puzzle` as it is (ISC, assets/icons/lucide/LICENSE.txt), and some others start from Lucide's idea of
 * the same thing, redrawn on this grid; that licence note covers them too.
 *
 * The drawings are a constant on purpose: a list prints hundreds of icons, and OPcache keeps it in shared memory, so
 * no request reads a file.
 */
final class OwnIcons
{
    /** The same place and size as a Bootstrap Icons glyph (like _puzzle_icon.html.twig). Without our CSS it is the plain line. */
    private const string SVG = '<svg width="1em" height="1em" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.5" stroke-linecap="round" stroke-linejoin="round" style="vertical-align:-.125em" focusable="false">';

    /** @var array<string, string> */
    public const array DRAWINGS = [
        'puzzle' => '<path class="own-icon__tone" d="M15.39 4.39a1 1 0 0 0 1.68-.474 2.5 2.5 0 1 1 3.014 3.015 1 1 0 0 0-.474 1.68l1.683 1.682a2.414 2.414 0 0 1 0 3.414L19.61 15.39a1 1 0 0 1-1.68-.474 2.5 2.5 0 1 0-3.014 3.015 1 1 0 0 1 .474 1.68l-1.683 1.682a2.414 2.414 0 0 1-3.414 0L8.61 19.61a1 1 0 0 0-1.68.474 2.5 2.5 0 1 1-3.014-3.015 1 1 0 0 0 .474-1.68l-1.683-1.682a2.414 2.414 0 0 1 0-3.414L4.39 8.61a1 1 0 0 1 1.68.474 2.5 2.5 0 1 0 3.014-3.015 1 1 0 0 1-.474-1.68l1.683-1.682a2.414 2.414 0 0 1 3.414 0z"/>',
        'pieces' => '<path class="own-icon__tone" d="M5.75 2.75H12V8.9a3.1 3.1 0 1 1 0 6.2v6.15H5.75a3 3 0 0 1-3-3V5.75a3 3 0 0 1 3-3z" stroke="none"/><rect x="2.75" y="2.75" width="18.5" height="18.5" rx="3"/><path d="M12 2.75V8.9a3.1 3.1 0 1 1 0 6.2v6.15"/>',
        'missing' => '<path class="own-icon__tone" d="M12 2.75H5.75a3 3 0 0 0-3 3v12.5a3 3 0 0 0 3 3h12.5a3 3 0 0 0 3-3V12H15.1a3.1 3.1 0 1 1-3.1-3.1z"/><path d="M15.25 2.75h1.75M20.4 3.6a3 3 0 0 1 .85 1.9M21.25 8.25V9"/>',
        'solved' => '<circle class="own-icon__tone" cx="12" cy="12" r="9.25"/><path class="own-icon__in" d="M7.75 12.25l3 3 5.5-6" stroke-width="1.9"/>',
        'difficulty' => '<rect class="own-icon__tone" x="3" y="3" width="18" height="18" rx="3"/><path class="own-icon__in" d="M8 10l4-3.5 4 3.5M8 14l4 3.5 4-3.5"/>',
        'list' => '<rect class="own-icon__tone" x="2.75" y="9.25" width="18.5" height="11.5" rx="2.25"/><path d="M4.75 6.25h14.5M7 3.25h10"/>',
        'box' => '<path class="own-icon__tone" d="M4.5 9v9.5a2.25 2.25 0 0 0 2.25 2.25h10.5a2.25 2.25 0 0 0 2.25-2.25V9"/><rect class="own-icon__tone" x="2.75" y="4" width="18.5" height="5" rx="1.5"/><path class="own-icon__in" d="M9.75 12.5h4.5"/>',
        'condition' => '<path class="own-icon__tone" d="M4.5 9v9.5a2.25 2.25 0 0 0 2.25 2.25h10.5a2.25 2.25 0 0 0 2.25-2.25V9"/><rect class="own-icon__tone" x="2.75" y="4" width="18.5" height="5" rx="1.5"/><path class="own-icon__in" d="M12 10.9c.4 2.5 1.4 3.5 3.9 3.9-2.5.4-3.5 1.4-3.9 3.9-.4-2.5-1.4-3.5-3.9-3.9 2.5-.4 3.5-1.4 3.9-3.9z" fill="currentColor" stroke-width=".6"/>',
        'unboxed' => '<path class="own-icon__tone" d="M7.87 4H18.75a2.5 2.5 0 0 1 2.5 2.5V17.5A2.5 2.5 0 0 1 21.18 18.07zM2.82 5.93A2.5 2.5 0 0 0 2.75 6.5V17.5a2.5 2.5 0 0 0 2.5 2.5H16.13z" stroke="none"/><path d="M8.91 4H18.75a2.5 2.5 0 0 1 2.5 2.5V17.05M2.75 6.95V17.5a2.5 2.5 0 0 0 2.5 2.5H15.09M3.25 2.75l17.5 18.5"/><path class="own-icon__in" d="M2.75 17.25L7.76 12.24"/><circle class="own-icon__in" cx="15.75" cy="8.5" r="1.25"/>',
        'brand' => '<path class="own-icon__tone" d="M3.4 3.4h7.7a2 2 0 0 1 1.4.6l8 8a2 2 0 0 1 0 2.8l-5.7 5.7a2 2 0 0 1-2.8 0l-8-8a2 2 0 0 1-.6-1.4z"/><circle class="own-icon__in" cx="8" cy="8" r="1.4"/>',
        'artist' => '<path class="own-icon__tone" d="M12 2.75a9.25 9.25 0 0 0 0 18.5c1.7 0 2.4-1.1 2-2.5-.6-2.1.5-3.5 2.4-3.5h1.85c2 0 3-1.2 3-3.25 0-5.2-4.1-9.25-9.25-9.25z"/><circle class="own-icon__in" cx="7.3" cy="12.4" r=".7" fill="currentColor"/><circle class="own-icon__in" cx="9.6" cy="7.9" r=".7" fill="currentColor"/><circle class="own-icon__in" cx="14.7" cy="7.6" r=".7" fill="currentColor"/>',
        'first' => '<circle class="own-icon__tone" cx="12" cy="12" r="9.25"/><circle class="own-icon__in" cx="12" cy="12" r="5.25"/><circle class="own-icon__in" cx="12" cy="12" r="1.4" fill="currentColor"/>',
        'firstsmall' => '<circle class="own-icon__tone" cx="12" cy="12" r="8.75" stroke-width="2.5"/><circle class="own-icon__in" cx="12" cy="12" r="3.25" fill="currentColor" stroke="none"/>',
        'relax' => '<path class="own-icon__tone" d="M3.75 9.5h13V16a4.25 4.25 0 0 1-4.25 4.25H8A4.25 4.25 0 0 1 3.75 16z"/><path d="M16.75 11h1.25a3 3 0 0 1 0 6h-1.4M7.5 2.75c-.8 1.2.8 2.2 0 3.5M12.5 2.75c-.8 1.2.8 2.2 0 3.5"/>',
        'time' => '<circle class="own-icon__tone" cx="12" cy="13.5" r="7.75"/><path d="M9.5 2.75h5M12 2.75v3M17.5 8l1.9-1.9"/><path class="own-icon__in" d="M12 9.25v4.25H8.5"/>',
        'timeup' => '<circle class="own-icon__tone" cx="12" cy="13.5" r="7.75"/><path d="M9.5 2.75h5M12 2.75v3M17.5 8l1.9-1.9"/><path class="own-icon__in" d="M9.35 10.85l5.3 5.3M14.65 10.85l-5.3 5.3"/>',
        'period' => '<circle class="own-icon__tone" cx="12" cy="12" r="9.25" stroke="none"/><path d="M4.4 6.7A9.25 9.25 0 1 1 2.8 13M4 2.75V7h4.25"/><path class="own-icon__in" d="M12 7v5.25l3.5 2"/>',
        'place' => '<path class="own-icon__tone" d="M6.75 3h10.5v6a5.25 5.25 0 0 1-10.5 0z"/><path class="own-icon__tone" d="M8 21c0-1.9 1.5-3 4-3s4 1.1 4 3z"/><path d="M6.75 5H3.5v1.5A3.75 3.75 0 0 0 7.1 10.25M17.25 5h3.25v1.5a3.75 3.75 0 0 1-3.6 3.75M12 14.25V18"/>',
        'crown' => '<path class="own-icon__tone" d="M3.5 7.5L8 11.5 12 5l4 6.5 4.5-4L19 18.5H5z"/>',
        'one' => '<circle class="own-icon__tone" cx="12" cy="7.75" r="4"/><path class="own-icon__tone" d="M4.25 20.75c0-3.9 2.9-6.25 7.75-6.25s7.75 2.35 7.75 6.25z"/>',
        'pair' => '<circle class="own-icon__tone" cx="7" cy="8.75" r="3"/><circle class="own-icon__tone" cx="17" cy="8.75" r="3"/><path class="own-icon__tone" d="M1.75 19.25c0-3 2-4.75 5.25-4.75 2 0 3.9.8 5 2.2 1.1-1.4 3-2.2 5-2.2 3.25 0 5.25 1.75 5.25 4.75z"/>',
        'team' => '<circle class="own-icon__tone" cx="12" cy="6.75" r="3.25"/><circle class="own-icon__tone" cx="4.6" cy="10.5" r="2.1"/><circle class="own-icon__tone" cx="19.4" cy="10.5" r="2.1"/><path class="own-icon__tone" d="M6.5 20c0-3.7 2-5.75 5.5-5.75s5.5 2.05 5.5 5.75z"/><path d="M4.25 18.5H1.5c0-2 .9-3.2 2.75-3.5M19.75 18.5h2.75c0-2-.9-3.2-2.75-3.5"/>',
        'fav' => '<path class="own-icon__tone" d="M12 2.9l2.85 5.8 6.4.9-4.65 4.5 1.1 6.4L12 17.5l-5.7 3 1.1-6.4L2.75 9.6l6.4-.9z"/>',
        'wish' => '<path class="own-icon__tone" d="M12 20.5C5.9 16.5 2.75 12.9 2.75 9A4.9 4.9 0 0 1 12 6.7 4.9 4.9 0 0 1 21.25 9c0 3.9-3.15 7.5-9.25 11.5z"/>',
        'offer' => '<path class="own-icon__tone" d="M4.5 3.5h15l2 5.75a2.5 2.5 0 0 1-4.75.8 2.6 2.6 0 0 1-4.75 0 2.6 2.6 0 0 1-4.75 0 2.5 2.5 0 0 1-4.75-.8z"/><path d="M4.5 11.45v9.3h15v-9.3M9.75 20.75V15.5h4.5v5.25"/>',
        'price' => '<path class="own-icon__tone" d="M17.3 9.7a6 6 0 1 1-7.4 7.7A8.5 8.5 0 0 0 17.3 9.7z" stroke="none"/><circle class="own-icon__tone" cx="9" cy="8.75" r="6"/><path d="M17.3 9.7a6 6 0 1 1-7.4 7.7"/><path class="own-icon__in" d="M9 6.5v4.5"/>',
        'ship' => '<path class="own-icon__tone" d="M4 5.25h9.25A1.25 1.25 0 0 1 14.5 6.5V17H8.94a2 2 0 0 0-3.88 0H2.75V6.5A1.25 1.25 0 0 1 4 5.25zM14.5 9h3.3l3.45 4v4h-1.41a2 2 0 0 0-3.88 0H14.5z" stroke="none"/><path d="M5.06 17H2.75V6.5a1.25 1.25 0 0 1 1.25-1.25h9.25A1.25 1.25 0 0 1 14.5 6.5V17M8.94 17h7.02M14.5 9h3.3l3.45 4v4h-1.41"/><circle cx="7" cy="17.5" r="2"/><circle cx="17.9" cy="17.5" r="2"/>',
        'country' => '<circle class="own-icon__tone" cx="12" cy="12" r="9.25"/><path class="own-icon__in" d="M2.75 12h18.5M12 2.75c2.6 2.6 3.9 5.7 3.9 9.25s-1.3 6.65-3.9 9.25c-2.6-2.6-3.9-5.7-3.9-9.25S9.4 5.35 12 2.75z"/>',
        'photo' => '<path class="own-icon__tone" d="M8 6.5l1.3-2a1.5 1.5 0 0 1 1.25-.7h2.9a1.5 1.5 0 0 1 1.25.7l1.3 2h2.75a2.5 2.5 0 0 1 2.5 2.5v8.75a2.5 2.5 0 0 1-2.5 2.5H5.25a2.5 2.5 0 0 1-2.5-2.5V9a2.5 2.5 0 0 1 2.5-2.5z"/><circle class="own-icon__in" cx="12" cy="13" r="3.5"/>',
        'event' => '<rect class="own-icon__tone" x="2.75" y="4.5" width="18.5" height="16.75" rx="2.5"/><path d="M7.5 2.5v4M16.5 2.5v4"/><path class="own-icon__in" d="M12 9.05L13.2 11.69L16.09 12.02L13.95 13.98L14.53 16.83L12 15.4L9.47 16.83L10.05 13.98L7.91 12.02L10.8 11.69z" stroke-width="1.25"/>',
        'hidden' => '<path class="own-icon__tone" d="M9 6.18C9.96 5.86 10.96 5.7 12 5.7C15.8 5.7 19 7.8 21.5 12C20.6 13.51 19.61 14.75 18.54 15.71zM15 17.82C14.04 18.14 13.04 18.3 12 18.3C8.2 18.3 5 16.2 2.5 12C3.4 10.49 4.39 9.25 5.46 8.29z" stroke="none"/><path d="M9.3 5.9c.9-.25 1.8-.4 2.7-.4 3.9 0 7.1 2.2 9.5 6.5a17 17 0 0 1-2.6 3.5M6.9 6.9A15 15 0 0 0 2.5 12c2.4 4.3 5.6 6.5 9.5 6.5 1.8 0 3.5-.5 5-1.5"/><path class="own-icon__in" d="M10 10a2.9 2.9 0 0 0 4 4"/><path d="M4 4l16 16"/>',
        'gem' => '<path class="own-icon__tone" d="M7 4h10l4.5 5.5L12 20.5 2.5 9.5z"/><path class="own-icon__in" d="M2.5 9.5h19M12 20.5l-3.75-11L12 4l3.75 5.5z"/>',
        'thumb' => '<path class="own-icon__tone" d="M7 10.5l4-7.5c1.6 0 2.7 1.1 2.7 2.7 0 1-.3 2.1-.7 3.05h5.5a2.25 2.25 0 0 1 2.2 2.7l-1.4 6.75a2.5 2.5 0 0 1-2.45 2H7z"/><path d="M3 10.5h4v9.7H3z"/>',
        'chat' => '<path class="own-icon__tone" d="M5.5 7.75h7.75a2.75 2.75 0 0 1 2.75 2.75v4.25a2.75 2.75 0 0 1-2.75 2.75H8.5l-3.5 3v-3a2.5 2.5 0 0 1-2.25-2.75V10.5A2.75 2.75 0 0 1 5.5 7.75z"/><path d="M8.25 4.5a2.75 2.75 0 0 1 1.75-.75h8.5a2.75 2.75 0 0 1 2.75 2.75v5.25a2.75 2.75 0 0 1-2 2.65"/>',
        'comment' => '<path class="own-icon__tone" d="M5.75 3.75h12.5a3 3 0 0 1 3 3v7.5a3 3 0 0 1-3 3H11.5L6.75 21v-3.75h-1a3 3 0 0 1-3-3v-7.5a3 3 0 0 1 3-3z"/><path class="own-icon__in" d="M7.5 9h9M7.5 12.25h5.5"/>',
        'mail' => '<rect class="own-icon__tone" x="2.75" y="5" width="18.5" height="14" rx="2.5"/><path class="own-icon__in" d="M2.75 7.5L12 13.5l9.25-6"/>',
        'tip' => '<path class="own-icon__tone" d="M12 2.75a6.75 6.75 0 0 0-4 12.2c.7.55 1 1.2 1 2.05h6c0-.85.3-1.5 1-2.05a6.75 6.75 0 0 0-4-12.2z"/><path d="M9.75 20.75h4.5"/>',
        'gallery' => '<rect class="own-icon__tone" x="2.75" y="7" width="15" height="13.75" rx="2.5"/><path d="M7 3.25h11.25a3 3 0 0 1 3 3V16.5"/><path class="own-icon__in" d="M2.75 18.25l4.5-4.5 3 3 2.25-2.25 5.25 3.75"/>',
        'video' => '<rect class="own-icon__tone" x="2.75" y="6" width="13" height="12" rx="2.5"/><path class="own-icon__tone" d="M15.75 10.75l5.5-3v8.5l-5.5-3z"/>',
        'recording' => '<rect class="own-icon__tone" x="2.75" y="4.75" width="18.5" height="14.5" rx="3"/><path class="own-icon__in" d="M10 8.75v6.5l5.25-3.25z"/>',
        'saved' => '<path class="own-icon__tone" d="M6.5 3h11A1.5 1.5 0 0 1 19 4.5v16.25L12 16l-7 4.75V4.5A1.5 1.5 0 0 1 6.5 3z"/>',
        'compare' => '<path class="own-icon__tone" d="M5.75 6.5l-3 7a3.1 3.1 0 0 0 6 0zM18.25 6.5l-3 7a3.1 3.1 0 0 0 6 0z"/><path d="M12 3.5v17M7.5 20.5h9M4 6.5h16"/>',
        'stats' => '<path class="own-icon__tone" d="M3.5 14h4v6.5h-4zM10 9.5h4v11h-4zM16.5 4h4v16.5h-4z"/>',
        'medal' => '<circle class="own-icon__tone" cx="12" cy="8.75" r="6"/><path d="M8 13.25l-1.25 8L12 18.75l5.25 2.5-1.25-8"/>',
        'pin' => '<path class="own-icon__tone" d="M12 21.5c4.7-4.6 7-8.3 7-11.5a7 7 0 1 0-14 0c0 3.2 2.3 6.9 7 11.5z"/><circle class="own-icon__in" cx="12" cy="10" r="2.5"/>',
        'online' => '<rect class="own-icon__tone" x="2.75" y="4" width="18.5" height="12.5" rx="2.5"/><path d="M8.5 20.5h7M12 16.5v4"/>',
        'insights' => '<path d="M2.75 18.25l6.25-6.5 4.25 4.25 8-9.75M15 5.5h6.5V12"/>',
        'swap' => '<path d="M3 8.5h15.5M14.5 4.5l4 4-4 4M21 15.5H5.5M9.5 11.5l-4 4 4 4"/>',
        'times' => '<path d="M5 7.5h2.7a2.6 2.6 0 1 1 4.6 0H15a1.75 1.75 0 0 1 1.75 1.75v2.7a2.6 2.6 0 1 1 0 4.6v2.7A1.75 1.75 0 0 1 15 21H5a1.75 1.75 0 0 1-1.75-1.75v-10A1.75 1.75 0 0 1 5 7.5z"/><path d="M6.75 14.4l2.35 2.35 4.15-4.6" stroke-width="1.75"/>',
        'best' => '<path d="M13.5 2.75L5 13.5h6l-1 7.75 8.75-10.75h-6z"/>',
        'streak' => '<path class="own-icon__tone" d="M12.3 2.75c.6 2.7 2.2 4.2 3.7 6 1.5 1.75 2.75 3.5 2.75 6a6.75 6.5 0 0 1-13.5 0c0-2.3 1-4 2.5-5.5.4 1.2 1.05 1.9 1.9 2.25-.4-3.5.4-6.5 2.65-8.75z"/><path class="own-icon__in" d="M9.25 20.5c-.2-.5-.25-1-.25-1.5 0-1.8 1.6-2.9 3-4.85 1.4 1.95 3 3.05 3 4.85 0 .5-.05 1-.25 1.5"/>',
        'lock' => '<rect x="4.75" y="10.5" width="14.5" height="10.5" rx="2.5"/><path d="M8 10.5V7a4 4 0 0 1 8 0v3.5"/>',
        'wait' => '<path d="M6.5 3h11M6.5 21h11M7.75 3v3.5C7.75 9 12 10.25 12 12s-4.25 3-4.25 5.5V21M16.25 3v3.5C16.25 9 12 10.25 12 12s4.25 3 4.25 5.5V21"/>',
        'home' => '<path class="own-icon__tone" d="M12 3.25L3.75 10v9a2 2 0 0 0 2 2h12.5a2 2 0 0 0 2-2v-9z"/><path class="own-icon__in" d="M9.5 21v-6h5v6"/>',
        'cal' => '<rect class="own-icon__tone" x="3.25" y="4.75" width="17.5" height="16" rx="2.5"/><path d="M8 2.75v4M16 2.75v4"/><circle cx="8" cy="13.25" r=".4" fill="currentColor"/><circle cx="12" cy="13.25" r=".4" fill="currentColor"/><circle cx="16" cy="13.25" r=".4" fill="currentColor"/><circle cx="8" cy="17" r=".4" fill="currentColor"/><circle cx="12" cy="17" r=".4" fill="currentColor"/><path class="own-icon__in" d="M3.25 9.5h17.5"/>',
        'year' => '<rect class="own-icon__tone" x="3.25" y="4.75" width="17.5" height="16" rx="2.5"/><path d="M8 2.75v4M16 2.75v4"/><path class="own-icon__in" d="M12 17.75l-3-2.9a1.85 1.85 0 0 1 3-2.15 1.85 1.85 0 0 1 3 2.15z"/><path class="own-icon__in" d="M3.25 9.25h17.5"/>',
        'next' => '<path d="M3 7h2.75c1.5 0 2.7.7 3.5 1.9l4.5 6.2c.8 1.2 2 1.9 3.5 1.9H21M3 17h2.75c1.5 0 2.7-.7 3.5-1.9l.6-.85M13.15 9.75l.6-.85c.8-1.2 2-1.9 3.5-1.9H21M18 4l3 3-3 3M18 14l3 3-3 3"/>',
        'xp' => '<path class="own-icon__tone" d="M5.25 3.25h13.5v17.5l-2.25-1.5-2.25 1.5L12 19.25l-2.25 1.5-2.25-1.5-2.25 1.5z"/><path class="own-icon__in" d="M8.75 7.75h6.5M8.75 11.25h6.5M8.75 14.75h3.5"/>',
        'data' => '<rect class="own-icon__tone" x="3.25" y="4" width="17.5" height="16" rx="2.25"/><path class="own-icon__in" d="M3.25 9.25h17.5M3.25 14.6h17.5M9.25 9.25V20"/>',
        'import' => '<path class="own-icon__tone" d="M3.5 14.5v3.75a2.25 2.25 0 0 0 2.25 2.25h12.5a2.25 2.25 0 0 0 2.25-2.25V14.5h-5l-1.25 2.25h-4.5L8.5 14.5z"/><path d="M12 3.25v8.25M8.5 8.25l3.5 3.5 3.5-3.5"/>',
        'export' => '<path class="own-icon__tone" d="M3.5 14.5v3.75a2.25 2.25 0 0 0 2.25 2.25h12.5a2.25 2.25 0 0 0 2.25-2.25V14.5h-5l-1.25 2.25h-4.5L8.5 14.5z"/><path d="M12 11.75V3.5M8.5 6.75L12 3.25l3.5 3.5"/>',
        'edit' => '<path class="own-icon__tone" d="M15.75 4.25a2.3 2.3 0 0 1 3.25 0l.75.75a2.3 2.3 0 0 1 0 3.25L8.5 19.5l-5 1 1-5z"/><path class="own-icon__in" d="M13.5 6.5l4 4"/>',
        'bell' => '<path class="own-icon__tone" d="M12 3a6 6 0 0 0-6 6v3.5l-1.75 3.25a.75.75 0 0 0 .65 1.1h14.2a.75.75 0 0 0 .65-1.1L18 12.5V9a6 6 0 0 0-6-6z"/><path d="M9.75 20c.5.7 1.3 1.1 2.25 1.1s1.75-.4 2.25-1.1"/>',
        'gift' => '<path class="own-icon__tone" d="M4.75 12.25h14.5V19a2 2 0 0 1-2 2H6.75a2 2 0 0 1-2-2z"/><rect class="own-icon__tone" x="3" y="7.75" width="18" height="4.5" rx="1.25"/><path d="M12 7.75C8.5 7.75 6.75 6.5 6.75 5a2.25 2.25 0 0 1 2.25-2.25c1.75 0 3 1.75 3 5 0-3.25 1.25-5 3-5A2.25 2.25 0 0 1 17.25 5c0 1.5-1.75 2.75-5.25 2.75z"/><path class="own-icon__in" d="M12 7.75V21"/>',
        'help' => '<circle class="own-icon__tone" cx="12" cy="12" r="9.25"/><path class="own-icon__in" d="M9.25 9.5a2.75 2.75 0 1 1 4.15 2.4c-.9.5-1.4 1.05-1.4 2"/><circle class="own-icon__in" cx="12" cy="16.8" r=".35" fill="currentColor"/>',
        'sign' => '<path class="own-icon__tone" d="M5 4h12l3 2.75-3 2.75H5zM19 12H7l-3 2.6 3 2.65h12z"/><path d="M12 2.5V4M12 9.5V12M12 17.25v4.25"/>',
        'steps' => '<path class="own-icon__tone" d="M3.25 20.5v-4.5H9v-4.75h5.75V6.5h6v14z"/>',
        'book' => '<path class="own-icon__tone" d="M12 6.25C10 4.6 7 4 3.25 4v14c3.75 0 6.75.6 8.75 2.25 2-1.65 5-2.25 8.75-2.25V4C17 4 14 4.6 12 6.25z"/><path class="own-icon__in" d="M12 6.25v14"/>',
        'faq' => '<path class="own-icon__tone" d="M12 3.5c-5 0-9 3.3-9 7.6 0 2.3 1.15 4.3 3 5.7L5.25 21l4.3-2.55c.8.15 1.6.25 2.45.25 5 0 9-3.3 9-7.6s-4-7.6-9-7.6z"/><path class="own-icon__in" d="M10 9.4a2.05 2.05 0 1 1 3.1 1.75c-.7.4-1.1.75-1.1 1.45"/><circle class="own-icon__in" cx="12" cy="14.95" r=".35" fill="currentColor"/>',
        'code' => '<path d="M8 6.5L2.75 12 8 17.5M16 6.5l5.25 5.5L16 17.5M13.75 4.25l-3.5 15.5"/>',
        'wrench' => '<path class="own-icon__tone" d="M20.5 7.25a5.25 5.25 0 0 1-7 5L7 18.75a2.15 2.15 0 0 1-3-3l6.5-6.5a5.25 5.25 0 0 1 6.5-6.25l-3 3 .5 3 3 .5 3-3c0 .25 0 .5 0 .75z"/>',
        'pplus' => '<circle class="own-icon__tone" cx="9.5" cy="7.75" r="3.75"/><path class="own-icon__tone" d="M2.75 20.25c0-3.5 2.9-6 6.75-6s6.75 2.5 6.75 6z"/><path d="M19 8.25v5.5M16.25 11h5.5"/>',
        'shield' => '<path class="own-icon__tone" d="M12 2.75l7.75 2.75v6c0 4.7-3.1 8.1-7.75 9.75-4.65-1.65-7.75-5.05-7.75-9.75v-6z"/><path class="own-icon__in" d="M8.5 12l2.5 2.5 4.5-5"/>',
        'lang' => '<path class="own-icon__tone" d="M12 3.5c-5 0-9 3.3-9 7.6 0 2.3 1.15 4.3 3 5.7L5.25 21l4.3-2.55c.8.15 1.6.25 2.45.25 5 0 9-3.3 9-7.6s-4-7.6-9-7.6z"/><path class="own-icon__in" d="M8.9 14.75L12 7.25l3.1 7.5M10 12.35h4"/>',
        'info' => '<circle class="own-icon__tone" cx="12" cy="12" r="9.25"/><path class="own-icon__in" d="M12 11.25v5.25"/><circle class="own-icon__in" cx="12" cy="7.9" r=".35" fill="currentColor"/>',
        'out' => '<path class="own-icon__tone" d="M15 7.75V5a2 2 0 0 0-2-2H5.25a2 2 0 0 0-2 2v14a2 2 0 0 0 2 2H13a2 2 0 0 0 2-2v-2.75z" stroke="none"/><path d="M15 7.75V5a2 2 0 0 0-2-2H5.25a2 2 0 0 0-2 2v14a2 2 0 0 0 2 2H13a2 2 0 0 0 2-2v-2.75M15 12h6.25M17.5 8.25L21.25 12 17.5 15.75"/><path class="own-icon__in" d="M8.25 12H15"/>',
        'search' => '<circle cx="10.75" cy="10.75" r="7"/><path d="M15.7 15.7L21 21"/>',
        'say' => '<path class="own-icon__tone" d="M3.25 9.25v4.5h3L16.5 18.5v-14L6.25 9.25z"/><path d="M7 14.1l1.25 5.65h3.5l-.8-3.82M19.5 9a3.5 3.5 0 0 1 0 5"/>',
        'world' => '<circle class="own-icon__tone" cx="12" cy="9.75" r="7"/><path d="M12 16.75v4.25M8.25 21h7.5"/><path class="own-icon__in" d="M5 9.75h14M12 2.75c1.9 1.9 2.75 4.25 2.75 7s-.85 5.1-2.75 7c-1.9-1.9-2.75-4.25-2.75-7s.85-5.1 2.75-7z"/>',
        'default' => '<path class="own-icon__tone" d="M8.5 3.25h7l-.9 6.5 3.65 3.75v1H5.75v-1l3.65-3.75z"/><path d="M12 14.5v6.25"/>',
        'unlisted' => '<path d="M15.39 4.39a1 1 0 0 0 1.68-.474 2.5 2.5 0 1 1 3.014 3.015 1 1 0 0 0-.474 1.68l1.683 1.682a2.414 2.414 0 0 1 0 3.414L19.61 15.39a1 1 0 0 1-1.68-.474 2.5 2.5 0 1 0-3.014 3.015 1 1 0 0 1 .474 1.68l-1.683 1.682a2.414 2.414 0 0 1-3.414 0L8.61 19.61a1 1 0 0 0-1.68.474 2.5 2.5 0 1 1-3.014-3.015 1 1 0 0 0 .474-1.68l-1.683-1.682a2.414 2.414 0 0 1 0-3.414L4.39 8.61a1 1 0 0 1 1.68.474 2.5 2.5 0 1 0 3.014-3.015 1 1 0 0 1-.474-1.68l1.683-1.682a2.414 2.414 0 0 1 3.414 0z" stroke-dasharray="2.6 2.4"/>',
        'ordered' => '<path class="own-icon__tone" d="M4.5 9v9.5a2.25 2.25 0 0 0 2.25 2.25H12a5.5 5.5 0 0 1 7.5-8.4V9" stroke="none"/><rect class="own-icon__tone" x="2.75" y="4" width="18.5" height="5" rx="1.5"/><path d="M4.5 9v9.5a2.25 2.25 0 0 0 2.25 2.25h4.5M19.5 9v1.5M17.5 15.25v2.15l1.4 1"/><circle cx="17.5" cy="17.25" r="4"/>',
        'arrived' => '<path class="own-icon__tone" d="M4.5 9v9.5a2.25 2.25 0 0 0 2.25 2.25h10.5a2.25 2.25 0 0 0 2.25-2.25V9"/><rect class="own-icon__tone" x="2.75" y="4" width="18.5" height="5" rx="1.5"/><path class="own-icon__in" d="M8.75 14.5l2.4 2.4 4.1-4.5"/>',
        'series' => '<rect class="own-icon__tone" x="2.75" y="7.5" width="14.5" height="13.75" rx="2.25"/><path d="M6.75 5.75v3.5M13.25 5.75v3.5M7.5 2.75H19A2.25 2.25 0 0 1 21.25 5v11.5"/><path class="own-icon__in" d="M2.75 12h14.5"/>',
        'league' => '<rect class="own-icon__tone" x="2.75" y="4.5" width="14.5" height="13.75" rx="2.25"/><path d="M19.5 8.25A1.75 1.75 0 0 1 21.25 10v7.75a3.5 3.5 0 0 1-3.5 3.5H7.5M6.5 2.5v3.75M13.5 2.5v3.75"/><path class="own-icon__in" d="M10 8.1l1.05 2.3 2.5.27-1.86 1.7.5 2.48L10 13.6l-2.19 1.25.5-2.48-1.86-1.7 2.5-.27z" stroke-width="1.25"/>',
        'referee' => '<path class="own-icon__tone" d="M14.25 8.5H4a1.25 1.25 0 0 0-1.25 1.25v2.25A1.25 1.25 0 0 0 4 13.25h4.6a5.75 5.75 0 1 0 5.65-4.75z"/><path d="M14.25 5.5V3M18.6 6.6l1.55-2"/><circle class="own-icon__in" cx="14.25" cy="14.25" r="2"/>',
        'nametag' => '<rect class="own-icon__tone" x="2.75" y="5" width="18.5" height="14" rx="2.5"/><circle class="own-icon__in" cx="8.25" cy="9.6" r="1.75"/><path class="own-icon__in" d="M5.25 16c.3-1.5 1.3-2.25 3-2.25s2.7.75 3 2.25M14.5 10.25h3.5M14.5 13.75h3.5"/>',
        'shirt' => '<path class="own-icon__tone" d="M8.75 3.75L3 6.75l1.75 4.5 2.5-.9v9.15a.75.75 0 0 0 .75.75h8a.75.75 0 0 0 .75-.75v-9.15l2.5.9L21 6.75l-5.75-3a3.25 3.25 0 0 1-6.5 0z"/>',
        'checkin' => '<rect class="own-icon__tone" x="4.5" y="4.75" width="15" height="16.5" rx="2.25" stroke="none"/><path d="M9 4.75H6.75A2.25 2.25 0 0 0 4.5 7v12a2.25 2.25 0 0 0 2.25 2.25h10.5A2.25 2.25 0 0 0 19.5 19V7a2.25 2.25 0 0 0-2.25-2.25H15"/><rect x="9" y="2.75" width="6" height="4" rx="1.5"/><path class="own-icon__in" d="M8.5 13.75l2.4 2.4 4.6-5.2"/>',
        'participants' => '<rect class="own-icon__tone" x="3.75" y="2.75" width="16.5" height="18.5" rx="2.25"/><circle class="own-icon__in" cx="8.6" cy="6.75" r=".65" fill="currentColor" stroke-width="1.3"/><circle class="own-icon__in" cx="8.6" cy="14.25" r=".65" fill="currentColor" stroke-width="1.3"/><path class="own-icon__in" d="M6.4 11.4c.3-1 1.1-1.4 2.2-1.4s1.9.4 2.2 1.4M6.4 18.9c.3-1 1.1-1.4 2.2-1.4s1.9.4 2.2 1.4M13.5 8.5h3.25M13.5 16h3.25"/>',
        'lent' => '<rect class="own-icon__tone" x="2.75" y="11" width="10.5" height="9.75" rx="1.75"/><path d="M8 9.25a4.5 4.5 0 0 1 4.5-4h8M17.25 2.4l3.25 2.85-3.25 2.85"/><path class="own-icon__in" d="M2.75 14.25h10.5"/>',
        'borrowed' => '<rect class="own-icon__tone" x="10.75" y="12.75" width="10.5" height="8.25" rx="1.75"/><path d="M3 3.75h8.25A4.75 4.75 0 0 1 16 8.5v1.3M12.9 6.9l3.1 2.9 3.1-2.9"/><path class="own-icon__in" d="M10.75 16h10.5"/>',
        'several' => '<path class="own-icon__tone" d="M5 11.5h14v7.25a2 2 0 0 1-2 2H7a2 2 0 0 1-2-2z"/><path d="M5 11.5L2.25 8.25M19 11.5l2.75-3.25M7.75 11.5V7.25a1 1 0 0 1 1-1h3.75a1 1 0 0 1 1 1v4.25M10.5 6.25V4a1 1 0 0 1 1-1h3.75a1 1 0 0 1 1 1v7.5"/>',
        'organization' => '<path d="M2.75 10.25L12 3.25l9.25 7"/><circle class="own-icon__tone" cx="12" cy="12" r="2.1"/><path class="own-icon__tone" d="M7.75 20.75c0-2.6 1.6-4.25 4.25-4.25s4.25 1.65 4.25 4.25z"/><circle cx="5.5" cy="14.1" r="1.5"/><circle cx="18.5" cy="14.1" r="1.5"/><path d="M2.75 20.75c0-1.75 1-2.85 2.75-2.85M21.25 20.75c0-1.75-1-2.85-2.75-2.85"/>',
        'public' => '<path class="own-icon__tone" d="M2.5 12C5 7.8 8.2 5.7 12 5.7s7 2.1 9.5 6.3c-2.5 4.2-5.7 6.3-9.5 6.3S5 16.2 2.5 12z"/><circle class="own-icon__in" cx="12" cy="12" r="3"/>',
        'shared' => '<path class="own-icon__tone" d="M14.28 14.84C13.12 15.44 11.86 15.75 10.5 15.75C7.15 15.75 4.4 13.9 2.25 10.25C4.4 6.6 7.15 4.75 10.5 4.75C13.85 4.75 16.6 6.6 18.75 10.25C18.62 10.47 18.48 10.69 18.35 10.9A3.5 3.5 0 0 0 14.28 14.84z" stroke="none"/><path d="M18.75 10.25C16.6 6.6 13.85 4.75 10.5 4.75S4.4 6.6 2.25 10.25c2.15 3.65 4.9 5.5 8.25 5.5.5 0 1-.04 1.5-.13"/><circle class="own-icon__in" cx="10.5" cy="10.25" r="2.4"/><circle class="own-icon__tone" cx="17.75" cy="14.35" r="2"/><path class="own-icon__tone" d="M13.25 21.5c0-1.95 1.65-3 4.5-3s4.5 1.05 4.5 3z"/>',
        'private' => '<path class="own-icon__tone" d="M4.25 10.5l1.65-5.25A2 2 0 0 1 8.35 3.9l2.95.75a3 3 0 0 0 1.4 0l2.95-.75a2 2 0 0 1 2.45 1.35l1.65 5.25z"/><path d="M2.25 10.5h19.5"/><circle class="own-icon__tone" cx="7" cy="17" r="3.5"/><circle class="own-icon__tone" cx="17" cy="17" r="3.5"/><path d="M10.5 17c.9-.75 2.1-.75 3 0"/>',
        'privatesmall' => '<path d="M4 10l1.4-4.8A3 3 0 0 1 9 3.1l2.2.6a3 3 0 0 0 1.6 0l2.2-.6a3 3 0 0 1 3.6 2.1L20 10z" fill="currentColor" stroke="none"/><path d="M2 10h20M10.25 17h3.5" stroke-width="2"/><circle cx="6.75" cy="17.25" r="3.5" stroke-width="2"/><circle cx="17.25" cy="17.25" r="3.5" stroke-width="2"/>',
        'voucher' => '<rect class="own-icon__tone" x="2.75" y="5.5" width="18.5" height="13" rx="2.25"/><path class="own-icon__in" d="M9.25 5.5v13M9.25 12.25c-2.9 0-4.05-1.2-3.8-2.6.35-1.9 3.1-1.7 3.8 2.6zM9.25 12.25c2.9 0 4.05-1.2 3.8-2.6-.35-1.9-3.1-1.7-3.8 2.6zM15.5 15.25H18"/>',
        'discount' => '<path class="own-icon__tone" d="M12 2.75l2.35 1.7h2.9l.9 2.75 2.35 1.7-.9 2.75.9 2.75-2.35 1.7-.9 2.75h-2.9L12 20.55l-2.35-1.7h-2.9l-.9-2.75-2.35-1.7.9-2.75-.9-2.75 2.35-1.7.9-2.75h2.9z"/><path class="own-icon__in" d="M9 14.65l6-6"/><circle class="own-icon__in" cx="9.4" cy="9.05" r="1" stroke-width="1.3"/><circle class="own-icon__in" cx="14.6" cy="14.25" r="1" stroke-width="1.3"/>',
        'security' => '<circle class="own-icon__tone" cx="8" cy="16" r="5.25"/><path d="M11.75 12.25l8.5-8.5M16 8l3 3M18.75 5.25l2 2"/><circle class="own-icon__in" cx="8" cy="16" r="1.25"/>',
        'token' => '<rect class="own-icon__tone" x="2.75" y="5.25" width="18.5" height="13.5" rx="2.25"/><circle class="own-icon__in" cx="8" cy="12" r="2.1"/><path class="own-icon__in" d="M10.1 12h7.4M14.4 12v2.25M17.5 12v1.75"/>',
        'memorability' => '<circle class="own-icon__tone" cx="12" cy="12" r="9.25" stroke="none"/><path d="M19.6 6.7A9.25 9.25 0 1 0 21.2 13M20 2.75V7h-4.25"/><path class="own-icon__in" d="M9.9 10.4a2.1 2.1 0 1 1 3.7 1.5L9.9 15.65h4.25"/>',
        'skillgap' => '<path class="own-icon__tone" d="M2.75 12c7.5 0 9.5-6.75 18.5-6.75v13.5c-9 0-11-6.75-18.5-6.75z" stroke="none"/><path d="M2.75 12c7.5 0 9.5-6.75 18.5-6.75M2.75 12c7.5 0 9.5 6.75 18.5 6.75"/><path class="own-icon__in" d="M18.25 9v6M16.5 10.5l1.75-1.75L20 10.5M16.5 13.5l1.75 1.75L20 13.5"/>',
        'predictable' => '<path class="own-icon__tone" d="M3 18.5c4.5 0 5.5-13 9-13s4.5 13 9 13z"/><path class="own-icon__in" d="M12 9.5v9"/>',
        'boxhelp' => '<path class="own-icon__tone" d="M4.5 9v9.5a2.25 2.25 0 0 0 2.25 2.25h10.5a2.25 2.25 0 0 0 2.25-2.25V9"/><rect class="own-icon__tone" x="2.75" y="4" width="18.5" height="5" rx="1.5"/><path class="own-icon__in" d="M4.5 18.25l4.25-4.5 3 3L13.5 15l6 3.25"/><circle class="own-icon__in" cx="15.5" cy="12.1" r=".9"/>',
        'unsolved' => '<circle cx="12" cy="12" r="9.25" stroke-dasharray="3.229 3.229"/>',
        'noedit' => '<path class="own-icon__tone" d="M10 10L15.75 4.25C16.65 3.35 18.1 3.35 19 4.25L19.75 5C20.65 5.9 20.65 7.35 19.75 8.25L14 14zM12.41 15.59L8.5 19.5L3.5 20.5L4.5 15.5L8.41 11.59z" stroke="none"/><path d="M10 10l5.75-5.75a2.3 2.3 0 0 1 3.25 0l.75.75a2.3 2.3 0 0 1 0 3.25L14 14M12 16l-3.5 3.5-5 1 1-5L8 12M4.5 4.5l15 15"/>',
        'signin' => '<path class="own-icon__tone" d="M9 7.75V5a2 2 0 0 1 2-2h7.75a2 2 0 0 1 2 2v14a2 2 0 0 1-2 2H11a2 2 0 0 1-2-2v-2.75z" stroke="none"/><path d="M9 7.75V5a2 2 0 0 1 2-2h7.75a2 2 0 0 1 2 2v14a2 2 0 0 1-2 2H11a2 2 0 0 1-2-2v-2.75M2.75 12H9"/><path class="own-icon__in" d="M9 12h6.75M12 8.25L15.75 12 12 15.75"/>',
        'lines' => '<path d="M4 6.5h16M4 12h16M4 17.5h16"/>',
        'eplus' => '<rect class="own-icon__tone" x="2.75" y="4.5" width="18.5" height="16.75" rx="2.5"/><path d="M7.5 2.5v4M16.5 2.5v4"/><path class="own-icon__in" d="M12 9.75v6.5M8.75 13h6.5"/>',
        'plus' => '<path d="M12 4.75v14.5M4.75 12h14.5"/>',
    ];

    public static function html(string $name, OwnIconLook $look, string $class = ''): string
    {
        $drawing = self::DRAWINGS[$name]
            ?? throw new InvalidArgumentException(sprintf('There is no own icon "%s" - the names are in docs/design-system/icons.md.', $name));

        return sprintf(
            '<i class="%s" aria-hidden="true">%s%s</svg></i>',
            htmlspecialchars(trim($class . ' ' . $look->cssClasses()), ENT_QUOTES | ENT_SUBSTITUTE),
            self::SVG,
            $drawing,
        );
    }

    /**
     * The drawing once for a page, for rows of which a list holds thousands: `<use href="#own-icon-brand"/>` (PickRow::sign())
     */
    public static function symbol(string $name): string
    {
        return str_replace(
            ['<svg width="1em" height="1em"', ' style="vertical-align:-.125em" focusable="false"'],
            ['<symbol id="own-icon-' . $name . '"', ''],
            self::SVG,
        ) . self::DRAWINGS[$name] . '</symbol>';
    }
}
