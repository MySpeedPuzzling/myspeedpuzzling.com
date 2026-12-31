<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value;

/**
 * One card on its way to one phone
 */
final readonly class LiveCardDelivery
{
    public function __construct(
        #[\SensitiveParameter]
        public string $token,
        public PushEnvironment $environment,
        public LiveCardPush $push,
    ) {
    }
}
