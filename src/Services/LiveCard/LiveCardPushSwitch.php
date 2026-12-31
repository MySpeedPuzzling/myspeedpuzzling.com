<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\LiveCard;

use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * The operators' switch of our pushes to the lock screen cards (env LIVE_CARD_PUSHES, docs/features/feature_flags.md). Off:
 * phones still register their cards and the page still tells its own app, only changes made elsewhere are not told.
 */
final readonly class LiveCardPushSwitch
{
    public function __construct(
        #[Autowire('%env(bool:LIVE_CARD_PUSHES)%')]
        public bool $isOn,
    ) {
    }
}
