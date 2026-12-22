<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value;

/**
 * How far a picture is turned, in degrees clockwise ("Turn the current picture" in "Suggest a change",
 * docs/features/puzzle-approvals.md).
 */
enum PictureTurn: int
{
    case Right = 90;
    case UpsideDown = 180;
    case Left = 270;

    /**
     * What the form's hidden field says - nothing, a full circle or anything else is no turn.
     */
    public static function fromForm(null|string $degrees): null|self
    {
        return is_numeric($degrees) ? self::tryFrom((int) $degrees) : null;
    }
}
