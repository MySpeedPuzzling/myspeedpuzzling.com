<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results;

use SpeedPuzzling\Web\FormData\MessagingSettingsFormData;
use SpeedPuzzling\Web\Value\ContentDigestFrequency;
use SpeedPuzzling\Web\Value\FeatureRequestEmails;
use SpeedPuzzling\Web\Value\LockScreenSwitch;
use SpeedPuzzling\Web\Value\NotificationKind;
use SpeedPuzzling\Web\Value\NotificationTopic;
use SpeedPuzzling\Web\Value\NotificationWay;

/**
 * One topic on the first page of Settings → Notifications: which ways something of it takes to the player now. No way =
 * the topic is off.
 */
readonly final class NotificationTopicOverview
{
    /**
     * @param list<NotificationWay> $ways
     */
    private function __construct(
        public NotificationTopic $topic,
        public array $ways,
        // Reactions and comments are named in the line under "Your puzzling" - not to somebody who switched them off
        public bool $hidesReactionsOrComments,
        // The line under "On the lock screen" names the competitions only while there are cards of them
        public bool $hasCompetitionCards,
    ) {
    }

    /**
     * @param list<NotificationKind> $kinds the ones shown to the player
     * @param array<string, bool> $push PushCategory value => on
     * @return list<self> the topics that have something in them
     */
    public static function all(array $kinds, MessagingSettingsFormData $stored, array $push, LockScreenSettings $lockScreen = new LockScreenSettings()): array
    {
        $overviews = [];

        foreach (NotificationTopic::cases() as $topic) {
            $ofTopic = array_values(array_filter($kinds, static fn (NotificationKind $kind): bool => $kind->topic() === $topic));

            if ($ofTopic === []) {
                continue;
            }

            $overviews[] = new self(
                $topic,
                array_values(array_filter(
                    NotificationWay::cases(),
                    static fn (NotificationWay $way): bool => array_any($ofTopic, static fn (NotificationKind $kind): bool => self::takes($kind, $way, $stored, $push, $lockScreen)),
                )),
                $topic === NotificationTopic::Puzzling
                    && (!in_array(NotificationKind::Reactions, $kinds, true) || !in_array(NotificationKind::Comments, $kinds, true)),
                in_array(NotificationKind::LockScreenCompetitions, $ofTopic, true),
            );
        }

        return $overviews;
    }

    /**
     * @param array<string, bool> $push
     */
    private static function takes(NotificationKind $kind, NotificationWay $way, MessagingSettingsFormData $stored, array $push, LockScreenSettings $lockScreen): bool
    {
        if ($kind->lockScreen() !== null) {
            // The best time stands on the stopwatch's card: alone it shows nothing
            return $way === NotificationWay::Phone && $kind->lockScreen() !== LockScreenSwitch::BestTime && $lockScreen->isOn($kind->lockScreen());
        }

        $inBell = $kind->isAlwaysInBell() || array_any($kind->bellFields(), static fn (string $field): bool => self::isOn($stored, $field));

        $category = $kind->push();

        return match ($way) {
            NotificationWay::Bell => $inBell,
            NotificationWay::Phone => $inBell && $category !== null && ($push[$category->value] ?? false),
            NotificationWay::Email => array_any($kind->emailFields(), static fn (string $field): bool => self::isOn($stored, $field)),
        };
    }

    private static function isOn(MessagingSettingsFormData $stored, string $field): bool
    {
        return match ($field) {
            'notifyFollowedTimes' => $stored->notifyFollowedTimes,
            'notifyFaster' => $stored->notifyFaster,
            'notifyWishlistOffers' => $stored->notifyWishlistOffers,
            'notifyMonthReady' => $stored->notifyMonthReady,
            'notifyYearAgo' => $stored->notifyYearAgo,
            'notifyReactions' => $stored->notifyReactions,
            'notifyComments' => $stored->notifyComments,
            'notifyCommentReplies' => $stored->notifyCommentReplies,
            'askMeQuestions' => $stored->askMeQuestions,
            'notifyQuestionAnswers' => $stored->notifyQuestionAnswers,
            'emailNotificationsEnabled' => $stored->emailNotificationsEnabled,
            'partnerFinderEmails' => $stored->partnerFinderEmails,
            'borrowRequestEmails' => $stored->borrowRequestEmails,
            'listingRequestEmails' => $stored->listingRequestEmails,
            'resultEmailsEnabled' => $stored->resultEmailsEnabled,
            'importEmails' => $stored->importEmails,
            'newsletterEnabled' => $stored->newsletterEnabled,
            'contentDigestFrequency' => $stored->contentDigestFrequency !== ContentDigestFrequency::Off,
            'featureRequestEmails' => $stored->featureRequestEmails !== FeatureRequestEmails::None,
            // How often, not whether
            default => false,
        };
    }
}
