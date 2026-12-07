<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Services\Gallery;

use SpeedPuzzling\Web\Services\EventPhotos\EventPhotosFeature;
use SpeedPuzzling\Web\Services\Gallery\GalleriesFeature;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * docs/features/feature_flags.md "GALLERIES / EVENT_PHOTOS / EVENT_COMMUNITY_UPLOADS": off unless switched on, on in tests
 */
final class GalleriesFeatureTest extends KernelTestCase
{
    public function testTheTestsRunWithEverythingOn(): void
    {
        self::bootKernel();

        self::assertTrue(self::getContainer()->get(GalleriesFeature::class)->isEnabled());
        self::assertTrue(self::getContainer()->get(EventPhotosFeature::class)->isEnabled());
        self::assertTrue(self::getContainer()->get(EventPhotosFeature::class)->areCommunityUploadsEnabled());
    }

    public function testTheCodeDefaultIsOffWithoutAnEnvLine(): void
    {
        $services = (string) file_get_contents(__DIR__ . '/../../../config/services.php');

        foreach (['GALLERIES', 'EVENT_PHOTOS', 'EVENT_COMMUNITY_UPLOADS'] as $flag) {
            self::assertStringContainsString("\$parameters->set('env({$flag})', '0');", $services);

            foreach (['.env', '.env.dev', '.env.prod'] as $file) {
                $path = __DIR__ . '/../../../' . $file;

                if (is_file($path)) {
                    self::assertDoesNotMatchRegularExpression('/^' . $flag . '=/m', (string) file_get_contents($path), "{$file} must not switch {$flag}: production without the variable stays off (D14)");
                }
            }
        }
    }

    public function testCommunityUploadsNeedEventPhotos(): void
    {
        self::assertFalse(new EventPhotosFeature(enabled: false, communityUploadsEnabled: true)->areCommunityUploadsEnabled());
        self::assertFalse(new EventPhotosFeature(enabled: true, communityUploadsEnabled: false)->areCommunityUploadsEnabled());
        self::assertTrue(new EventPhotosFeature(enabled: true, communityUploadsEnabled: false)->isEnabled());
        self::assertFalse(new GalleriesFeature(false)->isEnabled());
    }
}
