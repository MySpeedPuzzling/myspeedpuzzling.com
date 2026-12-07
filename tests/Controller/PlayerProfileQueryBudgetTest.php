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
     * @return iterable<string, array{string, null|string, int}>
     */
    public static function providePages(): iterable
    {
        // Measured on main 791fb38f7 (2026-11-10); - 1 since a player's pairs and teams are one statement (a player with both: - 2), - 1 since the chart's two filters are one statement
        // PLAYER_REGULAR is in the referral program (AffiliateFixture): its three supporter statements are in every case
        // + 1 since 2026-12 in every case with results: the artists of every puzzle in the results, one batch for the whole
        // history (the results' artist filter, its options and the text search - docs/features/artists/README.md "P5")
        // + 1 since 2026-12-07 in every case but the masked one and the private owner's: the "Photos" row's summary
        // (docs/features/result-photos.md "As built: phase 3" - its miniatures come in a lazy frame, a request of their own)
        yield 'regular, guest' => [PlayerFixture::PLAYER_REGULAR, null, 14];
        yield 'regular, signed-in other' => [PlayerFixture::PLAYER_REGULAR, PlayerFixture::PLAYER_WITH_FAVORITES, 19];
        yield 'regular, owner' => [PlayerFixture::PLAYER_REGULAR, PlayerFixture::PLAYER_REGULAR, 20];
        yield 'regular, member' => [PlayerFixture::PLAYER_REGULAR, PlayerFixture::PLAYER_WITH_STRIPE, 24];
        yield 'with favorites, guest' => [PlayerFixture::PLAYER_WITH_FAVORITES, null, 10];
        yield 'with favorites, member' => [PlayerFixture::PLAYER_WITH_FAVORITES, PlayerFixture::PLAYER_WITH_STRIPE, 20];
        // Masked: the profile row only - no chart, no rating card, no results
        yield 'private, guest' => [PlayerFixture::PLAYER_PRIVATE, null, 1];
        yield 'private, owner' => [PlayerFixture::PLAYER_PRIVATE, PlayerFixture::PLAYER_PRIVATE, 16];
        yield 'private, allow-listed viewer' => [PlayerFixture::PLAYER_PRIVATE, PlayerFixture::PLAYER_WITH_FAVORITES, 16];
    }

    #[DataProvider('providePages')]
    public function testThePageCost(string $profileId, null|string $viewerId, int $statements): void
    {
        $browser = self::createClient();
        PlayerProfileRenderCharacterizationTest::ratingsWorld();

        if ($viewerId !== null) {
            TestingLogin::asPlayer($browser, $viewerId);
        }

        self::assertSame($statements, $this->measure($browser, '/en/player-profile/' . $profileId), ($viewerId ?? 'guest') . ' on ' . $profileId);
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
