<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Controller\Native;

use Doctrine\DBAL\Connection;
use SpeedPuzzling\Web\Query\CountPlayerSolves;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PuzzleSolvingTimeFixture;
use SpeedPuzzling\Web\Tests\TestClock;
use SpeedPuzzling\Web\Tests\TestingLogin;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * The store's rating window (docs/features/mobile-apps/review-prompt.md): the recap signals the moment only to a shell
 * advertising `review-prompt`, only to the solver, right after the save, with five results. When the phone really asks
 * is ReviewPromptScriptTest's.
 */
final class ReviewPromptTest extends WebTestCase
{
    private const string APP = 'Mozilla/5.0 (iPhone) MySpeedPuzzling iOS/1.0.1; Hotwire Native iOS; Turbo Native iOS; bridge-components: [share review-prompt]';
    private const string OLDER_APP = 'Mozilla/5.0 (iPhone) MySpeedPuzzling iOS/1.0.0; Hotwire Native iOS; Turbo Native iOS; bridge-components: [share]';
    private const string WEB = 'Mozilla/5.0 (Macintosh) AppleWebKit/605.1.15 Safari/605.1.15';
    private const string TIME = PuzzleSolvingTimeFixture::TIME_01;

    public function testOnlyTheSolverInAnAppThatCanAskRightAfterTheSave(): void
    {
        $browser = self::createClient();
        $browser->disableReboot();

        self::assertTrue(self::getContainer()->get(CountPlayerSolves::class)->hasAtLeast(PlayerFixture::PLAYER_REGULAR, 5));

        // An old result opened again
        self::assertFalse(self::asks($browser, self::APP, PlayerFixture::PLAYER_REGULAR));

        self::getContainer()->get(Connection::class)->executeStatement(
            'UPDATE puzzle_solving_time SET tracked_at = ' . TestClock::SQL_NOW . " - INTERVAL '1 minute' WHERE id = :time",
            ['time' => self::TIME],
        );

        self::assertTrue(self::asks($browser, self::APP, PlayerFixture::PLAYER_REGULAR));
        self::assertFalse(self::asks($browser, self::OLDER_APP, PlayerFixture::PLAYER_REGULAR));
        self::assertFalse(self::asks($browser, self::WEB, PlayerFixture::PLAYER_REGULAR));
        self::assertFalse(self::asks($browser, self::APP, PlayerFixture::PLAYER_WITH_FAVORITES));

        // Fewer than five results
        self::getContainer()->get(Connection::class)->executeStatement(
            'UPDATE puzzle_solving_time SET player_id = :other WHERE player_id = :player AND id <> :time',
            ['other' => PlayerFixture::PLAYER_PRIVATE, 'player' => PlayerFixture::PLAYER_REGULAR, 'time' => self::TIME],
        );
        self::assertFalse(self::asks($browser, self::APP, PlayerFixture::PLAYER_REGULAR));
    }

    private static function asks(KernelBrowser $browser, string $userAgent, string $playerId): bool
    {
        TestingLogin::asPlayer($browser, $playerId);
        $crawler = $browser->request('GET', '/en/time-added/' . self::TIME, server: ['HTTP_USER_AGENT' => $userAgent]);
        self::assertResponseIsSuccessful();

        return $crawler->filter('[data-testid="review-prompt"]')->count() === 1;
    }
}
