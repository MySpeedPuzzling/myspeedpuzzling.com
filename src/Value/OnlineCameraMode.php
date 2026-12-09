<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value;

/**
 * How participants of an online round take part (docs/features/online-competitions/join-link.md D3, §3.1):
 * - required: the camera on the puzzle - consent, photos, the finish burst (every round enabled before 2026-12-09)
 * - none: the simple timer - one remote clock and a Finished tap, no camera, no photos
 */
enum OnlineCameraMode: string
{
    case Required = 'required';
    case None = 'none';
}
