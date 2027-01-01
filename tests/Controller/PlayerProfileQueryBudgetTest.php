<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Controller;

use PHPUnit\Framework\Attributes\DataProvider;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\QueryCountAssertions;
use SpeedPuzzling\Web\Tests\TestingLogin;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * The player profile costs a fixed number of statements per viewer, measured on main before the profile's performance
 * work and pinned exactly - a higher number is a bug to explain, not a new number. The second request is counted (the
 * first warms the caches). The ratings world of PlayerProfileRenderCharacterizationTest is seeded, so the rank
 * fragments of the header chip and the rating card run.
 */
final class PlayerProfileQueryBudgetTest extends WebTestCase
{
    use QueryCountAssertions;

    /**
     * @return iterable<string, array{string, null|string, int, int}> the profile's statements, then the results'
     */
    public static function providePages(): iterable
    {
        // Measured on main 791fb38f7 (2026-11-10); - 1 since a player's pairs and teams are one statement (a player with both: - 2), - 1 since the chart's two filters are one statement
        // PLAYER_REGULAR is in the referral program (AffiliateFixture): its three supporter statements are in every case
        // + 1 since 2026-12 in every case with results: the artists of every puzzle in the results, one batch for the whole
        // history (the results' artist filter, its options and the text search - docs/features/artists/README.md "P5")
        // + 1 since 2026-12-07 in every case but the masked one and the private owner's: the photo row, its first photos
        // and the count in one statement (docs/features/result-photos.md "As built: phase 3")
        // + 0 since 2026-12-08 (galleries G3): whether the profile has a galleries row for the viewer rides on the profile's
        // own statement (GetPlayerProfile::byId() `has_profile_galleries`) - the row itself is read only when it has one:
        // testAGalleriesRowCostsOneStatement()
        // + 4 since 2026-12-11 in every case but the masked one: applause and comments on Recent activity (the footer) and
        // on Solved puzzles (the compact control) - one counts and one comments statement per list (ProfileSocialTest;
        // docs/features/home-feed/phase-3-reactions-share.md "On the profile", the flags retired that day)
        // + 1 since 2026-12-11 for every signed-in viewer: the Puzzled 2026 menu row's solve check
        // (PuzzledStoryAvailability); + 1 more for the owner: the entry card's dismissed-hint lookup (own profile only)
        // + 1 since 2026-12-22 for the owner: which puzzles are in which of their collections, the collection filter of
        // their results (docs/features/collections/solved-puzzles-collection-filter.md) - never for anybody else
        // Since 2026-12-26 the list is a page of its own (docs/features/player-results-page.md): the profile lost it and the
        // season's card, 18 / 23 / 27 / 28 / 14 / 24 / 1 / 22 / 20 until then; neither page may cost what the old one did
        // Since 2026-12-27 the own profile has its numbers instead of the average time and the cards of the standing
        // (docs/features/player-profile.md): + 1 the numbers, + 1 the people, + 1 what the newest result is compared with, + 1 the months;
        // - 3 the supporters of the owner's own link, - 3 the chart and the cards, for a member - 5 (18 until then)
        // …and somebody else's an overview (the numbers, the events, for a signed-in viewer what the two have in common) instead
        // of the average time and the cards of the standing: a guest + 0, a free viewer + 1, a member - 2. On Results + 1 for a
        // signed-in viewer, their own best times beside the listed ones; 15 / 19 / 16 and 13 / 14 / 13 until then
        // + 1 since 2026-12-28 for a member's own profile without a skill tier: how many puzzles count toward it, "6 of 10 puzzles"
        // under the tabs (docs/features/player-header.md) - with a tier, for a free owner and for everybody else + 0
        // + 1 since 2027-01-01 on Results where the list has its filters: the logos of the brand filter, one statement for all brands (GetBrandLogos: kept for an hour, in tests read by every request)
        yield 'regular, guest' => [PlayerFixture::PLAYER_REGULAR, null, 10, 10];
        yield 'regular, signed-in other' => [PlayerFixture::PLAYER_REGULAR, PlayerFixture::PLAYER_WITH_FAVORITES, 16, 15];
        yield 'regular, owner' => [PlayerFixture::PLAYER_REGULAR, PlayerFixture::PLAYER_REGULAR, 14, 15];
        yield 'regular, member' => [PlayerFixture::PLAYER_REGULAR, PlayerFixture::PLAYER_WITH_STRIPE, 17, 16];
        yield 'with favorites, guest' => [PlayerFixture::PLAYER_WITH_FAVORITES, null, 7, 8];
        yield 'member, owner' => [PlayerFixture::PLAYER_WITH_STRIPE, PlayerFixture::PLAYER_WITH_STRIPE, 18, 15];
        yield 'with favorites, member' => [PlayerFixture::PLAYER_WITH_FAVORITES, PlayerFixture::PLAYER_WITH_STRIPE, 14, 14];
        // Masked: the profile row only - no chart, no rating card, no results
        yield 'private, guest' => [PlayerFixture::PLAYER_PRIVATE, null, 1, 1];
        yield 'private, owner' => [PlayerFixture::PLAYER_PRIVATE, PlayerFixture::PLAYER_PRIVATE, 14, 15];
        yield 'private, allow-listed viewer' => [PlayerFixture::PLAYER_PRIVATE, PlayerFixture::PLAYER_WITH_FAVORITES, 13, 15];
    }

    #[DataProvider('providePages')]
    public function testThePageCost(string $profileId, null|string $viewerId, int $onTheProfile, int $onTheResults): void
    {
        $browser = self::createClient();
        PlayerProfileRenderCharacterizationTest::ratingsWorld();

        if ($viewerId !== null) {
            TestingLogin::asPlayer($browser, $viewerId);
        }

        self::assertSame([$onTheProfile, $onTheResults], [
            $this->measure($browser, '/en/player-profile/' . $profileId),
            $this->measure($browser, '/en/player-results/' . $profileId),
        ], ($viewerId ?? 'guest') . ' on ' . $profileId);
    }

    /**
     * The statistics end with "How fast" (docs/features/player-statistics.md): the average time and the two cards of the standing for
     * a member (+ 5: the chart's two, the tier's two, the rating's one), the rating card alone for everybody else (+ 1)
     *
     * A member's sections name puzzles, so one statement more asks for the viewer's own times on them, for the puzzles' cards
     * (GetTimesOnListedPuzzles). On their own page too: the results loaded there end with the period and know no secret picture
     *
     * @return iterable<string, array{string, null|string, int}>
     */
    public static function provideStatistics(): iterable
    {
        yield 'guest' => [PlayerFixture::PLAYER_REGULAR, null, 10];
        yield 'signed-in other' => [PlayerFixture::PLAYER_REGULAR, PlayerFixture::PLAYER_WITH_FAVORITES, 14];
        yield 'owner without a membership' => [PlayerFixture::PLAYER_REGULAR, PlayerFixture::PLAYER_REGULAR, 14];
        yield 'member on another player' => [PlayerFixture::PLAYER_REGULAR, PlayerFixture::PLAYER_WITH_STRIPE, 19];
        yield 'member, own' => [PlayerFixture::PLAYER_WITH_STRIPE, PlayerFixture::PLAYER_WITH_STRIPE, 19];
    }

    #[DataProvider('provideStatistics')]
    public function testTheStatisticsCost(string $playerId, null|string $viewerId, int $statements): void
    {
        $browser = self::createClient();
        PlayerProfileRenderCharacterizationTest::ratingsWorld();

        if ($viewerId !== null) {
            TestingLogin::asPlayer($browser, $viewerId);
        }

        self::assertSame($statements, $this->measure($browser, '/en/player-statistics/' . $playerId), ($viewerId ?? 'guest') . ' on ' . $playerId);
    }

    /**
     * Galleries G3 (docs/features/galleries.md §5.1, §5.2): a profile with an album "On my profile" costs one statement
     * more - its row (GetPlayerGalleries::onProfile()) - for a guest and for a signed-in viewer alike
     */
    public function testAGalleriesRowCostsOneStatement(): void
    {
        $browser = self::createClient();
        $browser->disableReboot();
        PlayerProfileRenderCharacterizationTest::ratingsWorld();
        $url = '/en/player-profile/' . PlayerFixture::PLAYER_REGULAR;
        $connection = self::getContainer()->get(\Doctrine\DBAL\Connection::class);
        $connection->executeStatement("UPDATE puzzle_solving_time SET finished_puzzle_photo = 'players/p/budget.jpg' WHERE id = :id", ['id' => \SpeedPuzzling\Web\Tests\DataFixtures\PuzzleSolvingTimeFixture::TIME_08]);
        $connection->executeStatement('INSERT INTO result_media (puzzle_solving_time_id, photos_public, updated_at) VALUES (:id, true, ' . \SpeedPuzzling\Web\Tests\TestClock::SQL_NOW . ') ON CONFLICT (puzzle_solving_time_id) DO UPDATE SET photos_public = true', ['id' => \SpeedPuzzling\Web\Tests\DataFixtures\PuzzleSolvingTimeFixture::TIME_08]);
        $without = $this->measure($browser, $url);
        self::getContainer()->get(\Symfony\Component\Messenger\MessageBusInterface::class)->dispatch(new \SpeedPuzzling\Web\Message\CreateGallery(
            \Ramsey\Uuid\Uuid::uuid7()->toString(),
            PlayerFixture::PLAYER_REGULAR,
            'On the profile',
            null,
            \SpeedPuzzling\Web\Value\GalleryVisibility::Profile,
            resultIds: [\SpeedPuzzling\Web\Tests\DataFixtures\PuzzleSolvingTimeFixture::TIME_08],
        ));

        self::assertSame($without + 1, $this->measure($browser, $url), 'guest');
        self::assertStringContainsString('On the profile', (string) $browser->getResponse()->getContent(), 'No canary: the row is not there');
    }

    private function measure(KernelBrowser $browser, string $url): int
    {
        $browser->request('GET', $url);
        $this->startCountingQueries($browser);
        $browser->request('GET', $url);
        self::assertResponseIsSuccessful();

        return $this->queryCount($browser);
    }
}
