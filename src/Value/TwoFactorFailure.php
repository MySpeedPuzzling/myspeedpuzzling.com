<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value;

enum TwoFactorFailure: string
{
    case Empty = 'two_factor.error.empty';
    case Wrong = 'two_factor.error.wrong';
    case TooMany = 'two_factor.error.too_many';
}
