<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\LiveVideo;

use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Voices before pictures on a participant's page (docs/features/feature_flags.md "ONLINE_VOICES_FIRST",
 * assets/online/voices_first.js). Off = the page keeps every picture, as before.
 */
final readonly class VoicesFirstSettings
{
    public function __construct(
        #[Autowire(env: 'bool:ONLINE_VOICES_FIRST')]
        private bool $switchedOn,
    ) {
    }

    public function isOn(): bool
    {
        return $this->switchedOn;
    }
}
