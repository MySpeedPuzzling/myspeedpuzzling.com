<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\AnnouncementModals;

use DateTimeImmutable;
use DateTimeZone;
use SpeedPuzzling\Web\Results\PlayerProfile;
use SpeedPuzzling\Web\Value\AnnouncementModal;

/**
 * "Merry Christmas, puzzlers!" with a thank you and a word about the new design arriving piece by piece (Jan
 * 2026-12-24), for every signed-in player, members too.
 *
 * Only this Christmas, so the dates carry the year: the text is about the redesign of December 2026. The end is
 * 26 December everywhere on Earth. Not for somebody who registered in the last 3 days: they never saw the old design,
 * and the pause after this modal would hold back their free trial offer.
 */
readonly final class Christmas2026AnnouncementRule implements AnnouncementModalRule
{
    public const string FROM = '2026-12-24 00:00:00';
    public const string UNTIL = '2026-12-27 12:00:00';
    public const int MINIMUM_ACCOUNT_AGE_DAYS = 3;

    public function modal(): AnnouncementModal
    {
        return AnnouncementModal::Christmas2026;
    }

    public function isEligible(PlayerProfile $viewer, DateTimeImmutable $now): bool
    {
        if ($viewer->registeredAt !== null && $viewer->registeredAt > $now->modify('-' . self::MINIMUM_ACCOUNT_AGE_DAYS . ' days')) {
            return false;
        }

        $utc = new DateTimeZone('UTC');

        return $now >= new DateTimeImmutable(self::FROM, $utc) && $now < new DateTimeImmutable(self::UNTIL, $utc);
    }
}
