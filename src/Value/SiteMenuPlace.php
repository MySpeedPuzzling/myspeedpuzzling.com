<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value;

/**
 * A menu of the site's own pages: More in the computer's top bar (desk_bar/_words.html.twig) and the apps' menu under the
 * page (native/side_menu.html.twig).
 */
enum SiteMenuPlace: string
{
    case Desk = 'desk';
    case Phone = 'phone';
}
