<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Controller;

use PHPUnit\Framework\Attributes\DataProvider;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\QueryCountAssertions;
use SpeedPuzzling\Web\Tests\TestingLogin;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * The web header of phase 1b (docs/features/home-feed/phase-1b-navigation.md "Query budget"): the desktop bar, the phone
 * top bar, the tab bar, the avatar panel and the ☰ dialog add no statement. The numbers are the whole request before the change (the header's statements, the session and the profile), measured
 * on the FAQ (a page that runs no query of its own) before the change: unread messages, unread notifications, the
 * moderators' one queue-count statement, the viewer's profile.
 */
final class HeaderQueryBudgetTest extends WebTestCase
{
    use QueryCountAssertions;

    /**
     * @return iterable<string, array{string|null, int}>
     */
    public static function viewers(): iterable
    {
        yield 'guest' => [null, 1];
        yield 'player' => [PlayerFixture::PLAYER_REGULAR, 14];
        // + main's Puzzled 2026 solve check for the menu row (#696: admins only while dark, memoized per request -
        // the panel and the ☰ share it)
        yield 'admin' => [PlayerFixture::PLAYER_ADMIN, 13];
    }

    #[DataProvider('viewers')]
    public function testTheHeaderAddsNoStatement(null|string $player, int $budget): void
    {
        $browser = self::createClient();

        if ($player !== null) {
            TestingLogin::asPlayer($browser, $player);
        }

        $this->startCountingQueries($browser);
        $browser->request('GET', '/en/faq');
        self::assertResponseIsSuccessful();

        self::assertSame($budget, $this->queryCount($browser), 'The FAQ (no query of its own) costs what the old header did');
    }
}
