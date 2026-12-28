<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Controller;

use Doctrine\DBAL\Connection;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PuzzleFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PuzzleSolvingTimeFixture;
use SpeedPuzzling\Web\Tests\TestingLogin;
use SpeedPuzzling\Web\Tests\UnfinishedResultSeeding;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\DomCrawler\Crawler;

/**
 * The page after a saved result (docs/features/result-page.md): complete in the first answer, the board and the month in
 * frames of their own that only the result's people get.
 */
final class ResultPageTest extends WebTestCase
{
    use UnfinishedResultSeeding;

    private const string PAGE = '/en/time-added/';

    public function testTheFirstScreenIsCompleteInTheFirstAnswerAndTheRestComesLater(): void
    {
        $browser = self::createClient();
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_REGULAR);

        $this->database($browser)->executeStatement("UPDATE puzzle SET image = 'made-up.jpg' WHERE id = :id", ['id' => PuzzleFixture::PUZZLE_500_02]);

        // John's third try and best time of it
        $crawler = $browser->request('GET', self::PAGE . PuzzleSolvingTimeFixture::TIME_08);
        self::assertResponseIsSuccessful();

        self::assertSame('28:20', $crawler->filter('[data-testid="result-time"]')->text());
        // It counts up to the true time, which is in the page
        self::assertSame('1700', $crawler->filter('[data-testid="result-time"][data-time-id]')->attr('data-seconds'));
        self::assertSame('result-time', $crawler->filter('script[data-result-count-up]')->previousAll()->first()->attr('data-testid'), 'the script looks for the time right before it');
        self::assertSame('personal_best', $crawler->filter('h1')->attr('data-say'));
        self::assertSame('3:20 faster than last time', $crawler->filter('[data-testid="result-faster"]')->text());
        self::assertSame('17.65 PPM', $crawler->filter('[data-testid="result-pace"]')->text());
        self::assertCount(1, $crawler->filter('[data-testid="result-share-entry"] [data-testid="result-picture-open"]'));
        // Editing it, or adding a photo there, leads back here
        $edits = $crawler->filter('.rp-hero a[href*="' . PuzzleSolvingTimeFixture::TIME_08 . '"][href*="edit"], .rp-next a[href*="' . PuzzleSolvingTimeFixture::TIME_08 . '"]');
        self::assertGreaterThanOrEqual(1, $edits->count());
        foreach ($edits->each(static fn($link): string => (string) $link->attr('href')) as $href) {
            self::assertStringContainsString('context=time-recap', $href);
        }

        // Without membership: the tries are named in the one teaser, never an empty heading
        self::assertCount(0, $crawler->filter('[data-testid="recap-history"]'));
        self::assertCount(0, $crawler->filter('.rp-next a:contains("All results")'), 'the board has that link');

        // The picture's own colours and what Share makes, all of them the one file of the picture
        self::assertCount(1, $crawler->filter('.rp-glow img'));
        self::assertCount(2, $crawler->filter('a.rp-prints[aria-hidden="true"] .rp-print'));
        self::assertCount(1, array_unique($crawler->filter('.rp-picture img, .rp-glow img, .rp-print__back, .rp-print__picture')->each(static fn ($image): string => (string) $image->attr('src'))));

        // A picture that fails is put away, and nothing waits for the old drawn square
        self::assertCount(0, $crawler->filter('img[src*="/result-image/"]'));

        foreach (['result-board' => '/board', 'result-month' => '/month'] as $frame => $path) {
            $source = $crawler->filter('turbo-frame#' . $frame)->attr('src');
            self::assertSame('/en/result/' . PuzzleSolvingTimeFixture::TIME_08 . $path, $source);

            $part = $browser->request('GET', $source);
            self::assertResponseIsSuccessful();
            self::assertCount(1, $part->filter('turbo-frame#' . $frame));
            self::assertStringContainsString('no-store', (string) $browser->getResponse()->headers->get('Cache-Control'));
        }
    }

    public function testEveryKindOfResultHasItsPage(): void
    {
        $browser = self::createClient();
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_REGULAR);

        // A pair: its people by name, its time among the pairs' times
        $crawler = $browser->request('GET', self::PAGE . PuzzleSolvingTimeFixture::TIME_12);
        self::assertResponseIsSuccessful();
        self::assertSame('pair', $crawler->filter('h1')->attr('data-say'));
        // Both of them - the list of a result leaves out whoever saved it; a private partner without a name or an id
        self::assertCount(2, $crawler->filter('[data-testid="result-people"] .lb-player'));
        self::assertCount(1, $crawler->filter('.lb-people .lb-player-linked'), 'face and name are one place to tap, not for who is hidden');
        self::assertStringContainsString(PlayerFixture::PLAYER_REGULAR_NAME, $crawler->filter('[data-testid="result-people"]')->text());
        self::assertStringNotContainsString(PlayerFixture::PLAYER_PRIVATE, $crawler->filter('[data-testid="result-people"]')->html());
        self::assertSame('8.33 PPM', $crawler->filter('[data-testid="result-pace"]')->text(), '1000 pieces in an hour, per person');
        self::assertCount(1, $crawler->filter('#result-board'));
        self::assertCount(1, $crawler->filter('#result-month'));
        $board = $browser->request('GET', '/en/result/' . PuzzleSolvingTimeFixture::TIME_12 . '/board');
        self::assertResponseIsSuccessful();
        self::assertStringContainsString('pair', $board->filter('[data-testid="result-board"] h2')->text());
        self::assertCount(0, $board->filter('.rp-people-list'), 'nobody is named');

        // No picture at all, and no time
        $this->database($browser)->executeStatement('UPDATE puzzle SET image = NULL WHERE id = :id', ['id' => PuzzleFixture::PUZZLE_500_02]);
        $this->database($browser)->executeStatement('UPDATE puzzle_solving_time SET finished_puzzle_photo = NULL WHERE id = :id', ['id' => PuzzleSolvingTimeFixture::TIME_08]);
        $crawler = $browser->request('GET', self::PAGE . PuzzleSolvingTimeFixture::TIME_08);
        self::assertResponseIsSuccessful();
        self::assertCount(0, $crawler->filter('.rp-picture img'));
        self::assertSame('28:20', $crawler->filter('[data-testid="result-time"]')->text());

        $crawler = $browser->request('GET', self::PAGE . PuzzleSolvingTimeFixture::TIME_46_RELAX_NO_FINISHED_AT);
        self::assertResponseIsSuccessful();
        self::assertCount(0, $crawler->filter('[data-testid="result-time"], [data-testid="result-pace"]'));
        self::assertSame('relax', $crawler->filter('h1')->attr('data-say'));
    }

    public function testResultsThatAreNotAPlainTimeHaveTheirPageToo(): void
    {
        $browser = self::createClient();
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_REGULAR);
        $database = $this->database($browser);

        // Unfinished, the rest done later: the pace within the limit, not over the later total
        $unfinished = $this->seedUnfinishedResult(PlayerFixture::PLAYER_REGULAR, PuzzleFixture::PUZZLE_500_05, 479, finishedLaterSeconds: 4500, timeLimitSeconds: 3600)->id->toString();
        $crawler = $browser->request('GET', self::PAGE . $unfinished);
        self::assertResponseIsSuccessful();
        self::assertSame('479 of 500 pieces in 60 minutes', $crawler->filter('[data-testid="result-time"]')->text());
        self::assertCount(0, $crawler->filter('script[data-result-count-up]'), 'pieces do not count');
        self::assertSame('finished_later', $crawler->filter('h1')->attr('data-say'));
        self::assertSame('7.98 PPM', $crawler->filter('[data-testid="result-pace"]')->text());

        // Known only to its year: no month to count it in
        $database->executeStatement("UPDATE puzzle_solving_time SET finished_at_precision = 'year' WHERE id = :id", ['id' => PuzzleSolvingTimeFixture::TIME_01]);
        $crawler = $browser->request('GET', self::PAGE . PuzzleSolvingTimeFixture::TIME_01);
        self::assertResponseIsSuccessful();
        self::assertCount(0, $crawler->filter('#result-month'));
        $browser->request('GET', '/en/result/' . PuzzleSolvingTimeFixture::TIME_01 . '/month');
        self::assertResponseStatusCodeSame(404);

        // Waiting for verification, with the puzzle's picture held back
        $database->executeStatement('UPDATE puzzle_solving_time SET suspicious = true, finished_puzzle_photo = NULL WHERE id = :id', ['id' => PuzzleSolvingTimeFixture::TIME_08]);
        $database->executeStatement("UPDATE puzzle SET image = 'held-back.jpg', hide_image_until = '2999-01-01' WHERE id = :id", ['id' => PuzzleFixture::PUZZLE_500_02]);
        $crawler = $browser->request('GET', self::PAGE . PuzzleSolvingTimeFixture::TIME_08);
        self::assertResponseIsSuccessful();
        self::assertStringNotContainsString('held-back', (string) $browser->getResponse()->getContent());
        self::assertCount(0, $crawler->filter('[data-testid="result-faster"]'));

        // An event's team with one person claimed: the others are a number, never people without a name
        $slot = static fn(int $number): array => ['player_id' => null, 'player_name' => null, 'player_country' => null, 'is_private' => false, 'anonymous_slot' => 'a:018d0000-0000-0000-0000-00000000000' . $number];
        $database->executeStatement('UPDATE puzzle_solving_time SET team = :team WHERE id = :id', [
            'id' => PuzzleSolvingTimeFixture::TIME_41,
            'team' => json_encode(['team_id' => null, 'puzzlers' => [['player_id' => PlayerFixture::PLAYER_REGULAR, 'player_name' => null], $slot(1), $slot(2), $slot(3)]]),
        ]);
        $crawler = $browser->request('GET', self::PAGE . PuzzleSolvingTimeFixture::TIME_41);
        self::assertResponseIsSuccessful();
        self::assertSame('team', $crawler->filter('h1')->attr('data-say'));
        self::assertCount(1, $crawler->filter('[data-testid="result-people"] .lb-avatar'));
    }

    public function testSomebodyElsesResultIsToldNeutrallyWithoutItsPartsAndButtons(): void
    {
        $browser = self::createClient();
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_WITH_FAVORITES);

        $crawler = $browser->request('GET', self::PAGE . PuzzleSolvingTimeFixture::TIME_08);
        self::assertResponseIsSuccessful();
        self::assertSame('other', $crawler->filter('h1')->attr('data-say'));
        self::assertCount(0, $crawler->filter('turbo-frame#result-board, turbo-frame#result-month, [data-testid="result-share-entry"], [data-testid="result-faster"]'));

        foreach (['board', 'month'] as $part) {
            $browser->request('GET', '/en/result/' . PuzzleSolvingTimeFixture::TIME_08 . '/' . $part);
            self::assertResponseStatusCodeSame(404);
        }
    }

    public function testTheFirstResultIsSaidToBeTheFirstOnlyWhenNothingElseIsKnown(): void
    {
        $browser = self::createClient();
        $database = $this->database($browser);
        $database->executeStatement('DELETE FROM puzzle_solving_time WHERE id <> :pair AND (player_id = :id OR team::text LIKE :member)', ['pair' => PuzzleSolvingTimeFixture::TIME_12, 'id' => PlayerFixture::PLAYER_WITH_FAVORITES, 'member' => '%' . PlayerFixture::PLAYER_WITH_FAVORITES . '%']);
        $database->executeStatement('UPDATE puzzle_solving_time SET player_id = :id, first_attempt = true WHERE id = :time', ['id' => PlayerFixture::PLAYER_WITH_FAVORITES, 'time' => PuzzleSolvingTimeFixture::TIME_08]);
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_WITH_FAVORITES);

        $say = static fn (): null|string => $browser->request('GET', self::PAGE . PuzzleSolvingTimeFixture::TIME_08)->filter('h1')->attr('data-say');
        self::assertSame('first_result', $say());

        // A pair's result saved by the other one
        $database->executeStatement("UPDATE puzzle_solving_time SET team = jsonb_set(team::jsonb, '{puzzlers}', (team::jsonb -> 'puzzlers') || jsonb_build_array(jsonb_build_object('player_id', :id::text, 'player_name', null)))::json WHERE id = :pair", ['id' => PlayerFixture::PLAYER_WITH_FAVORITES, 'pair' => PuzzleSolvingTimeFixture::TIME_12]);
        self::assertNotSame('first_result', $say());
    }

    public function testWhoKeepsOutOfTheRankingsGetsNoBoard(): void
    {
        $browser = self::createClient();
        $this->database($browser)->executeStatement('UPDATE player SET ranking_opted_out = true WHERE id = :id', ['id' => PlayerFixture::PLAYER_REGULAR]);
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_REGULAR);

        $crawler = $browser->request('GET', self::PAGE . PuzzleSolvingTimeFixture::TIME_08);
        self::assertResponseIsSuccessful();
        self::assertCount(0, $crawler->filter('#result-board'));
        $browser->request('GET', '/en/result/' . PuzzleSolvingTimeFixture::TIME_08 . '/board');
        self::assertResponseStatusCodeSame(404);
    }

    public function testTheBoardNamesOnlyPeopleTheViewerFollowsAndMaySee(): void
    {
        $browser = self::createClient();
        // Follows Jane (private) and Michael, all of them with a time on the puzzle
        $this->database($browser)->executeStatement(
            'UPDATE player SET favorite_players = :people WHERE id = :id',
            ['people' => json_encode([PlayerFixture::PLAYER_PRIVATE, PlayerFixture::PLAYER_WITH_FAVORITES]), 'id' => PlayerFixture::PLAYER_REGULAR],
        );
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_REGULAR);

        $crawler = $browser->request('GET', '/en/result/' . PuzzleSolvingTimeFixture::TIME_01 . '/board');
        self::assertResponseIsSuccessful();
        $html = (string) $browser->getResponse()->getContent();

        self::assertCount(1, $crawler->filter('.rp-field[role="img"] path, .rp-seats[role="img"]'));
        self::assertStringContainsString(PlayerFixture::PLAYER_WITH_FAVORITES_NAME, $crawler->filter('.rp-people-list')->text());
        self::assertSame('/en/puzzler-card/' . PlayerFixture::PLAYER_WITH_FAVORITES, $crawler->filter('.rp-people-list a')->attr('data-player-card'));
        self::assertSame(['', ''], $crawler->filter('.rp-people-list .lb-avatar-flag')->each(static fn (Crawler $flag): string => $flag->text()), 'nobody has a photo: whole flags');
        self::assertStringNotContainsString(PlayerFixture::PLAYER_PRIVATE, $html, 'a private player is never named, not even by an id');
        self::assertStringNotContainsString(PlayerFixture::PLAYER_WITH_STRIPE, $html, 'nobody the viewer does not follow');
    }

    /**
     * Anybody signed in can open the page of any result: of a player they may not see it tells neither the day nor how
     */
    public function testAHiddenPlayersResultTellsAStrangerNoDetails(): void
    {
        $browser = self::createClient();
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_WITH_STRIPE);
        $crawler = $browser->request('GET', self::PAGE . PuzzleSolvingTimeFixture::TIME_02);
        self::assertResponseIsSuccessful();

        self::assertCount(0, $crawler->filter('.rp-tags *'));
        self::assertDoesNotMatchRegularExpression('/\d{4}/', $crawler->filter('.rp-meta')->text());
        self::assertStringNotContainsString(PlayerFixture::PLAYER_PRIVATE, (string) $browser->getResponse()->getContent());
        self::assertStringNotContainsString('Jane Smith', (string) $browser->getResponse()->getContent());
    }

    /**
     * The picker opens on the page (result_photo_controller.js); without the script the button opens the edit form
     */
    public function testAPhotoIsAddedRightOnThePageWhileThereIsRoom(): void
    {
        $browser = self::createClient();
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_REGULAR);
        $hero = $browser->request('GET', self::PAGE . PuzzleSolvingTimeFixture::TIME_08)->filter('[data-testid="result-hero"]');
        self::assertResponseIsSuccessful();

        $button = $hero->filter('[data-testid="result-photo-add"]');
        self::assertSame('Add your photo', trim($button->text()));
        self::assertStringContainsString(PuzzleSolvingTimeFixture::TIME_08, (string) $button->attr('href'));
        self::assertSame('/en/result/' . PuzzleSolvingTimeFixture::TIME_08 . '/picture/photo', $hero->attr('data-result-photo-url-value'));
        self::assertSame('5', $hero->attr('data-result-photo-room-value'));
        self::assertStringContainsString('Only you see it', (string) $hero->attr('data-result-photo-texts-value'));

        $this->database($browser)->executeStatement("UPDATE puzzle_solving_time SET finished_puzzle_photo = 'own.jpg' WHERE id = :id", ['id' => PuzzleSolvingTimeFixture::TIME_08]);
        $hero = $browser->request('GET', self::PAGE . PuzzleSolvingTimeFixture::TIME_08)->filter('[data-testid="result-hero"]');
        self::assertSame('Add more photos', trim($hero->filter('[data-testid="result-photo-add"]')->text()));
        self::assertSame('4', $hero->attr('data-result-photo-room-value'));

        // Somebody else's result
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_ADMIN);
        $html = $browser->request('GET', self::PAGE . PuzzleSolvingTimeFixture::TIME_08)->filter('[data-testid="result-hero"]')->outerHtml();
        self::assertStringNotContainsString('result-photo', $html);
    }

    private function database(KernelBrowser $browser): Connection
    {
        return $browser->getContainer()->get(Connection::class);
    }
}
