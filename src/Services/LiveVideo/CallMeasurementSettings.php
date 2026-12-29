<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\LiveVideo;

use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * The measuring page of the puzzlers' call (docs/features/feature_flags.md "ONLINE_CALL_MEASUREMENT"): on only with the
 * switch **and** live video configured. Off = every address of it is a 404.
 */
final readonly class CallMeasurementSettings
{
    public function __construct(
        #[Autowire(env: 'bool:ONLINE_CALL_MEASUREMENT')]
        private bool $switchedOn,
        private LiveVideoSettings $liveVideoSettings,
    ) {
    }

    public function isOn(): bool
    {
        return $this->switchedOn && $this->liveVideoSettings->isAvailable();
    }
}
