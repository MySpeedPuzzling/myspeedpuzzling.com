<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Controller\InternalApi;

use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use League\Flysystem\Filesystem;
use SpeedPuzzling\Web\Entity\PuzzleModerationDecision;
use SpeedPuzzling\Web\Results\BrandDirectoryEntry;
use SpeedPuzzling\Web\Services\CatalogueStatsProvider;
use SpeedPuzzling\Web\Tests\DataFixtures\ManufacturerFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Value\PuzzleModerationAction;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * docs/features/internal-api.md "Brands": finding a brand and giving it a logo.
 */
final class ManufacturerLogoInternalApiTest extends WebTestCase
{
    use InternalApiRequests;

    // A 1x1 PNG
    private const string PNG = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8BQDwAEhQGAhKmMIQAAAABJRU5ErkJggg==';

    private const string LOGO_URI = '/internal-api/manufacturers/' . ManufacturerFixture::MANUFACTURER_TREFL . '/logo';

    public function testBothEndpointsNeedTheToken(): void
    {
        $browser = self::createClient();

        self::callInternalApi($browser, 'GET', '/internal-api/manufacturers', token: null);
        self::assertResponseStatusCodeSame(401);

        self::callInternalApi($browser, 'PUT', self::LOGO_URI, ['logoBase64' => self::PNG], token: null);
        self::assertResponseStatusCodeSame(401);
    }

    public function testABrandGetsItsLogoAndABetterOneReplacesIt(): void
    {
        $browser = self::createClient();
        self::getContainer()->get(Connection::class)->executeStatement(
            'UPDATE manufacturer SET logo = :logo WHERE id = :id',
            ['logo' => 'brand-logo/old-logo.png', 'id' => ManufacturerFixture::MANUFACTURER_TREFL],
        );
        // Cached with the old logo
        self::getContainer()->get(CatalogueStatsProvider::class)->brandDirectory();

        $answer = self::callInternalApi($browser, 'PUT', self::LOGO_URI, [
            'logoBase64' => 'data:image/png;base64,' . self::PNG,
            'decisionNote' => 'From the maker\'s website',
        ]);

        self::assertResponseIsSuccessful();
        self::assertSame(ManufacturerFixture::MANUFACTURER_TREFL, $answer['manufacturerId']);
        $logo = $answer['logo'];
        self::assertIsString($logo);
        self::assertMatchesRegularExpression('#^brand-logo/trefl-\d+\.png$#', $logo);
        self::assertTrue(self::getContainer()->get(Filesystem::class)->fileExists($logo));

        $decisions = self::getContainer()->get(EntityManagerInterface::class)->getRepository(PuzzleModerationDecision::class)
            ->findBy(['action' => PuzzleModerationAction::BrandLogoChanged]);
        self::assertCount(1, $decisions);
        self::assertSame(PlayerFixture::PLAYER_ADMIN, $decisions[0]->decidedById?->toString());
        self::assertSame('From the maker\'s website', $decisions[0]->note);
        self::assertSame($logo, $decisions[0]->details['logo'] ?? null);
        self::assertSame('brand-logo/old-logo.png', $decisions[0]->details['previousLogo'] ?? null);

        // The list of all brands shows it at once
        $listed = array_find(
            self::getContainer()->get(CatalogueStatsProvider::class)->brandDirectory(),
            static fn (BrandDirectoryEntry $brand): bool => $brand->slug === 'trefl',
        );
        self::assertSame($logo, $listed?->logo);
    }

    public function testABadImageIsRefusedAndNothingChanges(): void
    {
        $browser = self::createClient();

        foreach ([['decisionNote' => 'No image'], ['logoBase64' => 'not base64 at all!'], ['logoBase64' => base64_encode('plain text, not an image')]] as $body) {
            $refused = self::callInternalApi($browser, 'PUT', self::LOGO_URI, $body);
            self::assertResponseStatusCodeSame(400);
            self::assertIsArray($refused['errors']);
            self::assertArrayHasKey('logoBase64', $refused['errors']);
        }

        self::callInternalApi($browser, 'PUT', '/internal-api/manufacturers/018d0002-0000-0000-0000-00000000ffff/logo', ['logoBase64' => self::PNG]);
        self::assertResponseStatusCodeSame(404);

        self::assertSame([], self::getContainer()->get(EntityManagerInterface::class)->getRepository(PuzzleModerationDecision::class)
            ->findBy(['action' => PuzzleModerationAction::BrandLogoChanged]));
    }

    public function testBrandsAreFoundByNameAndByAMissingLogo(): void
    {
        $browser = self::createClient();
        self::getContainer()->get(Connection::class)->executeStatement('UPDATE manufacturer SET logo = NULL');
        self::getContainer()->get(Connection::class)->executeStatement(
            "UPDATE manufacturer SET logo = 'brand-logo/trefl-logo.png' WHERE id = :id",
            ['id' => ManufacturerFixture::MANUFACTURER_TREFL],
        );

        $found = self::callInternalApi($browser, 'GET', '/internal-api/manufacturers?q=TREF');
        self::assertResponseIsSuccessful();
        self::assertContains(ManufacturerFixture::MANUFACTURER_TREFL, self::ids($found));

        self::assertSame([ManufacturerFixture::MANUFACTURER_TREFL], self::ids(self::callInternalApi($browser, 'GET', '/internal-api/manufacturers?logo=present')));

        // Unapproved brands are listed too, the ones with the most puzzles first
        $missing = self::callInternalApi($browser, 'GET', '/internal-api/manufacturers?logo=missing&limit=100');
        self::assertNotContains(ManufacturerFixture::MANUFACTURER_TREFL, self::ids($missing));
        self::assertContains(ManufacturerFixture::MANUFACTURER_UNAPPROVED, self::ids($missing));
        self::assertIsArray($missing['manufacturers']);
        $counts = array_column($missing['manufacturers'], 'puzzlesCount');
        $sorted = $counts;
        rsort($sorted);
        self::assertSame($sorted, $counts);

        self::callInternalApi($browser, 'GET', '/internal-api/manufacturers?logo=maybe');
        self::assertResponseStatusCodeSame(400);
    }

    /**
     * @param array<string, mixed> $answer
     *
     * @return list<mixed>
     */
    private static function ids(array $answer): array
    {
        self::assertIsArray($answer['manufacturers']);

        return array_column($answer['manufacturers'], 'manufacturerId');
    }
}
