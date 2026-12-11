<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Controller\FirstTry;

use SpeedPuzzling\Web\Query\GetFirstTryTimes;
use SpeedPuzzling\Web\Tests\DataFixtures\ManufacturerFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PuzzleFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PuzzleSolvingTimeFixture;
use SpeedPuzzling\Web\Tests\FirstTryScenario;
use SpeedPuzzling\Web\Tests\PatTestHelper;
use SpeedPuzzling\Web\Tests\QueryCountAssertions;
use SpeedPuzzling\Web\Tests\TestingLogin;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * docs/features/first-try-integrity.md - the live check, the edit form, the conflicts (on the review page), the banner
 * and the API. PLAYER_REGULAR holds several first tries of PUZZLE_500_01 (TIME_01, TIME_09, ...) in the fixtures.
 */
final class FirstTryPagesTest extends WebTestCase
{
    use QueryCountAssertions;

    public function testTheLiveCheckExplainsAnOwnFirstTry(): void
    {
        $browser = self::createClient();
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_REGULAR);

        $browser->request('GET', '/en/first-try-check?puzzle=' . PuzzleFixture::PUZZLE_500_01);

        $this->assertResponseIsSuccessful();
        self::assertStringContainsString('no-store', (string) $browser->getResponse()->headers->get('Cache-Control'));
        $html = (string) $browser->getResponse()->getContent();
        self::assertStringContainsString('You already have a first try for this puzzle', $html);
        self::assertStringContainsString('first-try-check#move', $html);

        $browser->request('GET', '/en/first-try-check?resolution=move&puzzle=' . PuzzleFixture::PUZZLE_500_01);
        self::assertStringContainsString('This result becomes your first try', (string) $browser->getResponse()->getContent());
    }

    public function testTheLiveCheckIsSilentWhenThereIsNothingToSay(): void
    {
        $browser = self::createClient();
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_REGULAR);

        $browser->request('GET', '/en/first-try-check?puzzle=' . FirstTryScenario::PUZZLE);
        $this->assertResponseIsSuccessful();
        self::assertSame('', $browser->getResponse()->getContent());

        // Somebody else's result is nobody's business here
        $browser->request('GET', '/en/first-try-check?time=' . PuzzleSolvingTimeFixture::TIME_04);
        self::assertSame('', $browser->getResponse()->getContent());
    }

    public function testTheLiveCheckSaysNothingAboutAPrivateTeammate(): void
    {
        $browser = self::createClient();
        $browser->disableReboot();
        (new FirstTryScenario($browser->getContainer()))->add(PlayerFixture::PLAYER_PRIVATE_USER_ID, daysAgo: 10, firstTry: true);
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_WITH_STRIPE);

        $browser->request('GET', '/en/first-try-check?puzzle=' . FirstTryScenario::PUZZLE . '&group_players[]=%23player2');

        self::assertSame('', $browser->getResponse()->getContent(), 'Nothing at all about a private teammate');
    }

    public function testTheLiveCheckNeedsASignedInPlayer(): void
    {
        $browser = self::createClient();

        $browser->request('GET', '/en/first-try-check?puzzle=' . PuzzleFixture::PUZZLE_500_01);

        self::assertTrue($browser->getResponse()->isRedirection());
    }

    public function testEditingAnOldDuplicateOnlyPointsToTheConflictsPage(): void
    {
        $browser = self::createClient();
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_REGULAR);

        $crawler = $browser->request('GET', '/en/edit-time/' . PuzzleSolvingTimeFixture::TIME_01);

        $this->assertResponseIsSuccessful();
        $notice = $crawler->filter('[data-first-try-check-target="notice"]');
        self::assertStringContainsString('more than one result marked as a first try', $notice->text());
        self::assertCount(1, $notice->filter('a[href="/en/review-results"]'));
    }

    public function testAnEditTickingTheTagOnAnOwnDuplicateIsRefused(): void
    {
        $browser = self::createClient();
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_REGULAR);

        // TIME_07: PLAYER_REGULAR's second solve of PUZZLE_500_02, whose first try is TIME_06
        $crawler = $browser->request('GET', '/en/edit-time/' . PuzzleSolvingTimeFixture::TIME_07);

        $crawler = $browser->request('POST', '/en/edit-time/' . PuzzleSolvingTimeFixture::TIME_07, [
            'edit_puzzle_solving_time_form' => [
                '_token' => $crawler->filter('input[name="edit_puzzle_solving_time_form[_token]"]')->attr('value'),
                'mode' => 'speed_puzzling',
                'brand' => ManufacturerFixture::MANUFACTURER_RAVENSBURGER,
                'puzzle' => PuzzleFixture::PUZZLE_500_02,
                'timeHours' => '0',
                'timeMinutes' => '31',
                'timeSeconds' => '40',
                'finishedAt' => '12.07.2026',
                'firstAttempt' => '1',
                'comment' => 'Still here',
            ],
        ]);

        $this->assertResponseStatusCodeSame(422);
        self::assertStringContainsString('You already have a first try', $crawler->filter('[data-first-try-check-target="notice"]')->text());
        self::assertSame('Still here', $crawler->filter('#edit_puzzle_solving_time_form_comment')->text());
    }

    public function testTheConflictsPageResolvesAPuzzle(): void
    {
        $browser = self::createClient();
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_REGULAR);

        $crawler = $browser->request('GET', '/en/review-results');

        $this->assertResponseIsSuccessful();
        $form = $crawler->filter('form[action="/en/first-try-conflicts/' . PuzzleFixture::PUZZLE_500_01 . '/resolve"]');
        self::assertCount(1, $form);
        self::assertCount(1, $form->filter('input[name="keep"][value="' . PuzzleSolvingTimeFixture::TIME_09 . '"]'));

        $browser->request('POST', '/en/first-try-conflicts/' . PuzzleFixture::PUZZLE_500_01 . '/resolve', [
            '_token' => $form->filter('input[name="_token"]')->attr('value'),
            'keep' => PuzzleSolvingTimeFixture::TIME_09,
        ]);

        $this->assertResponseRedirects('/en/review-results');
        self::assertSame(
            [PuzzleSolvingTimeFixture::TIME_09],
            $browser->getContainer()->get(GetFirstTryTimes::class)->markedTimeIdsOf(PlayerFixture::PLAYER_REGULAR, PuzzleFixture::PUZZLE_500_01),
        );

        $crawler = $browser->followRedirect();
        self::assertStringContainsString('that result stays your first try', $crawler->text());
        self::assertCount(0, $crawler->filter('form[action="/en/first-try-conflicts/' . PuzzleFixture::PUZZLE_500_01 . '/resolve"]'));
    }

    public function testAResolveWithoutAValidTokenIsRefused(): void
    {
        $browser = self::createClient();
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_REGULAR);

        $browser->request('POST', '/en/first-try-conflicts/' . PuzzleFixture::PUZZLE_500_01 . '/resolve', [
            '_token' => 'nope',
            'keep' => 'none',
        ]);

        $this->assertResponseStatusCodeSame(403);
    }

    public function testAResolvedConflictAnsweredAgainSaysItChanged(): void
    {
        $browser = self::createClient();
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_WITH_FAVORITES);

        // PLAYER_WITH_FAVORITES has a conflict on PUZZLE_1000_01 (so the page has a token), none on PUZZLE_3000
        $crawler = $browser->request('GET', '/en/review-results');
        $token = (string) $crawler->filter('form[action$="/resolve"] input[name="_token"]')->first()->attr('value');

        $browser->request('POST', '/en/first-try-conflicts/' . FirstTryScenario::PUZZLE . '/resolve', [
            '_token' => $token,
            'keep' => 'none',
        ]);

        $this->assertResponseRedirects('/en/review-results');
        self::assertStringContainsString('This has changed in the meantime', $browser->followRedirect()->text());
    }

    public function testALateFirstTryCanBeKeptOrRemoved(): void
    {
        $browser = self::createClient();
        $browser->disableReboot();
        $scenario = new FirstTryScenario($browser->getContainer());
        $scenario->add(PlayerFixture::PLAYER_WITH_STRIPE_USER_ID, daysAgo: 10);
        $late = $scenario->add(PlayerFixture::PLAYER_WITH_STRIPE_USER_ID, daysAgo: 5, firstTry: true);
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_WITH_STRIPE);

        $crawler = $browser->request('GET', '/en/review-results');
        $removeForm = $crawler->filter('form[action="/en/first-try-conflicts/result/' . $late . '/remove"]');
        self::assertCount(1, $removeForm);

        $browser->request('POST', '/en/first-try-conflicts/result/' . $late . '/remove', [
            '_token' => $removeForm->filter('input[name="_token"]')->attr('value'),
        ]);

        $this->assertResponseRedirects('/en/review-results');
        self::assertFalse($scenario->isFirstTry($late));
    }

    public function testALateFirstTryNamesTheEarlierResultSomebodyElseSaved(): void
    {
        // Nicole's case (2026-12-10): a teammate saved a team result with her long ago, she did not remember it and
        // the row gave her only a date - it names the result, who saved it, and links to it
        $browser = self::createClient();
        $browser->disableReboot();
        $scenario = new FirstTryScenario($browser->getContainer());
        $pair = $scenario->add(FirstTryScenario::ADMIN_USER_ID, ['#player4'], daysAgo: 10);
        $scenario->add(PlayerFixture::PLAYER_WITH_STRIPE_USER_ID, daysAgo: 5, firstTry: true);
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_WITH_STRIPE);

        $crawler = $browser->request('GET', '/en/review-results');

        $this->assertResponseIsSuccessful();
        $earlier = $crawler->filter('[data-testid="first-try-late-earlier"]');
        self::assertCount(1, $earlier);
        self::assertStringContainsString('pair with Admin User', $earlier->text());
        self::assertStringContainsString('saved by Admin User', $earlier->text());
        self::assertCount(1, $earlier->filter('a[href="/en/result/' . $pair . '"]'));
        self::assertStringContainsString('Only the person who saved it can delete it.', $crawler->filter('[data-testid="first-try-late"]')->text());

        // The link opens even when the player has blocked somebody of that result since: it is their own result
        $scenario->block(PlayerFixture::PLAYER_WITH_STRIPE, PlayerFixture::PLAYER_ADMIN);
        $crawler = $browser->request('GET', '/en/review-results');
        $earlier = $crawler->filter('[data-testid="first-try-late-earlier"]');
        self::assertStringNotContainsString('Admin User', $earlier->text());
        self::assertStringContainsString('saved by somebody else', $earlier->text());

        $browser->request('GET', '/en/result/' . $pair);
        $this->assertResponseIsSuccessful();
    }

    public function testALateFirstTryOfTheirOwnEarlierSoloSaysNothingAboutWhoSavedIt(): void
    {
        $browser = self::createClient();
        $browser->disableReboot();
        $scenario = new FirstTryScenario($browser->getContainer());
        $solo = $scenario->add(PlayerFixture::PLAYER_WITH_STRIPE_USER_ID, daysAgo: 10);
        $scenario->add(PlayerFixture::PLAYER_WITH_STRIPE_USER_ID, daysAgo: 5, firstTry: true);
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_WITH_STRIPE);

        $crawler = $browser->request('GET', '/en/review-results');

        $earlier = $crawler->filter('[data-testid="first-try-late-earlier"]');
        self::assertStringContainsString('solo', $earlier->text());
        self::assertStringNotContainsString('saved by', $earlier->text());
        self::assertCount(1, $earlier->filter('a[href="/en/result/' . $solo . '"]'));
        self::assertStringNotContainsString('Only the person who saved it', $crawler->filter('[data-testid="first-try-late"]')->text());
    }

    public function testTheLiveCheckNamesAnEarlierResultSomebodyElseSaved(): void
    {
        $browser = self::createClient();
        $browser->disableReboot();
        $pair = (new FirstTryScenario($browser->getContainer()))->add(FirstTryScenario::ADMIN_USER_ID, ['#player4'], daysAgo: 10);
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_WITH_STRIPE);

        $browser->request('GET', '/en/first-try-check?' . http_build_query([
            'puzzle' => FirstTryScenario::PUZZLE,
            'first_attempt' => '1',
        ]));

        $this->assertResponseIsSuccessful();
        $html = (string) $browser->getResponse()->getContent();
        self::assertStringContainsString('Your pair result with Admin User', $html);
        self::assertStringContainsString('saved by Admin User', $html);
        self::assertStringContainsString('/en/result/' . $pair, $html);
    }

    public function testTheBannerIsForTheOwnerOnly(): void
    {
        $browser = self::createClient();
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_REGULAR);

        $crawler = $browser->request('GET', '/en/player-profile/' . PlayerFixture::PLAYER_REGULAR);

        $this->assertResponseIsSuccessful();
        $banner = $crawler->filter('[data-testid="review-results-banner"]');
        self::assertCount(1, $banner);
        self::assertCount(1, $banner->filter('a[href="/en/review-results"]'));

        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_WITH_FAVORITES);
        $this->startCountingQueries($browser);

        $crawler = $browser->request('GET', '/en/player-profile/' . PlayerFixture::PLAYER_REGULAR);

        $this->assertResponseIsSuccessful();
        self::assertCount(0, $crawler->filter('[data-testid="review-results-banner"]'));

        foreach ($this->executedSql($browser) as $sql) {
            self::assertStringNotContainsString('mine AS (', $sql, 'Somebody else\'s profile costs no first-try query');
            self::assertStringNotContainsString('result_duplicate_case', $sql, 'Somebody else\'s profile costs no review query');
        }
    }

    public function testTheHubLeavesTheFirstTryConflictsToTheProfile(): void
    {
        $browser = self::createClient();
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_REGULAR);
        $this->startCountingQueries($browser);

        $browser->request('GET', '/en/hub');

        $this->assertResponseIsSuccessful();

        // The count reads every result of the player - too much for the most visited page (duplicate-results.md)
        foreach ($this->executedSql($browser) as $sql) {
            self::assertStringNotContainsString('mine AS (', $sql, 'The Hub costs no first-try query');
        }
    }

    public function testTheOldConflictsAddressMovedToTheReviewPage(): void
    {
        $browser = self::createClient();

        $browser->request('GET', '/en/first-try-conflicts');

        $this->assertResponseRedirects('/en/review-results', 301);
    }

    public function testTheApiRefusesASecondFirstTryWithAClearMessage(): void
    {
        $browser = self::createClient();
        PatTestHelper::addBearerToken($browser, PatTestHelper::createToken($browser, PlayerFixture::PLAYER_REGULAR));

        $browser->request(
            'POST',
            '/api/v1/me/solving-times',
            server: ['CONTENT_TYPE' => 'application/json'],
            content: (string) json_encode([
                'puzzle_id' => PuzzleFixture::PUZZLE_500_01,
                'time' => '40:00',
                'first_attempt' => true,
            ]),
        );

        $this->assertResponseStatusCodeSame(422);
        $body = (string) $browser->getResponse()->getContent();
        self::assertStringContainsString('already recorded for you', $body);
        self::assertStringContainsString(PuzzleSolvingTimeFixture::TIME_01, $body);
    }

    public function testTheApiNeverTellsWhichResultOfACoPuzzlerHoldsIt(): void
    {
        $browser = self::createClient();
        PatTestHelper::addBearerToken($browser, PatTestHelper::createToken($browser, PlayerFixture::PLAYER_WITH_FAVORITES));

        $browser->request(
            'POST',
            '/api/v1/me/solving-times',
            server: ['CONTENT_TYPE' => 'application/json'],
            content: (string) json_encode([
                'puzzle_id' => PuzzleFixture::PUZZLE_1500_02,
                'time' => '59:00',
                'first_attempt' => true,
                'group_players' => ['#player4'],
            ]),
        );

        $this->assertResponseStatusCodeSame(422);
        $body = (string) $browser->getResponse()->getContent();
        self::assertStringContainsString('already recorded for a co-puzzler', $body);
        $problem = json_decode($body, true);
        self::assertIsArray($problem);
        self::assertIsString($problem['detail'] ?? null);
        self::assertDoesNotMatchRegularExpression('/[0-9a-f]{8}-[0-9a-f]{4}-/', $problem['detail'], 'No result id of somebody else');
    }

    public function testTheApiAcceptsTheSameResultWithoutTheTag(): void
    {
        $browser = self::createClient();
        PatTestHelper::addBearerToken($browser, PatTestHelper::createToken($browser, PlayerFixture::PLAYER_REGULAR));

        $browser->request(
            'POST',
            '/api/v1/me/solving-times',
            server: ['CONTENT_TYPE' => 'application/json'],
            content: (string) json_encode([
                'puzzle_id' => PuzzleFixture::PUZZLE_500_01,
                'time' => '40:00',
                'first_attempt' => false,
            ]),
        );

        $this->assertResponseIsSuccessful();
    }

    public function testTheApiRefusesTickingTheTagOnAnEdit(): void
    {
        $browser = self::createClient();
        PatTestHelper::addBearerToken($browser, PatTestHelper::createToken($browser, PlayerFixture::PLAYER_REGULAR));

        $browser->request(
            'PUT',
            '/api/v1/me/solving-times/' . PuzzleSolvingTimeFixture::TIME_07,
            server: ['CONTENT_TYPE' => 'application/json'],
            content: (string) json_encode(['time' => '31:40', 'first_attempt' => true]),
        );

        $this->assertResponseStatusCodeSame(422);
    }
}
