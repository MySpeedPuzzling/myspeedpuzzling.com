<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Results;

use PHPUnit\Framework\TestCase;
use SpeedPuzzling\Web\FormData\MessagingSettingsFormData;
use SpeedPuzzling\Web\Results\LockScreenSettings;
use SpeedPuzzling\Web\Results\NotificationTopicOverview;
use SpeedPuzzling\Web\Value\ContentDigestFrequency;
use SpeedPuzzling\Web\Value\FeatureRequestEmails;
use SpeedPuzzling\Web\Value\NotificationKind;
use SpeedPuzzling\Web\Value\NotificationWay;
use SpeedPuzzling\Web\Value\PushCategory;

/**
 * The first page of Settings → Notifications says for each topic where something of it arrives now
 * (docs/features/notifications.md "Settings")
 */
final class NotificationTopicOverviewTest extends TestCase
{
    /**
     * @param list<NotificationKind> $kinds
     * @param list<PushCategory> $pushOn
     * @return array<string, list<string>> topic => ways
     */
    private static function ways(array $kinds, MessagingSettingsFormData $stored, array $pushOn): array
    {
        $push = [];

        foreach (PushCategory::cases() as $category) {
            $push[$category->value] = in_array($category, $pushOn, true);
        }

        $ways = [];

        foreach (NotificationTopicOverview::all($kinds, $stored, $push) as $overview) {
            $ways[$overview->topic->value] = array_map(static fn (NotificationWay $way): string => $way->value, $overview->ways);
        }

        return $ways;
    }

    public function testEverythingIsOnAtTheStart(): void
    {
        self::assertSame([
            'events' => ['bell', 'phone', 'email'],
            'puzzlers' => ['bell', 'phone', 'email'],
            'puzzling' => ['bell', 'phone', 'email'],
            'puzzles' => ['bell', 'phone'],
            'news' => ['email'],
            'lock-screen' => ['phone'],
        ], self::ways(NotificationKind::cases(), new MessagingSettingsFormData(), PushCategory::cases()));
    }

    public function testAWayIsGoneOnceNothingOfTheTopicTakesIt(): void
    {
        $stored = new MessagingSettingsFormData();
        $stored->newsletterEnabled = false;
        $stored->featureRequestEmails = FeatureRequestEmails::None;
        $stored->resultEmailsEnabled = false;
        $stored->importEmails = false;
        $stored->contentDigestFrequency = ContentDigestFrequency::Off;
        // How often is no answer to whether
        $stored->emailNotificationsEnabled = false;
        $stored->partnerFinderEmails = false;
        $stored->borrowRequestEmails = false;
        $stored->listingRequestEmails = false;

        self::assertSame([
            'events' => ['bell'],
            'puzzlers' => ['bell'],
            'puzzling' => ['bell'],
            'puzzles' => ['bell', 'phone'],
            // Nothing: the page says "Off"
            'news' => [],
            // No push: a switch of its own
            'lock-screen' => ['phone'],
        ], self::ways(NotificationKind::cases(), $stored, [PushCategory::Catalogue]));
    }

    public function testTheLockScreenIsOffWithoutTheStopwatch(): void
    {
        $kinds = [NotificationKind::LockScreenStopwatch, NotificationKind::LockScreenBestTime];
        $ways = static function (LockScreenSettings $lockScreen) use (&$kinds): array {
            return NotificationTopicOverview::all($kinds, new MessagingSettingsFormData(), [], $lockScreen)[0]->ways;
        };

        self::assertSame([NotificationWay::Phone], $ways(new LockScreenSettings()));
        self::assertSame([NotificationWay::Phone], $ways(new LockScreenSettings(['best_time' => false])));
        // The best time stands on the stopwatch's card
        self::assertSame([], $ways(new LockScreenSettings(['stopwatch' => false])));

        // A round has a card of its own, once there are such cards
        $kinds[] = NotificationKind::LockScreenCompetitions;
        self::assertSame([NotificationWay::Phone], $ways(new LockScreenSettings(['stopwatch' => false])));
        self::assertSame([], $ways(new LockScreenSettings(['stopwatch' => false, 'competitions' => false])));
    }

    public function testWhatIsOffInTheBellDoesNotReachThePhone(): void
    {
        $stored = new MessagingSettingsFormData();
        $stored->notifyReactions = false;
        $kinds = [NotificationKind::Reactions];

        self::assertSame(['puzzling' => []], self::ways($kinds, $stored, [PushCategory::Reactions]));

        $stored->notifyReactions = true;
        self::assertSame(['puzzling' => ['bell', 'phone']], self::ways($kinds, $stored, [PushCategory::Reactions]));
        self::assertSame(['puzzling' => ['bell']], self::ways($kinds, $stored, []));
    }

    public function testReactionsAndCommentsAreNotNamedToWhoSwitchedThemOff(): void
    {
        /** @param list<NotificationKind> $kinds */
        $hides = static fn (array $kinds): array => array_map(
            static fn (NotificationTopicOverview $overview): bool => $overview->hidesReactionsOrComments,
            NotificationTopicOverview::all($kinds, new MessagingSettingsFormData(), []),
        );

        self::assertSame([false, false, false, false, false, false], $hides(NotificationKind::cases()));
        self::assertSame([false, false, true, false, false, false], $hides(array_values(array_filter(
            NotificationKind::cases(),
            static fn (NotificationKind $kind): bool => $kind !== NotificationKind::Comments,
        ))));
    }
}
