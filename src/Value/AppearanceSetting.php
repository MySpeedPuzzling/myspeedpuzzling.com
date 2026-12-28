<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value;

/**
 * What a person chose on this phone or in this browser; the words are the cookie's (AppearanceCookie), the form's and the
 * apps' (bridge component `appearance`)
 */
enum AppearanceSetting: string
{
    case Auto = 'auto';
    case Light = 'light';
    case Dark = 'dark';
}
