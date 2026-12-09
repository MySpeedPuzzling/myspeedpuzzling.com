<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value;

/**
 * How a Finished tap of an online round becomes the official result (docs/features/online-competitions/join-link.md D4,
 * §3.2):
 * - review: the organiser confirms it in the review (every round enabled before 2026-12-09)
 * - automatic: the tap is confirmed by itself once its undo window has passed; the organiser can still correct it
 */
enum OnlineConfirmation: string
{
    case Review = 'review';
    case Automatic = 'automatic';
}
