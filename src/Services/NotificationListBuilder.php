<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services;

use SpeedPuzzling\Web\Results\NotificationFold;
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

    /**
     * @param array<PlayerNotification> $notifications as GetNotifications::forPlayer() picked them for the same look
     * @param null|PlayerNotification $before the last one of the page before
     * @return list<NotificationListSection>
     */
    public static function build(array $notifications, NotificationLook $look, null|PlayerNotification $before = null): array
    {
        $bySection = [];

        foreach ($notifications as $notification) {
            $bySection[self::sectionOf($notification, $look)->value][] = $notification;
        }

        $continues = $before === null ? null : self::sectionOf($before, $look);
        $sections = [];

        foreach (NotificationSection::cases() as $section) {
            $groups = self::fold($bySection[$section->value] ?? [], $look);

            if ($groups === []) {
                continue;
            }

            $sections[] = new NotificationListSection(
                $section,
                $groups,
                hasNew: array_any($groups, static fn (NotificationGroup $group): bool => $group->countNew($look) > 0),
                continued: $section === $continues,
            );
        }

        return $sections;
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
                $new += $group->countNew($look);
            }
        }

        return $new;
    }

    private static function sectionOf(PlayerNotification $notification, NotificationLook $look): NotificationSection
    {
        return $look->sectionOf($notification->isFollowedFinish(), $notification->readAt, $notification->notifiedAt);
    }

    /**
     * The folds among the shown rows, for GetNotifications::peopleOfFolds()
     *
     * @param list<NotificationListSection> $sections
     * @return array<string, list<string>>
     */
    public static function folds(array $sections): array
    {
        $folds = [];

        foreach ($sections as $section) {
            foreach ($section->groups as $group) {
                if ($group->fold !== null) {
                    $folds[$group->fold->key] = $group->fold->ids;
                }
            }
        }

        return $folds;
    }

    /**
     * @param list<PlayerNotification> $notifications of one section, in the order they were picked
     * @return list<NotificationGroup>
     */
    private static function fold(array $notifications, NotificationLook $look): array
    {
        $groups = [];

        foreach ($notifications as $index => $notification) {
            $groups[self::foldKey($notification, $look) ?? 'alone-' . $index][$index] = $notification;
        }

        $rows = [];

        // A row stands where its newest notification does
        foreach ($groups as $group) {
            $fold = self::foldOf(array_values($group));

            if (count($group) >= ($fold === null ? self::FOLD_FROM : 2)) {
                $rows[array_key_first($group)] = new NotificationGroup(array_values($group), $fold);

                continue;
            }

            foreach ($group as $index => $notification) {
                $rows[$index] = new NotificationGroup([$notification]);
            }
        }

        ksort($rows);

        return array_values($rows);
    }

    /**
     * How big the fold is in the database: its newest row brought the numbers of all of it
     *
     * @param non-empty-list<PlayerNotification> $group
     */
    private static function foldOf(array $group): null|NotificationFold
    {
        $place = $group[0]->place;

        return $place->fold === null ? null : new NotificationFold($place->fold, $place->size, $place->new, $place->ids);
    }

    /**
     * Applause and "faster than you" as the query gave them their place: the reader has solved those puzzles, so their names are no
     * secret to them. Of followed puzzlers one alone, one of their days: never a Hidden Puzzler (a folded row would say that several
     * are the same person) nor a puzzle kept secret (the folded row names its puzzles)
     */
    private static function foldKey(PlayerNotification $notification, NotificationLook $look): null|string
    {
        if ($notification->place->fold !== null) {
            return $notification->place->fold;
        }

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
