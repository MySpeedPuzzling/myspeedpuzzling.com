<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Entity;

use PHPUnit\Framework\TestCase;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Entity\FeedSettings;
use SpeedPuzzling\Web\Entity\Player;
use SpeedPuzzling\Web\Tests\TestClock;
use SpeedPuzzling\Web\Value\FeedCardKind;
use SpeedPuzzling\Web\Value\FeedFinishesFrom;
use SpeedPuzzling\Web\Value\FeedPieceBucket;

/**
 * Customize feed's Reset (docs/features/home-feed/phase-5-puzzle-qa.md D-reset): it puts the feed back to its defaults
 * but never turns bell rows and pushes back on that the player switched off - the kinds that are also a notification
 * switch ("Someone was faster than you" = beat_your_time, being asked = questions) keep their stored value.
 */
final class FeedSettingsTest extends TestCase
{
    public function testOnlyBeatYourTimeAndQuestionsAreNotificationSwitches(): void
    {
        // A new kind that writes bell rows or pushes must be added here AND kept by reset() - this list fails first
        $switches = array_values(array_filter(
            FeedCardKind::cases(),
            static fn (FeedCardKind $kind): bool => $kind->isNotificationSwitch(),
        ));

        self::assertSame([FeedCardKind::BeatYourTime, FeedCardKind::Questions], $switches);
    }

    public function testResetKeepsTheNotificationSwitchesTheyWereSwitchedOff(): void
    {
        $settings = $this->settings();
        foreach (FeedCardKind::cases() as $kind) {
            $settings->switchKind($kind, false, TestClock::now());
        }
        $settings->changeFinishesFrom(FeedFinishesFrom::Following, TestClock::now());
        $settings->changePieceBuckets([FeedPieceBucket::cases()[0]], TestClock::now());
        $version = $settings->settingsVersion;

        $settings->reset(TestClock::now());

        // "Someone was faster than you" stays off - the bug: reset turned its bell rows and pushes back on
        self::assertFalse($settings->isKindOn(FeedCardKind::BeatYourTime, false));
        self::assertFalse($settings->isKindOn(FeedCardKind::Questions, false));
        self::assertSame(['beat_your_time' => false, 'questions' => false], $settings->kinds);

        // Everything else is back at its default
        foreach (FeedCardKind::cases() as $kind) {
            if ($kind->isNotificationSwitch() === false) {
                self::assertTrue($settings->isKindOn($kind, false), $kind->value);
            }
        }
        self::assertSame(FeedFinishesFrom::Everyone, $settings->finishesFrom);
        self::assertNull($settings->pieceBuckets);
        self::assertSame($version + 1, $settings->settingsVersion);
    }

    public function testResetKeepsASwitchTurnedOnAndLeavesAnUntouchedOneAtItsDefault(): void
    {
        // A player who opted out of rankings turned Beat your time on (its default is off for them): reset keeps it on
        $settings = $this->settings();
        $settings->switchKind(FeedCardKind::BeatYourTime, true, TestClock::now());
        $settings->switchKind(FeedCardKind::Photos, false, TestClock::now());

        $settings->reset(TestClock::now());

        self::assertTrue($settings->isKindOn(FeedCardKind::BeatYourTime, true));
        self::assertTrue($settings->isKindOn(FeedCardKind::Photos, false));
        // Questions was never touched: no stored value, still its default
        self::assertSame(['beat_your_time' => true], $settings->kinds);
        self::assertTrue($settings->isKindOn(FeedCardKind::Questions, false));
    }

    private function settings(): FeedSettings
    {
        return new FeedSettings(new Player(Uuid::uuid7(), 'FEED01', null, 'Feed', TestClock::now()), TestClock::now());
    }
}
