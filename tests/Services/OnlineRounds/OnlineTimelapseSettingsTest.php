<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Services\OnlineRounds;

use PHPUnit\Framework\TestCase;
use SpeedPuzzling\Web\Services\OnlineRounds\OnlineTimelapseSettings;
use Symfony\Component\HttpClient\MockHttpClient;

/**
 * The time-lapse is on only with its switch (ONLINE_TIMELAPSE) **and** the own bucket configured in full - a chunk never
 * lands in the site's bucket (venue.md §5, feature_flags.md "ONLINE_TIMELAPSE"). The page, the state, the switch's API
 * and the presign all ask isOn() - ApiTimelapseControllerTest walks them with it off.
 */
final class OnlineTimelapseSettingsTest extends TestCase
{
    public function testOnOnlyWithTheSwitchAndTheOwnBucket(): void
    {
        $withOwnBucket = S3OnlineMediaStorageTest::stores(new MockHttpClient(), dedicated: true);
        $withoutOwnBucket = S3OnlineMediaStorageTest::stores(new MockHttpClient());
        $halfOwnBucket = S3OnlineMediaStorageTest::stores(new MockHttpClient(), dedicated: true, dedicatedBucket: '');

        self::assertTrue((new OnlineTimelapseSettings(true, $withOwnBucket))->isOn());
        self::assertFalse((new OnlineTimelapseSettings(true, $withoutOwnBucket))->isOn(), 'switched on, no own bucket: chunks would go to S3_BUCKET');
        self::assertFalse((new OnlineTimelapseSettings(true, $halfOwnBucket))->isOn(), 'the own bucket set only in part');
        self::assertFalse((new OnlineTimelapseSettings(false, $withOwnBucket))->isOn());
    }
}
