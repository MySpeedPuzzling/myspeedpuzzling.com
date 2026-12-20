<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Controller\Puzzled;

use Doctrine\DBAL\Connection;
use SpeedPuzzling\Web\Query\GetYearRecap;
use SpeedPuzzling\Web\Query\GetYearRecapCommunityFacts;
use SpeedPuzzling\Web\Results\Puzzled\PuzzledCardFacts;
use SpeedPuzzling\Web\Services\Puzzled\EnsureYearRecap;
use SpeedPuzzling\Web\Services\Puzzled\PuzzledCardUrls;
use SpeedPuzzling\Web\Tests\DataFixtures\PuzzleFixture;
use SpeedPuzzling\Web\Tests\Puzzled\YearRecapSeeding;
use SpeedPuzzling\Web\Tests\TestDouble\PuzzledCoversHttpMock;
use SpeedPuzzling\Web\Value\PuzzledCardStyle;
use SpeedPuzzling\Web\Value\PuzzledCardVariant;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Routing\RouterInterface;

/**
 * The community's share card (docs/features/puzzled-2026.md "The community's card"): its podium covers come only
 * through GetYearRecap's read-time rules, so a puzzle or picture turned secret after the snapshot leaves the card at
 * once - the old URL (with the cover) is a 404, the new card has no such cover. The route itself: PuzzledGateTest.
 */
final class PuzzledCommunityCardControllerTest extends WebTestCase
{
    public function testASecretPodiumPictureOrPuzzleLeavesTheCardAtOnce(): void
    {
        $browser = self::createClient();
        $container = self::getContainer();
        $database = $container->get(Connection::class);

        // A podium puzzle: enough players solved it in the year
        for ($k = 0; $k < GetYearRecapCommunityFacts::PODIUM_MINIMUM_PLAYERS; $k++) {
            $playerId = YearRecapSeeding::player($database, sprintf('pzpodium%02d', $k));
            YearRecapSeeding::result($database, $playerId, PuzzleFixture::PUZZLE_500_04, '2026-04-04 10:00:00');
        }

        $database->executeStatement("UPDATE puzzle SET image = 'puzzles/community-podium.jpg', hide_image_until = NULL, hide_until = NULL WHERE id = :id", ['id' => PuzzleFixture::PUZZLE_500_04]);
        $database->executeStatement('DELETE FROM year_recap_community WHERE year = 2026');
        $container->get(EnsureYearRecap::class)->ensureCommunity(2026);

        $withCover = $this->storyUrl();
        self::assertContains('puzzles/community-podium.jpg', $this->facts()->covers, 'No podium cover - no canary.');
        PuzzledCoversHttpMock::reset();
        $browser->request('GET', $withCover);
        self::assertResponseIsSuccessful();
        self::assertNotSame([], PuzzledCoversHttpMock::urls());

        // The picture turns secret: the card is drawn without it, the URL with it is gone
        $database->executeStatement("UPDATE puzzle SET hide_image_until = '2099-01-01 00:00:00' WHERE id = :id", ['id' => PuzzleFixture::PUZZLE_500_04]);
        self::assertNotContains('puzzles/community-podium.jpg', $this->facts()->covers);
        $browser->request('GET', $withCover);
        self::assertResponseStatusCodeSame(404);
        $withoutPicture = $this->storyUrl();
        self::assertNotSame($withCover, $withoutPicture);
        $browser->request('GET', $withoutPicture);
        self::assertResponseIsSuccessful();

        // The whole puzzle turns secret: it leaves the podium
        $database->executeStatement("UPDATE puzzle SET hide_until = '2099-01-01 00:00:00' WHERE id = :id", ['id' => PuzzleFixture::PUZZLE_500_04]);
        self::assertCount(count($this->facts()->covers), array_filter($this->facts()->covers, static fn (null|string $cover): bool => $cover !== 'puzzles/community-podium.jpg'));
        $browser->request('GET', $withoutPicture);
        self::assertResponseStatusCodeSame(404);
    }

    private function facts(): PuzzledCardFacts
    {
        $recap = self::getContainer()->get(GetYearRecap::class)->forCommunity(2026);
        self::assertNotNull($recap);

        return PuzzledCardFacts::community(2026, $recap->community);
    }

    private function storyUrl(): string
    {
        $parameters = self::getContainer()->get(PuzzledCardUrls::class)->communityParameters($this->facts(), PuzzledCardVariant::Story, PuzzledCardStyle::Dark, 'en');

        return self::getContainer()->get(RouterInterface::class)->generate('puzzled_community_card', $parameters);
    }
}
