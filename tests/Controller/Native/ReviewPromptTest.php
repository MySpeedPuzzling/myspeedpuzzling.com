<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Controller\Native;

use Doctrine\DBAL\Connection;
use SpeedPuzzling\Web\Query\CountPlayerSolves;
use SpeedPuzzling\Web\Tests\DataFixtures\DuplicateResultsFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PuzzleSolvingTimeFixture;
use SpeedPuzzling\Web\Tests\TestClock;
use SpeedPuzzling\Web\Tests\TestingLogin;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * The store's rating window (docs/features/mobile-apps/review-prompt.md): the recap signals the moment only to a shell
 * advertising `review-prompt`, only to the solver with a verified e-mail, right after the save, with five results,
 * two weeks after the player's first day in that app, and never while the page asks about a duplicate. When the phone really asks is ReviewPromptScriptTest's.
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

        // Never seen in this app, then a new user, then the other platform only
        self::assertFalse(self::asks($browser, self::APP, PlayerFixture::PLAYER_REGULAR));
        self::firstDayInApp('ios', 13);
        self::assertFalse(self::asks($browser, self::APP, PlayerFixture::PLAYER_REGULAR));
        self::firstDayInApp('android', 60);
        self::assertFalse(self::asks($browser, self::APP, PlayerFixture::PLAYER_REGULAR));

        self::firstDayInApp('ios', 14);
        self::assertTrue(self::asks($browser, self::APP, PlayerFixture::PLAYER_REGULAR));
        self::assertFalse(self::asks($browser, self::OLDER_APP, PlayerFixture::PLAYER_REGULAR));
        self::assertFalse(self::asks($browser, self::WEB, PlayerFixture::PLAYER_REGULAR));
        self::assertFalse(self::asks($browser, self::APP, PlayerFixture::PLAYER_WITH_FAVORITES));

        // The e-mail address not verified (yet, or a new one after a change)
        self::verifiedEmail(false);
        self::assertFalse(self::asks($browser, self::APP, PlayerFixture::PLAYER_REGULAR));
        self::verifiedEmail(true);
        self::assertTrue(self::asks($browser, self::APP, PlayerFixture::PLAYER_REGULAR));

        // The page asks "saved twice?" - one question at a time
        self::duplicateOfTheResult('open');
        self::assertFalse(self::asks($browser, self::APP, PlayerFixture::PLAYER_REGULAR));
        self::duplicateOfTheResult('both_real');
        self::assertTrue(self::asks($browser, self::APP, PlayerFixture::PLAYER_REGULAR));

        // "Add the next puzzle" of the same box is offered
        $session = $browser->getRequest()->getSession();
        $session->set('add_form_same_box', [self::getContainer()->get(Connection::class)->fetchOne(
            'SELECT puzzle_id FROM puzzle_solving_time WHERE id = :time',
            ['time' => self::TIME],
        )]);
        $session->save();
        $crawler = $browser->request('GET', '/en/time-added/' . self::TIME, server: ['HTTP_USER_AGENT' => self::APP]);
        self::assertCount(1, $crawler->filter('[data-testid="box-add-next"]'));
        self::assertCount(0, $crawler->filter('[data-testid="review-prompt"]'));

        // Fewer than five results
        self::getContainer()->get(Connection::class)->executeStatement(
            'UPDATE puzzle_solving_time SET player_id = :other WHERE player_id = :player AND id <> :time',
            ['other' => PlayerFixture::PLAYER_PRIVATE, 'player' => PlayerFixture::PLAYER_REGULAR, 'time' => self::TIME],
        );
        self::assertFalse(self::asks($browser, self::APP, PlayerFixture::PLAYER_REGULAR));
    }

    private static function firstDayInApp(string $platform, int $daysAgo): void
    {
        self::getContainer()->get(Connection::class)->executeStatement(
            'INSERT INTO player_app (id, player_id, platform, first_seen_at, last_seen_at) VALUES (gen_uuid_v7(), :player, :platform, '
            . TestClock::SQL_NOW . " - :days * INTERVAL '1 day', " . TestClock::SQL_NOW . ')'
            . ' ON CONFLICT (player_id, platform) DO UPDATE SET first_seen_at = EXCLUDED.first_seen_at',
            ['player' => PlayerFixture::PLAYER_REGULAR, 'platform' => $platform, 'days' => $daysAgo],
        );
    }

    private static function verifiedEmail(bool $verified): void
    {
        $changed = self::getContainer()->get(Connection::class)->executeStatement(
            'UPDATE user_account SET email_verified_at = ' . ($verified ? TestClock::SQL_NOW : 'NULL')
            . ' WHERE user_id = (SELECT user_id FROM player WHERE id = :player)',
            ['player' => PlayerFixture::PLAYER_REGULAR],
        );
        self::assertSame(1, $changed);
    }

    private static function duplicateOfTheResult(string $status): void
    {
        $changed = self::getContainer()->get(Connection::class)->executeStatement(
            'UPDATE result_duplicate_case SET player_id = :player, time_a_id = :time, status = :status WHERE time_b_id = :other',
            [
                'player' => PlayerFixture::PLAYER_REGULAR,
                'time' => self::TIME,
                'status' => $status,
                'other' => DuplicateResultsFixture::TIME_STRONG_B,
            ],
        );
        self::assertSame(1, $changed);
    }

    private static function asks(KernelBrowser $browser, string $userAgent, string $playerId): bool
    {
        TestingLogin::asPlayer($browser, $playerId);
        $crawler = $browser->request('GET', '/en/time-added/' . self::TIME, server: ['HTTP_USER_AGENT' => $userAgent]);
        self::assertResponseIsSuccessful();

        return $crawler->filter('[data-testid="review-prompt"]')->count() === 1;
    }
}
