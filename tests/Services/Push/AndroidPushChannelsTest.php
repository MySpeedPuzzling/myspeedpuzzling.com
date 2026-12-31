<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Services\Push;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use SpeedPuzzling\Web\Services\Push\FcmClient;
use SpeedPuzzling\Web\Value\PushCategory;
use SpeedPuzzling\Web\Value\PushMessage;

/**
 * FcmClient names the Android notification channel by the push's category (`channel_id`), and the Android app creates
 * one channel per category (PushNotifications.kt, docs/features/mobile-apps/push-notifications.md). A category the app
 * does not know falls into the manifest's default channel - `messages`, heads-up and muted only together with chat -
 * which is how `questions` pushes landed there until the app got its channel. So every PushCategory needs its channel,
 * its name and its description in every app locale - or borrows one (PushCategory::androidChannel()).
 */
final class AndroidPushChannelsTest extends TestCase
{
    private const string ANDROID = __DIR__ . '/../../../android/app/src/main';

    private const array LOCALES = ['', '-cs', '-de', '-es', '-fr', '-ja'];

    /**
     * @return iterable<string, array{PushCategory}>
     */
    public static function categories(): iterable
    {
        foreach (PushCategory::cases() as $category) {
            yield $category->value => [$category];
        }
    }

    #[DataProvider('categories')]
    public function testTheAndroidChannelIsTheCategory(PushCategory $category): void
    {
        $message = FcmClient::message('token', new PushMessage($category, 'Title', 'Body', '/en/notifications', 'thread'), 60);

        $android = $message['android'];
        self::assertIsArray($android);
        $notification = $android['notification'];
        self::assertIsArray($notification);
        self::assertSame($category->androidChannel(), $notification['channel_id']);
    }

    /**
     * Without a channel of its own in the apps in use, a kind rides in the one of the news it is closest to
     */
    public function testAKindWithoutAChannelBorrowsOne(): void
    {
        self::assertSame('events', PushCategory::Waitlist->androidChannel());
        self::assertSame('events', PushCategory::Events->androidChannel());
        self::assertSame('questions', PushCategory::Questions->androidChannel());
        self::assertSame('together', PushCategory::AddedWithYou->androidChannel());
    }

    #[DataProvider('categories')]
    public function testTheAndroidAppHasAChannelForTheCategory(PushCategory $category): void
    {
        $channel = $category->androidChannel();
        $kotlin = (string) file_get_contents(self::ANDROID . '/kotlin/com/myspeedpuzzling/app/PushNotifications.kt');
        self::assertSame(1, preg_match('/val categories = listOf\(([^)]*)\)/', $kotlin, $match), 'PushNotifications.categories not found');
        self::assertStringContainsString('"' . $channel . '"', $match[1], "The Android app has no channel for the push category {$category->value}");
        self::assertStringContainsString('R.string.push_channel_' . $channel . ' ', $kotlin, "The Android channel {$category->value} has no name");

        foreach (self::LOCALES as $locale) {
            $strings = (string) file_get_contents(self::ANDROID . '/res/values' . $locale . '/strings.xml');
            self::assertStringContainsString('<string name="push_channel_' . $channel . '">', $strings, "values{$locale}: no channel name for {$category->value}");
            self::assertStringContainsString('<string name="push_channel_' . $channel . '_description">', $strings, "values{$locale}: no channel description for {$category->value}");
        }
    }
}
