<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results;

use DateTimeImmutable;
use SpeedPuzzling\Web\Value\Platform;

/**
 * The headline numbers of one app on /admin/apps, each counted from `since` (the later of the period's first day and
 * the app's launch day) - before its launch day an app has only testers.
 */
readonly final class AppPlatformSummary
{
    public function __construct(
        public Platform $platform,
        /** The day the app became public in its store, null = not yet */
        public null|DateTimeImmutable $publicSince,
        /** Null = the app is not public yet, nothing is counted */
        public null|DateTimeImmutable $since,
        /** Distinct players signed in to the app on at least one day (our logs) */
        public int $users,
        /** Players signed in to the app on the last whole UTC day, null when that day is before `since` */
        public null|int $usersYesterday,
        /** Players whose first signed-in day in any app was in this one (our logs) */
        public int $newPlayers,
        /** Of those, accounts younger than a day (AppUserType::NewPlayer) */
        public int $newAccounts,
        /** First-time installs as the store reports them, null = no report for these days yet */
        public null|int $storeInstalls,
        /** The last day the store has reported so far, whatever the period */
        public null|DateTimeImmutable $lastStoreDay,
    ) {
    }

    public function device(): string
    {
        return $this->platform->value . '_app';
    }
}
