<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value;

/**
 * Which way a photo of the player's own copy moves among the item's photos (MoveCopyPhoto)
 */
enum CopyPhotoMove: string
{
    case Left = 'left';
    case Right = 'right';
}
