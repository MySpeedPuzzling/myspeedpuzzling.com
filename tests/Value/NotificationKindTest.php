<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Value;

use PHPUnit\Framework\TestCase;
use SpeedPuzzling\Web\FormType\MessagingSettingsFormType;
use SpeedPuzzling\Web\Value\NotificationKind;
use SpeedPuzzling\Web\Value\NotificationTopic;
use SpeedPuzzling\Web\Value\PushCategory;

/**
 * Settings → Notifications (docs/features/notifications.md "Settings"): everything a player can be told about has one place
 * in the topics. A switch that is forgotten here could never be turned off.
 */
final class NotificationKindTest extends TestCase
{
    public function testEveryPhoneSwitchStandsInOneTopic(): void
    {
        self::assertEqualsCanonicalizing(PushCategory::cases(), NotificationKind::pushCategories(NotificationKind::cases()));
    }

    public function testEverySwitchOfTheBellAndTheEmailsStandsInOneTopic(): void
    {
        self::assertEqualsCanonicalizing(
            // Who may write to the player, and invite them to a stopwatch, is no notification: Settings → Privacy
            array_values(array_diff(MessagingSettingsFormType::allFields(), ['allowDirectMessages', 'allowStopwatchInvitations'])),
            NotificationKind::fieldsOf(NotificationKind::cases()),
        );
    }

    public function testWhatIsOffByDefaultStandsLastInItsTopic(): void
    {
        foreach (NotificationTopic::cases() as $topic) {
            $kinds = array_filter(NotificationKind::cases(), static fn (NotificationKind $kind): bool => $kind->topic() === $topic);
            self::assertNotSame([], $kinds, $topic->value);
            $isOff = false;

            foreach ($kinds as $kind) {
                $isOn = $kind->push()?->enabledByDefault() ?? true;
                self::assertFalse($isOff && $isOn, $kind->value . ' is on by default and stands below one that is not');
                $isOff = !$isOn;
            }
        }
    }

    public function testThePhoneWaitsForTheBellOnlyWhereOneSwitchDecides(): void
    {
        self::assertSame(
            [NotificationKind::WishlistOffers, NotificationKind::Faster, NotificationKind::Followed, NotificationKind::Reactions, NotificationKind::MonthReady, NotificationKind::YearAgo],
            array_values(array_filter(NotificationKind::cases(), static fn (NotificationKind $kind): bool => $kind->phoneNeedsBell())),
        );
    }
}
