<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Controller;

use DateTimeImmutable;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use SpeedPuzzling\Web\Entity\PuzzleSolvingTime;
use SpeedPuzzling\Web\Results\TimePredictionResult;
use SpeedPuzzling\Web\Services\PuzzleIntelligence\TimePredictionCalculator;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PuzzleIntelligenceFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PuzzleSolvingTimeFixture;
use SpeedPuzzling\Web\Tests\TestClock;
use SpeedPuzzling\Web\Tests\TestingLogin;
use SpeedPuzzling\Web\Value\ShownPredictionModel;
use SpeedPuzzling\Web\Value\SolvingTimePrediction;
use SpeedPuzzling\Web\Value\TimePredictionSource;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

final class AddedTimeRecapControllerTest extends WebTestCase
{
    private const string IOS_USER_AGENT = 'Mozilla/5.0 (iPhone; CPU iPhone OS 18_0 like Mac OS X) AppleWebKit/605.1.15 (KHTML, like Gecko) Mobile/15E148 MySpeedPuzzling iOS/1.0.0; build/1200; Hotwire Native iOS; Turbo Native iOS; bridge-components: [button top-bar]';
    private const string ANDROID_USER_AGENT = 'MySpeedPuzzling Android; Hotwire Native Android; Turbo Native Android; bridge-components: [button overlay]; Mozilla/5.0 (Linux; Android 15; Pixel 8; wv) AppleWebKit/537.36 (KHTML, like Gecko) Version/4.0 Chrome/131.0.0.0 Mobile Safari/537.36';

    public function testAnonymousUserIsRedirectedToLogin(): void
    {
        $browser = self::createClient();

        $browser->request('GET', '/en/time-added/' . PuzzleSolvingTimeFixture::TIME_01);

        $this->assertResponseRedirects();
    }

    public function testLoggedInUserCanAccessPage(): void
    {
        $browser = self::createClient();

        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_REGULAR);

        $browser->request('GET', '/en/time-added/' . PuzzleSolvingTimeFixture::TIME_01);

        $this->assertResponseIsSuccessful();
    }

    public function testCollectionCtaIsHiddenWhenPuzzleIsAlreadyInCollection(): void
    {
        $browser = self::createClient();

        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_REGULAR);

        $browser->request('GET', '/en/time-added/' . PuzzleSolvingTimeFixture::TIME_01);

        $this->assertResponseIsSuccessful();
        $this->assertSelectorNotExists('#recap-collection-cta');
    }

    public function testCollectionCtaIsHiddenWhenPuzzleIsBorrowed(): void
    {
        $browser = self::createClient();

        // TIME_42: PLAYER_WITH_STRIPE solved a puzzle they only borrowed
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_WITH_STRIPE);

        $browser->request('GET', '/en/time-added/' . PuzzleSolvingTimeFixture::TIME_42);

        $this->assertResponseIsSuccessful();
        $this->assertSelectorNotExists('#recap-collection-cta');
    }

    public function testNonMemberGetsOneClickFormForSystemCollection(): void
    {
        $browser = self::createClient();

        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_REGULAR);

        $crawler = $browser->request('GET', '/en/time-added/' . PuzzleIntelligenceFixture::INTEL_TIME_13);

        $this->assertResponseIsSuccessful();
        $this->assertSelectorExists('#recap-collection-cta form button[type=submit]');
        $this->assertSelectorNotExists('#recap-collection-cta a[data-turbo-frame="modal-frame"]');

        // The one-click form must really add the puzzle - its field names come from the form type
        $browser->submit($crawler->filter('#recap-collection-cta form')->form());
        $this->assertResponseRedirects();

        $browser->request('GET', '/en/time-added/' . PuzzleIntelligenceFixture::INTEL_TIME_13);
        $this->assertSelectorNotExists('#recap-collection-cta');
    }

    public function testMemberGetsCollectionPickerModalLink(): void
    {
        $browser = self::createClient();

        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_WITH_STRIPE);

        $crawler = $browser->request('GET', '/en/time-added/' . PuzzleIntelligenceFixture::INTEL_TIME_11);

        $this->assertResponseIsSuccessful();

        $link = $crawler->filter('#recap-collection-cta a[data-turbo-frame="modal-frame"]');
        self::assertCount(1, $link);
        self::assertStringContainsString('context=recap', (string) $link->attr('href'));
        $this->assertSelectorNotExists('#recap-collection-cta form');
    }

    /**
     * TIME_42 = 7000 s (1:56:40), PLAYER_WITH_STRIPE (member), solo, added 5 days ago on the day it was solved
     *
     * @return iterable<string, array{TimePredictionResult, int, non-empty-string, non-empty-string, non-empty-string}>
     */
    public static function storedWindows(): iterable
    {
        yield 'inside the shown window: right on your pace' => [
            new TimePredictionResult(7100, 6800, 7400, 1.0, range80LowSeconds: 6400, range80HighSeconds: 7900),
            3,
            'inside',
            'Right on your pace',
            'landed in your 1h 53min – 2h 3min window.',
        ];
        yield 'a first try faster than the window: the margin ahead, positively' => [
            new TimePredictionResult(7500, 7200, 7800, 1.0),
            3,
            'ahead',
            '3 min ahead of your window',
            'A faster first try than we expected. Nice margin.',
        ];
        yield 'a repeat faster than the window: ahead, nice progress' => [
            new TimePredictionResult(7500, 7200, 7800, 1.0, isPersonalized: true, personalSolveCount: 1, predictedAttemptNumber: 2, lastTimeSeconds: 7600),
            3,
            'ahead',
            '3 min ahead of your window',
            'beat your 2h – 2h 10min window. Nice progress.',
        ];
        yield 'just past the window: calm, the distance past the window\'s end' => [
            new TimePredictionResult(6600, 6400, 6950, 1.0, isPersonalized: true, personalSolveCount: 1, predictedAttemptNumber: 2, lastTimeSeconds: 6900),
            3,
            'past',
            'Just past your window',
            '40s over 1h 56min. Every time you add makes the next prediction sharper.',
        ];
        yield 'far past the window: still encouraging' => [
            new TimePredictionResult(6250, 6000, 6500, 1.0),
            3,
            'past',
            'A tougher one this time',
            '9 min over 1h 48min.',
        ];
        // Stored by a model before the calibrated windows (v2): no "1 in 2" claim
        yield 'an uncalibrated window: inside, no half claim' => [
            new TimePredictionResult(7100, 6800, 7400, 1.0),
            2,
            'inside',
            'Right on your pace',
            'landed in your 1h 53min – 2h 3min window.',
        ];
    }

    /**
     * @param non-empty-string $outcome
     * @param non-empty-string $headline
     * @param non-empty-string $detail
     */
    #[DataProvider('storedWindows')]
    public function testTheCardReadsTheSolveAgainstTheShownWindow(TimePredictionResult $result, int $modelVersion, string $outcome, string $headline, string $detail): void
    {
        $browser = self::createClient();
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_WITH_STRIPE);
        self::storePrediction($browser, $result, $modelVersion);

        $crawler = $browser->request('GET', '/en/time-added/' . PuzzleSolvingTimeFixture::TIME_42);

        $this->assertResponseIsSuccessful();
        $card = $crawler->filter('[data-testid="recap-prediction"]');
        self::assertCount(1, $card);
        self::assertSame($outcome, $card->attr('data-outcome'));
        self::assertSame($headline, $crawler->filter('[data-testid="recap-prediction-headline"]')->text());
        self::assertStringContainsString($detail, $crawler->filter('[data-testid="recap-prediction-detail"]')->text());

        // The bar: the window as an image with words, the 80 % band only when the prediction has one
        $bar = $crawler->filter('[data-testid="recap-prediction-bar"]');
        self::assertSame('img', $bar->attr('role'));
        self::assertStringStartsWith('Window ', (string) $bar->attr('aria-label'));
        self::assertCount($result->range80LowSeconds !== null ? 1 : 0, $bar->filter('.recap-prediction__band80'));
        self::assertCount(1, $bar->filter('.recap-prediction__dot--' . ($outcome === 'past' ? 'slate' : 'mint')));

        $content = (string) $browser->getResponse()->getContent();
        self::assertStringNotContainsString('than predicted', $content);
        self::assertStringNotContainsString('slower than likely', $content);

        if ($modelVersion < TimePredictionCalculator::FIRST_CALIBRATED_WINDOW_MODEL_VERSION) {
            self::assertStringNotContainsString('1 in 2', $content);
        } else {
            self::assertStringContainsString('1 in 2', $crawler->filter('[data-testid="recap-prediction-facts"]')->text());
        }
    }

    public function testARepeatSaysWhatItRestedOnAndWhy(): void
    {
        $browser = self::createClient();
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_WITH_STRIPE);
        self::storePrediction($browser, new TimePredictionResult(7300, 6900, 7700, 1.0, isPersonalized: true, personalSolveCount: 1, predictedAttemptNumber: 2, lastTimeSeconds: 8000, range80LowSeconds: 6500, range80HighSeconds: 8100), 3);

        $crawler = $browser->request('GET', '/en/time-added/' . PuzzleSolvingTimeFixture::TIME_42);

        $this->assertResponseIsSuccessful();
        self::assertSame('Prediction · attempt #2', $crawler->filter('.recap-prediction__eyebrow')->text());
        self::assertSame('From your earlier solve of this puzzle', $crawler->filter('[data-testid="recap-prediction-basis"]')->text());

        // The web: "Why?" expands in place
        $why = $crawler->filter('details[data-testid="recap-prediction-why"]');
        self::assertCount(1, $why);
        $facts = $crawler->filter('[data-testid="recap-prediction-facts"]')->text();
        self::assertStringContainsString('2:13:20', $facts);
        self::assertStringContainsString('Your first time on this puzzle', $facts);
        // (8000 - 7300) / 8000 = 8.75 %
        self::assertStringContainsString('≈ 9 %', $facts);
        self::assertStringContainsString('the light band holds 8 in 10', $facts);
        self::assertCount(1, $crawler->filter('[data-testid="recap-prediction-facts"] a[href="/en/methodology"]'));
        self::assertStringNotContainsString('tuned to puzzles like this', (string) $browser->getResponse()->getContent());
    }

    public function testAFirstTryFromThePictureSaysSo(): void
    {
        $browser = self::createClient();
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_WITH_STRIPE);
        self::storePrediction($browser, new TimePredictionResult(7100, 6800, 7400, 1.12, range80LowSeconds: 6400, range80HighSeconds: 7900), 3);
        self::storeSideRow('statistical', 3, 'image', 0, 'scaled_500', 1.12);

        $crawler = $browser->request('GET', '/en/time-added/' . PuzzleSolvingTimeFixture::TIME_42);

        $this->assertResponseIsSuccessful();
        self::assertSame('Prediction · first try', $crawler->filter('.recap-prediction__eyebrow')->text());
        self::assertSame('Your pace from other sizes × what the picture suggests', $crawler->filter('[data-testid="recap-prediction-basis"]')->text());
        $facts = $crawler->filter('[data-testid="recap-prediction-facts"]')->text();
        self::assertStringContainsString('≈ 12 %', $facts);
        self::assertStringContainsString('Harder than an average 1500-pc puzzle · from what the picture suggests', $facts);
    }

    public function testAFirstTryOfTheCandidateModelIsTunedToPuzzlesLikeThis(): void
    {
        $browser = self::createClient();
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_WITH_STRIPE);
        self::storePrediction($browser, new TimePredictionResult(7100, 6800, 7400, 0.9, range80LowSeconds: 6400, range80HighSeconds: 7900), ShownPredictionModel::CANDIDATE_VERSION);
        self::storeSideRow('candidate', ShownPredictionModel::CANDIDATE_VERSION, 'solves', 14, 'own', 0.9);

        $crawler = $browser->request('GET', '/en/time-added/' . PuzzleSolvingTimeFixture::TIME_42);

        $this->assertResponseIsSuccessful();
        self::assertSame('Your 1500-pc pace × how 14 players did on it · tuned to puzzles like this', $crawler->filter('[data-testid="recap-prediction-basis"]')->text());
        self::assertStringContainsString('Easier than an average 1500-pc puzzle · from 14 players', $crawler->filter('[data-testid="recap-prediction-facts"]')->text());
    }

    public function testABackDatedSolveGetsNoVerdict(): void
    {
        $browser = self::createClient();
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_WITH_STRIPE);
        self::storePrediction($browser, new TimePredictionResult(6250, 6000, 6500, 1.0), 3);

        /** @var Connection $database */
        $database = self::getContainer()->get(Connection::class);
        $database->executeStatement(
            "UPDATE puzzle_solving_time SET finished_at = tracked_at - INTERVAL '30 days' WHERE id = :id",
            ['id' => PuzzleSolvingTimeFixture::TIME_42],
        );

        $crawler = $browser->request('GET', '/en/time-added/' . PuzzleSolvingTimeFixture::TIME_42);

        $this->assertResponseIsSuccessful();
        self::assertSame('back_then', $crawler->filter('[data-testid="recap-prediction"]')->attr('data-outcome'));
        self::assertSame('Your window back then', $crawler->filter('[data-testid="recap-prediction-headline"]')->text());
        $content = (string) $browser->getResponse()->getContent();
        self::assertStringNotContainsString('Just past', $content);
        self::assertStringNotContainsString('A tougher one this time', $content);
        self::assertStringNotContainsString('ahead of your window', $content);
    }

    public function testThePlayerSeesTheirNextTry(): void
    {
        $browser = self::createClient();
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_WITH_STRIPE);
        self::storePrediction($browser, new TimePredictionResult(7100, 6800, 7400, 1.0), 3);

        $crawler = $browser->request('GET', '/en/time-added/' . PuzzleSolvingTimeFixture::TIME_42);

        $this->assertResponseIsSuccessful();
        // After this solve the next try is a repeat: the puzzle page's own prediction
        $next = $crawler->filter('[data-testid="recap-prediction-next"]');
        self::assertCount(1, $next);
        self::assertStringContainsString('Your next try', $next->text());
        self::assertStringContainsString('likely ', $next->text());
        self::assertMatchesRegularExpression('/≈ \d/', $next->filter('.recap-prediction__next-time')->text());
    }

    public function testTheAppsOpenWhyAsTheirSheet(): void
    {
        $browser = self::createClient();
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_WITH_STRIPE);
        self::storePrediction($browser, new TimePredictionResult(7100, 6800, 7400, 1.0, range80LowSeconds: 6400, range80HighSeconds: 7900), 3);

        $crawler = $browser->request('GET', '/en/time-added/' . PuzzleSolvingTimeFixture::TIME_42, server: ['HTTP_USER_AGENT' => self::IOS_USER_AGENT]);

        $this->assertResponseIsSuccessful();
        self::assertCount(0, $crawler->filter('details[data-testid="recap-prediction-why"]'));
        $link = $crawler->filter('[data-testid="recap-prediction-why-link"]');
        self::assertSame('/en/time-added/' . PuzzleSolvingTimeFixture::TIME_42 . '/prediction', $link->attr('href'));

        $crawler = $browser->request('GET', '/en/time-added/' . PuzzleSolvingTimeFixture::TIME_42, server: ['HTTP_USER_AGENT' => self::ANDROID_USER_AGENT]);
        self::assertCount(0, $crawler->filter('details[data-testid="recap-prediction-why"]'));
        self::assertCount(1, $crawler->filter('[data-testid="recap-prediction-why-link"]'));

        $crawler = $browser->request('GET', '/en/time-added/' . PuzzleSolvingTimeFixture::TIME_42 . '/prediction', server: ['HTTP_USER_AGENT' => self::IOS_USER_AGENT]);
        $this->assertResponseIsSuccessful();
        self::assertStringContainsString('1 in 2', $crawler->filter('[data-testid="recap-prediction-sheet"]')->text());
        self::assertSelectorExists('meta[name="robots"][content="noindex, nofollow"]');
    }

    public function testWhyIsForMembersOnly(): void
    {
        $browser = self::createClient();
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_REGULAR);

        $browser->request('GET', '/en/time-added/' . PuzzleSolvingTimeFixture::TIME_42 . '/prediction');

        $this->assertResponseStatusCodeSame(404);
    }

    public function testNonMembersGetTheLockedTeaser(): void
    {
        $browser = self::createClient();
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_REGULAR);

        $crawler = $browser->request('GET', '/en/time-added/' . PuzzleSolvingTimeFixture::TIME_01);

        $this->assertResponseIsSuccessful();
        self::assertCount(1, $crawler->filter('[data-testid="recap-prediction-locked"] [data-bs-target="#membersExclusiveModal"]'));
        self::assertCount(0, $crawler->filter('[data-testid="recap-prediction"]'));
        self::assertCount(0, $crawler->filter('[data-testid="recap-prediction-next"]'));
    }

    /**
     * Another member (not the player, not an admin) sees the window, the bar and a neutral headline - nothing of the
     * player's history: no basis, no "Why?" facts (earlier times, dates, the expected speed-up), no next try
     */
    public function testAnotherMemberSeesTheWindowButNoneOfThePlayersHistory(): void
    {
        $browser = self::createClient();
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_WITH_STRIPE);
        self::storePrediction($browser, new TimePredictionResult(7300, 6900, 7700, 1.0, isPersonalized: true, personalSolveCount: 1, predictedAttemptNumber: 2, lastTimeSeconds: 8000, range80LowSeconds: 6500, range80HighSeconds: 8100), 3);
        self::moveTime42To(PlayerFixture::PLAYER_ADMIN);

        $crawler = $browser->request('GET', '/en/time-added/' . PuzzleSolvingTimeFixture::TIME_42);

        $this->assertResponseIsSuccessful();
        self::assertSame('inside', $crawler->filter('[data-testid="recap-prediction"]')->attr('data-outcome'));
        self::assertSame('Right on pace', $crawler->filter('[data-testid="recap-prediction-headline"]')->text());
        self::assertMatchesRegularExpression('/landed in the .+ window\.$/', $crawler->filter('[data-testid="recap-prediction-detail"]')->text());
        self::assertMatchesRegularExpression('/^Window .+, time .+$/', (string) $crawler->filter('[data-testid="recap-prediction-bar"]')->attr('aria-label'));
        self::assertCount(0, $crawler->filter('[data-testid="recap-prediction-basis"]'));
        self::assertCount(0, $crawler->filter('[data-testid="recap-prediction-why"]'));
        self::assertCount(0, $crawler->filter('[data-testid="recap-prediction-facts"]'));
        self::assertCount(0, $crawler->filter('[data-testid="recap-prediction-next"]'));
        $content = (string) $browser->getResponse()->getContent();
        self::assertStringNotContainsString('2:13:20', $content);
        self::assertStringNotContainsString('Your first time', $content);
        self::assertStringNotContainsString('your window', $content);

        // Nor in the apps: no "Why?" link, and the sheet's page is not theirs
        $crawler = $browser->request('GET', '/en/time-added/' . PuzzleSolvingTimeFixture::TIME_42, server: ['HTTP_USER_AGENT' => self::IOS_USER_AGENT]);
        self::assertCount(0, $crawler->filter('[data-testid="recap-prediction-why-link"]'));

        $browser->request('GET', '/en/time-added/' . PuzzleSolvingTimeFixture::TIME_42 . '/prediction');
        $this->assertResponseStatusCodeSame(404);
    }

    /**
     * An admin sees exactly what the player saw (that is how claims are looked into) - but never the player's next try
     */
    public function testAnAdminSeesTheWholeCardOfAnotherPlayer(): void
    {
        $browser = self::createClient();
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_ADMIN);
        self::storePrediction($browser, new TimePredictionResult(7300, 6900, 7700, 1.0, isPersonalized: true, personalSolveCount: 1, predictedAttemptNumber: 2, lastTimeSeconds: 8000, range80LowSeconds: 6500, range80HighSeconds: 8100), 3);

        $crawler = $browser->request('GET', '/en/time-added/' . PuzzleSolvingTimeFixture::TIME_42);

        $this->assertResponseIsSuccessful();
        self::assertSame('Right on your pace', $crawler->filter('[data-testid="recap-prediction-headline"]')->text());
        self::assertSame('From your earlier solve of this puzzle', $crawler->filter('[data-testid="recap-prediction-basis"]')->text());
        self::assertStringContainsString('2:13:20', $crawler->filter('[data-testid="recap-prediction-facts"]')->text());
        self::assertCount(0, $crawler->filter('[data-testid="recap-prediction-next"]'));

        $crawler = $browser->request('GET', '/en/time-added/' . PuzzleSolvingTimeFixture::TIME_42 . '/prediction');
        $this->assertResponseIsSuccessful();
        self::assertStringContainsString('2:13:20', $crawler->filter('[data-testid="recap-prediction-facts"]')->text());
    }

    /**
     * Another member gets no card at all of a player whose profile is hidden from them or who keeps out of the
     * rankings; an admin still sees the whole card
     *
     * @return iterable<string, array{string, null|string}>
     */
    public static function hiddenOwners(): iterable
    {
        yield 'private profile' => [PlayerFixture::PLAYER_PRIVATE, null];
        yield 'out of the rankings' => [PlayerFixture::PLAYER_ADMIN, 'ranking_opted_out'];
    }

    #[DataProvider('hiddenOwners')]
    public function testAnotherMemberGetsNoCardOfAHiddenPlayer(string $owner, null|string $flag): void
    {
        $browser = self::createClient();
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_WITH_STRIPE);
        self::storePrediction($browser, new TimePredictionResult(7300, 6900, 7700, 1.0, isPersonalized: true, personalSolveCount: 1, predictedAttemptNumber: 2, lastTimeSeconds: 8000), 3);
        self::moveTime42To($owner);

        /** @var Connection $database */
        $database = self::getContainer()->get(Connection::class);

        if ($flag !== null) {
            $database->executeStatement("UPDATE player SET {$flag} = true WHERE id = :id", ['id' => $owner]);
        }

        $crawler = $browser->request('GET', '/en/time-added/' . PuzzleSolvingTimeFixture::TIME_42);

        if ($browser->getResponse()->isSuccessful()) {
            self::assertCount(0, $crawler->filter('[data-testid^="recap-prediction"]'));
            self::assertStringNotContainsString('2:13:20', (string) $browser->getResponse()->getContent());
        } else {
            $this->assertResponseStatusCodeSame(404);
        }

        $browser->request('GET', '/en/time-added/' . PuzzleSolvingTimeFixture::TIME_42 . '/prediction');
        $this->assertResponseStatusCodeSame(404);

        // An admin investigating sees what the player saw
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_ADMIN);

        if ($owner === PlayerFixture::PLAYER_ADMIN) {
            return;
        }

        $crawler = $browser->request('GET', '/en/time-added/' . PuzzleSolvingTimeFixture::TIME_42);
        $this->assertResponseIsSuccessful();
        self::assertStringContainsString('2:13:20', $crawler->filter('[data-testid="recap-prediction-facts"]')->text());
    }

    public function testTheWhySheetFollowsAnAutomaticallyRemovedCopy(): void
    {
        $browser = self::createClient();
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_WITH_STRIPE);
        $removedId = '019b0000-0000-7000-8000-00000000f719';

        /** @var Connection $database */
        $database = self::getContainer()->get(Connection::class);
        self::assertFalse($database->fetchOne('SELECT id FROM puzzle_solving_time WHERE id = :id', ['id' => $removedId]));
        self::insertAutoRemoval($database, $removedId, PuzzleSolvingTimeFixture::TIME_42);

        $browser->request('GET', '/en/time-added/' . $removedId . '/prediction');

        $this->assertResponseRedirects('/en/time-added/' . PuzzleSolvingTimeFixture::TIME_42 . '/prediction', 302);
    }

    private static function insertAutoRemoval(Connection $database, string $removedTimeId, string $keptTimeId): void
    {
        $database->executeStatement(
            "INSERT INTO result_auto_removal (id, removed_time_id, kept_time_id, case_id, snapshot, removed_at, player_id)
                VALUES (gen_uuid_v7(), :removed, :kept, gen_uuid_v7(), '{}', :removedAt, :player)",
            ['removed' => $removedTimeId, 'kept' => $keptTimeId, 'removedAt' => TestClock::FROZEN_NOW, 'player' => PlayerFixture::PLAYER_WITH_STRIPE],
        );
    }

    private static function moveTime42To(string $playerId): void
    {
        /** @var Connection $database */
        $database = self::getContainer()->get(Connection::class);
        $database->executeStatement('UPDATE puzzle_solving_time SET player_id = :player WHERE id = :id', ['player' => $playerId, 'id' => PuzzleSolvingTimeFixture::TIME_42]);
    }

    public function testAPlayerWhoOptedOutSeesNoPrediction(): void
    {
        $browser = self::createClient();
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_WITH_STRIPE);
        self::storePrediction($browser, new TimePredictionResult(7100, 6800, 7400, 1.0), 3);

        /** @var Connection $database */
        $database = self::getContainer()->get(Connection::class);
        $database->executeStatement('UPDATE player SET time_predictions_opted_out = true WHERE id = :id', ['id' => PlayerFixture::PLAYER_WITH_STRIPE]);

        $crawler = $browser->request('GET', '/en/time-added/' . PuzzleSolvingTimeFixture::TIME_42);

        $this->assertResponseIsSuccessful();
        self::assertCount(1, $crawler->filter('[data-testid="recap-prediction-opted-out"]'));
        self::assertCount(0, $crawler->filter('[data-testid="recap-prediction"]'));
        self::assertCount(0, $crawler->filter('[data-testid="recap-prediction-next"]'));

        $browser->request('GET', '/en/time-added/' . PuzzleSolvingTimeFixture::TIME_42 . '/prediction');
        $this->assertResponseStatusCodeSame(404);
    }

    private static function storePrediction(KernelBrowser $browser, TimePredictionResult $result, int $modelVersion): void
    {
        $entityManager = $browser->getContainer()->get(EntityManagerInterface::class);
        $time = $entityManager->find(PuzzleSolvingTime::class, PuzzleSolvingTimeFixture::TIME_42);
        self::assertNotNull($time);
        $time->recordPrediction(SolvingTimePrediction::predicted($result, TimePredictionSource::Live, $modelVersion), new DateTimeImmutable('2026-10-01 12:00:00'));
        $entityManager->flush();
    }

    private static function storeSideRow(string $predictor, int $modelVersion, string $difficultySource, int $kIndices, string $paceSource, float $difficulty): void
    {
        /** @var Connection $database */
        $database = self::getContainer()->get(Connection::class);
        $database->executeStatement(
            <<<'SQL'
            INSERT INTO solving_time_prediction (id, time_id, predictor, model_version, source, predictable, method, predicted_seconds,
                range50_low, range50_high, difficulty_used, difficulty_source, k_indices, pace_source, computed_at)
            VALUES (gen_uuid_v7(), :timeId, :predictor, :modelVersion, 'live', true, 'statistical', 7100, 6800, 7400,
                :difficulty, :difficultySource, :k, :paceSource, :computedAt)
            ON CONFLICT (time_id, predictor, model_version) DO UPDATE SET difficulty_source = EXCLUDED.difficulty_source,
                k_indices = EXCLUDED.k_indices, pace_source = EXCLUDED.pace_source, difficulty_used = EXCLUDED.difficulty_used
            SQL,
            [
                'timeId' => PuzzleSolvingTimeFixture::TIME_42,
                'computedAt' => TestClock::FROZEN_NOW,
                'predictor' => $predictor,
                'modelVersion' => $modelVersion,
                'difficulty' => $difficulty,
                'difficultySource' => $difficultySource,
                'k' => $kIndices,
                'paceSource' => $paceSource,
            ],
        );
    }

    /**
     * After an edit the recap shows the edited card: its URL changes with what the card shows, so neither the
     * browser nor the service worker can show the card of before (docs/features/result-share-image.md)
     */
    public function testTheShareCardsAddressChangesWithWhatItShows(): void
    {
        $browser = self::createClient();
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_REGULAR);

        $crawler = $browser->request('GET', '/en/time-added/' . PuzzleSolvingTimeFixture::TIME_01);
        $this->assertResponseIsSuccessful();
        $before = $crawler->filter('img[src*="/result-image/"]')->attr('src');
        self::assertIsString($before);
        // The tracker's own card (`e=`): drawn over their photo whether it is shown to others or not (result-photos.md §4)
        self::assertMatchesRegularExpression('#^/result-image/' . PuzzleSolvingTimeFixture::TIME_01 . '\?v=[0-9a-f]{16}&e=[0-9a-f]{32}$#', $before);
        // The dead corner Share is gone (Jan 2026-12-11): the link under the card opens the share sheet
        self::assertCount(0, $crawler->filter('[data-controller="share-image"]'));
        self::assertCount(1, $crawler->filter('.recap-story-share [data-testid="result-share-open"]'));

        $crawler = $browser->request('GET', '/en/time-added/' . PuzzleSolvingTimeFixture::TIME_01);
        self::assertSame($before, $crawler->filter('img[src*="/result-image/"]')->attr('src'), 'the same card, the same address');

        /** @var Connection $database */
        $database = self::getContainer()->get(Connection::class);
        $database->executeStatement(
            'UPDATE puzzle_solving_time SET seconds_to_solve = seconds_to_solve + 61 WHERE id = :id',
            ['id' => PuzzleSolvingTimeFixture::TIME_01],
        );

        $crawler = $browser->request('GET', '/en/time-added/' . PuzzleSolvingTimeFixture::TIME_01);
        self::assertNotSame($before, $crawler->filter('img[src*="/result-image/"]')->attr('src'));
    }
}
