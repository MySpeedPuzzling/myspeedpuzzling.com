<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\Push;

use SpeedPuzzling\Web\Entity\PushDevice;
use SpeedPuzzling\Web\Query\GetConversations;
use SpeedPuzzling\Web\Query\GetNotifications;
use SpeedPuzzling\Web\Value\PushPlatform;

/**
 * The number on the iPhone's icon (docs/features/mobile-apps/push-notifications.md "The number on the icon"): unread
 * messages and news about the player, the two counts of the app's bar (NativeUnreadCountsController). Never the times of
 * people one follows. Counted when the push goes out, so what it tells about is in it and what was read since is not.
 *
 * Only for an app that can take the number away again: an older one would keep it for ever.
 */
readonly final class IconNumber
{
    /** The first version with the bridge component `icon-number` */
    public const string FIRST_APP_VERSION = '1.4.0';

    public function __construct(
        private GetConversations $getConversations,
        private GetNotifications $getNotifications,
    ) {
    }

    /**
     * @return null|int null = nothing is said about the icon, 0 takes the number away
     */
    public function for(PushDevice $device): null|int
    {
        if ($device->platform !== PushPlatform::Ios || self::isTakenAwayBy($device->appVersion) === false) {
            return null;
        }

        $playerId = $device->player->id->toString();

        // bellForReader(): a worker has no viewer whose blocks bellForPlayer() could read
        return $this->getConversations->countUnreadForPlayer($playerId) + $this->getNotifications->bellForReader($playerId)->aboutYou;
    }

    /**
     * Anything but plain numbers is a version we do not know
     */
    public static function isTakenAwayBy(string $appVersion): bool
    {
        return preg_match('/^\d+(\.\d+)+$/D', $appVersion) === 1
            && version_compare($appVersion, self::FIRST_APP_VERSION, '>=');
    }
}
