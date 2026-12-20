<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Services\LiveVideo;

use PHPUnit\Framework\Attributes\TestWith;
use SpeedPuzzling\Web\Services\LiveVideo\LiveVideoSettings;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * Live video is there exactly when the three REALTIMEKIT_* settings are - whatever a server still has in the variables of
 * releases before 2026-12-20 (LIVE_VIDEO_PROVIDER, LIVEKIT_*): a release may start before or after the server's env is
 * cleaned, and neither switches the video on or off.
 */
final class LiveVideoSettingsTest extends KernelTestCase
{
    private const array SETTINGS = ['REALTIMEKIT_ACCOUNT_ID', 'REALTIMEKIT_APP_ID', 'REALTIMEKIT_API_TOKEN'];
    private const array LEFTOVERS = ['LIVEKIT_API_URL', 'LIVEKIT_PUBLIC_URL', 'LIVEKIT_API_KEY', 'LIVEKIT_API_SECRET'];

    /** @var array<mixed> */
    private array $env = [];

    /** @var array<mixed> */
    private array $server = [];

    protected function setUp(): void
    {
        $this->env = $_ENV;
        $this->server = $_SERVER;
    }

    protected function tearDown(): void
    {
        $_ENV = $this->env;
        $_SERVER = $this->server;

        parent::tearDown();
    }

    #[TestWith([null])]
    #[TestWith([''])]
    #[TestWith(['livekit'])]
    #[TestWith(['realtimekit'])]
    #[TestWith(['something-else'])]
    public function testLeftoversOfAnOlderReleaseChangeNothing(null|string $provider): void
    {
        foreach (self::LEFTOVERS as $name) {
            self::setVariable($name, 'left-behind');
        }

        self::setVariable('LIVE_VIDEO_PROVIDER', $provider);

        self::assertTrue($this->isAvailable());

        // ... and never video by the leftovers alone
        foreach (self::SETTINGS as $name) {
            self::setVariable($name, '');
        }

        self::assertFalse($this->isAvailable());
    }

    #[TestWith(['REALTIMEKIT_ACCOUNT_ID'])]
    #[TestWith(['REALTIMEKIT_APP_ID'])]
    #[TestWith(['REALTIMEKIT_API_TOKEN'])]
    public function testOneMissingSettingIsNoLiveVideo(string $missing): void
    {
        self::setVariable($missing, ' ');

        self::assertFalse($this->isAvailable());
    }

    private function isAvailable(): bool
    {
        self::ensureKernelShutdown();

        return self::getContainer()->get(LiveVideoSettings::class)->isAvailable();
    }

    private static function setVariable(string $name, null|string $value): void
    {
        if ($value === null) {
            unset($_ENV[$name], $_SERVER[$name]);

            return;
        }

        $_ENV[$name] = $value;
        $_SERVER[$name] = $value;
    }
}
