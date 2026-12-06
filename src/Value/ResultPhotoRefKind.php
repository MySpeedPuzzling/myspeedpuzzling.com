<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value;

/**
 * What a ResultPhotoRef points at
 */
enum ResultPhotoRefKind: string
{
    case Form = 'form';
    case Upload = 'upload';
    case Stored = 'stored';
}
