<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value;

/**
 * A reaction on a result (docs/features/home-feed/phase-3-reactions-share.md): applause. "Want it" was removed after the
 * feedback round (2026-12-09) - its old `want` rows wait for the release-2 cleanup (docs/TODO.md "Applause"); every
 * reader filters `kind = 'applause'`, so they are never hydrated.
 */
enum ReactionKind: string
{
    case Applause = 'applause';
}
