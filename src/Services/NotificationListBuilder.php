<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services;

use SpeedPuzzling\Web\Results\NotificationGroup;
use SpeedPuzzling\Web\Results\NotificationListSection;
use SpeedPuzzling\Web\Results\PlayerNotification;
use SpeedPuzzling\Web\Value\NotificationLook;
use SpeedPuzzling\Web\Value\NotificationSection;

/**
 * The notifications list as the reader sees it (docs/features/notifications.md "The headings", "Folding"): the picked
 * rows under their headings, one puzzler's finishes of one day folded into one row from FOLD_FROM on.
 */
final class NotificationListBuilder
{
    /** Three or more: 39 % fewer rows on production, and two finishes keep their own applause in sight (Jan 2026-12-17) */
    public const int FOLD_FROM = 3;

    /** Rows of a short list (the dropdown) kept for new finishes: the bell's dot must never open a list without one */
    private const int ROWS_FOR_NEW_FINISHES = 3;

    /**
     * @param array<PlayerNotification> $notifications as GetNotifications::forPlayer() picked them for the same look
     * @param null|PlayerNotification $before the last one of the page before
     * @param null|int $rows at most so many rows, a folded one counts once
     * @return list<NotificationListSection>
     */
    public static function build(array $notifications, NotificationLook $look, null|PlayerNotification $before = null, null|int $rows = null): array
    {
        $bySection = [];

        foreach ($notifications as $notification) {
            $bySection[self::sectionOf($notification, $look)->value][] = $notification;
        }

        $continues = $before === null ? null : self::sectionOf($before, $look);
        $left = $rows ?? PHP_INT_MAX;
        $sections = [];

        foreach (NotificationSection::cases() as $section) {
            $groups = self::fold($bySection[$section->value] ?? [], $look);

            if ($section === NotificationSection::ForYou && $rows !== null) {
                $finishes = count(self::fold($bySection[NotificationSection::NewFinishes->value] ?? [], $look));
                $groups = self::withoutTheOldestSeen($groups, $look, $rows - min($finishes, self::ROWS_FOR_NEW_FINISHES));
            }

            $groups = array_slice($groups, 0, $left);

            if ($groups === []) {
                continue;
            }

            $left -= count($groups);
            $sections[] = new NotificationListSection(
                $section,
                $groups,
                hasNew: array_any($groups, static fn (NotificationGroup $group): bool => $look->isNew($group->first->readAt)),
                continued: $section === $continues,
            );
        }

        return $sections;
    }

    /**
     * Today's news about the reader that was seen before gives way to new finishes; what is new never does
     *
     * @param list<NotificationGroup> $groups
     * @return list<NotificationGroup>
     */
    private static function withoutTheOldestSeen(array $groups, NotificationLook $look, int $rows): array
    {
        for ($i = count($groups) - 1; $i >= 0 && count($groups) > $rows; $i--) {
            if ($look->isNew($groups[$i]->first->readAt) === false) {
                array_splice($groups, $i, 1);
            }
        }

        return $groups;
    }

    /**
     * How many of the shown ones are new - a folded row counts all of its finishes
     *
     * @param list<NotificationListSection> $sections
     */
    public static function countNew(array $sections, NotificationLook $look): int
    {
        $new = 0;

        foreach ($sections as $section) {
            foreach ($section->groups as $group) {
                foreach ($group->notifications as $notification) {
                    $new += $look->isNew($notification->readAt) ? 1 : 0;
                }
            }
        }

        return $new;
    }

    private static function sectionOf(PlayerNotification $notification, NotificationLook $look): NotificationSection
    {
        return $look->sectionOf($notification->isFollowedFinish(), $notification->readAt, $notification->notifiedAt);
    }

    /**
     * @param list<PlayerNotification> $notifications of one section
     * @return list<NotificationGroup>
     */
    private static function fold(array $notifications, NotificationLook $look): array
    {
        $groups = [];

        foreach ($notifications as $notification) {
            $key = self::foldKey($notification, $look) ?? 'alone-' . count($groups);
            $groups[$key][] = $notification;
        }

        $rows = [];

        foreach ($groups as $group) {
            if (count($group) >= self::FOLD_FROM) {
                $rows[] = new NotificationGroup($group);

                continue;
            }

            foreach ($group as $notification) {
                $rows[] = new NotificationGroup([$notification]);
            }
        }

        // Two finishes of one puzzler stay where their time puts them
        usort($rows, static fn (NotificationGroup $a, NotificationGroup $b): int => $b->first->notifiedAt <=> $a->first->notifiedAt);

        return $rows;
    }

    /**
     * One puzzler alone, one of their days. Never a Hidden Puzzler (a folded row would say that several are the same
     * person) nor a puzzle kept secret (the folded row names its puzzles)
     */
    private static function foldKey(PlayerNotification $notification, NotificationLook $look): null|string
    {
        if (
            $notification->isFollowedFinish() === false
            || $notification->players !== null
            || $notification->targetPlayerId === null
            || $notification->targetPlayerIsPrivate
            || $notification->puzzleIsSecret
        ) {
            return null;
        }

        return $notification->targetPlayerId . ' ' . $look->dayOf($notification->notifiedAt);
    }
}
