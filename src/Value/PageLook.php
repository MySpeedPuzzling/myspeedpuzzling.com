<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value;

/**
 * How one answer is drawn (Services\PageAppearance): without the dark sheet, with it when the device is dark, or always
 * with it
 */
enum PageLook
{
    case Light;
    case Automatic;
    case Dark;
}
