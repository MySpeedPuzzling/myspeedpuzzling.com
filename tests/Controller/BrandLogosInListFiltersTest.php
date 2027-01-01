<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Controller;

use Doctrine\DBAL\Connection;
use SpeedPuzzling\Web\Query\GetBrandLogos;
use SpeedPuzzling\Web\Tests\DataFixtures\CollectionFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\ManufacturerFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\TestingLogin;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\DomCrawler\Crawler;

/**
 * The brand filter of a list whose rows know a brand only by its name shows the logos too: solved puzzles draw theirs into the
 * options, a list filtered in the browser hands them to its script (FarRowsScriptTest has that half).
 */
final class BrandLogosInListFiltersTest extends WebTestCase
{
    public function testOnlyApprovedBrandsWithALogoAreKnown(): void
    {
        self::withLogos(self::createClient());

        $logos = self::getContainer()->get(GetBrandLogos::class)->byName();

        self::assertSame(['Trefl'], array_keys($logos));
        self::assertStringEndsWith('/preset:puzzle_small/plain/brand-logo/trefl-1.png', $logos['Trefl']);
    }

    public function testSolvedPuzzlesHaveTheLogoInTheOption(): void
    {
        $browser = self::createClient();
        self::withLogos($browser);
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_REGULAR);

        $crawler = $browser->request('GET', '/en/player-results/' . PlayerFixture::PLAYER_REGULAR);
        self::assertResponseIsSuccessful();

        $logos = [];

        foreach ($crawler->filter('#profile-brand option[data-data]') as $option) {
            /** @var array{name: string, logo: null|string} $data */
            $data = json_decode((string) new Crawler($option)->attr('data-data'), true, flags: JSON_THROW_ON_ERROR);
            $logos[$data['name']] = $data['logo'];
        }

        self::assertStringEndsWith('/brand-logo/trefl-1.png', (string) $logos['Trefl']);
        self::assertNull($logos['Ravensburger']);
    }

    public function testAListFilteredInTheBrowserHandsTheLogosToItsScript(): void
    {
        $browser = self::createClient();
        self::withLogos($browser);
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_WITH_STRIPE);

        $crawler = $browser->request('GET', '/en/collection/' . CollectionFixture::COLLECTION_PUBLIC);
        self::assertResponseIsSuccessful();

        $brands = $crawler->filter('[data-collection-filter-target="manufacturer"]');
        self::assertCount(1, $brands);

        /** @var array<string, string> $logos */
        $logos = json_decode((string) $brands->attr('data-logos'), true, flags: JSON_THROW_ON_ERROR);
        self::assertStringEndsWith('/brand-logo/trefl-1.png', $logos['Trefl']);
        self::assertCount(1, $crawler->filter('[data-logos]'), 'Artists have none');
    }

    private static function withLogos(KernelBrowser $browser): void
    {
        $database = $browser->getContainer()->get(Connection::class);

        $database->update('manufacturer', ['logo' => 'brand-logo/trefl-1.png'], ['id' => ManufacturerFixture::MANUFACTURER_TREFL]);
        $database->update('manufacturer', ['logo' => 'brand-logo/new-1.png'], ['id' => ManufacturerFixture::MANUFACTURER_UNAPPROVED]);
    }
}
