<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Message;

use SpeedPuzzling\Web\Services\MessengerMiddleware\SerializedByLock;
use SpeedPuzzling\Web\Value\PushEnvironment;
use SpeedPuzzling\Web\Value\PushPlatform;

/**
 * The app on this phone may push to the signed-in player (docs/features/mobile-apps/push-notifications.md): sent by the
 * `push` bridge component after the OS said yes, and again whenever the token changed. Two pages of one phone can register
 * at the same moment: serialized per installation, the second one finds the row the first one committed.
 */
readonly final class RegisterPushDevice implements SerializedByLock
{
    public function __construct(
        public string $playerId,
        public string $installationId,
        public PushPlatform $platform,
        public string $token,
        public PushEnvironment $environment,
        public string $appVersion,
    ) {
    }

    public function lockKey(): string
    {
        return 'push_device_' . $this->installationId;
    }
}
