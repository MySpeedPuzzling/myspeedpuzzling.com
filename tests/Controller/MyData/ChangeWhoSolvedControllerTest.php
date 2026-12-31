<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Controller\MyData;

use Doctrine\DBAL\Connection;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PuzzleSolvingTimeFixture;
use SpeedPuzzling\Web\Tests\TestClock;
use SpeedPuzzling\Web\Tests\TestingLogin;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * The boxes of My data's results, the "Who solved these?" sheet and its answers. What changes and what stays is
 * ChangeWhoSolvedResultsHandlerTest's; the ticking itself ResultSelectionScriptTest's.
 */
final class ChangeWhoSolvedControllerTest extends WebTestCase
{
    private const string URL = '/en/my-data/results/who-solved';
    private const string TIME = PuzzleSolvingTimeFixture::TIME_06;
    private const array FRAME = ['HTTP_ORIGIN' => 'http://localhost', 'HTTP_TURBO_FRAME' => 'modal-frame', 'HTTP_ACCEPT' => 'text/vnd.turbo-stream.html, text/html'];

    public function testTheTableOffersTheBoxesAndTheSheetSavesThePeople(): void
    {
        $browser = self::createClient();
        $browser->disableReboot();
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_REGULAR);

        $page = $browser->request('GET', '/en/my-data');
        self::assertResponseIsSuccessful();
        // One box in the table, one in the phone's list
        self::assertCount(2, $page->filter('input[data-result-selection-target="checkbox"][value="' . self::TIME . '"]'));
        self::assertCount(1, $page->filter('[data-testid="my-data-selection-bar"][hidden]'));
        self::assertCount(0, $browser->request('GET', '/en/my-data?tab=puzzles')->filter('[data-result-selection-target]'));

        // The bar's post opens the sheet with nothing saved
        $sheet = $browser->request('POST', self::URL, ['_token' => 'csrf-token', 'timeIds' => [self::TIME], 'return' => '/en/my-data?type=solo'], [], self::FRAME);
        self::assertResponseIsSuccessful();
        self::assertSame([self::TIME], $sheet->filter('[data-testid="who-solved-form"] input[name="timeIds[]"]')->extract(['value']));
        self::assertStringContainsString('Who solved this result?', $sheet->filter('.modal-title')->text());
        self::assertCount(1, $sheet->filter('[data-controller="copuzzler-picker"]'));
        self::assertSame('solo', $this->typeOf($browser));

        // Nobody picked is asked about, never read as alone
        $browser->request('POST', self::URL, ['_token' => 'csrf-token', 'confirm' => '1', 'timeIds' => [self::TIME]], [], self::FRAME);
        self::assertResponseStatusCodeSame(422);
        self::assertSelectorExists('[data-testid="who-solved-problem"]');

        $browser->request('POST', self::URL, ['_token' => 'csrf-token', 'confirm' => '1', 'timeIds' => [self::TIME], 'group_players' => [str_repeat('a', 251)]], [], self::FRAME);
        self::assertResponseStatusCodeSame(422);
        self::assertSelectorTextContains('[data-testid="who-solved-problem"]', 'use at most 250 characters');

        $browser->request('POST', self::URL, ['_token' => 'csrf-token', 'confirm' => '1', 'timeIds' => [self::TIME], 'group_players' => ['Nicole <b>K</b>']], [], self::FRAME);
        self::assertResponseIsSuccessful();
        self::assertStringContainsString('<turbo-stream action="refresh" scroll="preserve">', (string) $browser->getResponse()->getContent());
        self::assertSame('duo', $this->typeOf($browser));
        self::assertSelectorTextContains('body', '1 result changed.', $browser->request('GET', '/en/my-data')->text());

        // Without the modal: back where the player was
        $browser->request('POST', self::URL, ['_token' => 'csrf-token', 'confirm' => '1', 'alone' => '1', 'timeIds' => [self::TIME], 'return' => '/en/my-data?type=duo'], [], ['HTTP_ORIGIN' => 'http://localhost']);
        self::assertResponseRedirects('/en/my-data?type=duo', 303);
        self::assertSame('solo', $this->typeOf($browser));
    }

    public function testSomebodyWhoCanNotBeAddedIsNeverNamed(): void
    {
        $browser = self::createClient();
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_REGULAR);
        $database = $browser->getContainer()->get(Connection::class);
        $database->executeStatement(
            'INSERT INTO user_block (id, blocker_id, blocked_id, blocked_at) VALUES (:id, :partner, :me, ' . TestClock::SQL_NOW . ')',
            ['id' => Uuid::uuid7()->toString(), 'partner' => PlayerFixture::PLAYER_WITH_STRIPE, 'me' => PlayerFixture::PLAYER_REGULAR],
        );
        $code = $database->fetchOne('SELECT code FROM player WHERE id = :id', ['id' => PlayerFixture::PLAYER_WITH_STRIPE]);
        self::assertIsString($code);

        $browser->request('POST', self::URL, ['_token' => 'csrf-token', 'confirm' => '1', 'timeIds' => [self::TIME], 'group_players' => ['#' . $code]], [], self::FRAME);

        self::assertResponseStatusCodeSame(422);
        self::assertSelectorTextContains('[data-testid="who-solved-problem"]', 'One of the people you picked cannot be added');
    }

    public function testAGuestOfTheSiteIsSentToSignIn(): void
    {
        $browser = self::createClient();
        $browser->request('POST', self::URL, ['_token' => 'csrf-token', 'timeIds' => [self::TIME]], [], self::FRAME);

        self::assertStringContainsString('/login', (string) $browser->getResponse()->headers->get('Location'));
    }

    private function typeOf(KernelBrowser $browser): mixed
    {
        return $browser->getContainer()->get(Connection::class)->fetchOne('SELECT puzzling_type FROM puzzle_solving_time WHERE id = :id', ['id' => self::TIME]);
    }
}
