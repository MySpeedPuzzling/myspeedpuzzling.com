<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value;

/**
 * The card a result's share sheet opens on (docs/features/home-feed/phase-3-reactions-share.md "The share sheet", Jan
 * 2026-12-11): Square first; the sheet remembers the player's last choice in a cookie of this device (written by
 * result_share_controller.js, read by the server so the sheet opens on it - no swap after the first paint). Story only
 * while the result offers one.
 */
enum ResultShareFormat: string
{
    case Square = 'square';
    case Story = 'story';

    public const string COOKIE = 'msp_share_format';

    public static function remembered(string $cookie, bool $storyOffered): self
    {
        $format = self::tryFrom($cookie) ?? self::Square;

        return $format === self::Story && $storyOffered === false ? self::Square : $format;
    }
}
