<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\LiveVideo;

use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Whether organisers may choose that participants see each other while they puzzle (docs/features/feature_flags.md
 * "ONLINE_CALLS_WHILE_PUZZLING"). Off = the setting is nowhere to be seen; what a round has stored stays.
 */
final readonly class CallsWhilePuzzlingSettings
{
    public function __construct(
        #[Autowire(env: 'bool:ONLINE_CALLS_WHILE_PUZZLING')]
        private bool $switchedOn,
        private LiveVideoSettings $liveVideoSettings,
    ) {
    }

    public function isOffered(): bool
    {
        return $this->switchedOn && $this->liveVideoSettings->isAvailable();
    }
}
