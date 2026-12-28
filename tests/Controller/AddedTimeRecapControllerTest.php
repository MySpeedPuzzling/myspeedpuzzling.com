<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Controller;

use DateTimeImmutable;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use SpeedPuzzling\Web\Entity\PuzzleSolvingTime;
use SpeedPuzzling\Web\Results\TimePredictionResult;
use SpeedPuzzling\Web\Services\PuzzleIntelligence\RecapTextPicker;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PuzzleIntelligenceFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PuzzleSolvingTimeFixture;
use SpeedPuzzling\Web\Tests\OwnIconFinder;
use SpeedPuzzling\Web\Tests\Query\SeedsPredictedSolves;
use SpeedPuzzling\Web\Tests\Services\PuzzleIntelligence\StoresAnOwnRecordPrediction;
use SpeedPuzzling\Web\Tests\TestClock;
use SpeedPuzzling\Web\Tests\TestingLogin;
use SpeedPuzzling\Web\Value\RecapTextSet;
use SpeedPuzzling\Web\Value\ShownPredictionModel;
use SpeedPuzzling\Web\Value\SolvingTimePrediction;
use SpeedPuzzling\Web\Value\TimePredictionSource;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Contracts\Translation\TranslatorInterface;

final class AddedTimeRecapControllerTest extends WebTestCase
{
    use SeedsPredictedSolves;
    use StoresAnOwnRecordPrediction;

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
     * TIME_42 = 7000 s (1:56:40), PLAYER_WITH_STRIPE (member), solo, added 5 days ago on the day it was solved.
     * The headline and the message are drawn by chance - the card carries their set (data-texts).
     *
     * @return iterable<string, array{TimePredictionResult, int, non-empty-string, non-empty-list<string>, list<string>, bool}>
     */
    public static function storedPredictions(): iterable
    {
        yield 'under the whole range: wow' => [
            new TimePredictionResult(8000, 7800, 8400, 1.0, range80LowSeconds: 7200, range80HighSeconds: 9000),
            3,
            'wow',
            ['2:10–2:20 h', 'under 2:00 h', 'up to 2:30 h'],
            ['wow', 'great', 'pace', 'within', 'long'],
            true,
        ];
        yield 'under the likely window: great' => [
            new TimePredictionResult(7500, 7200, 7800, 1.0, isPersonalized: true, personalSolveCount: 1, predictedAttemptNumber: 2, lastTimeSeconds: 7600, range80LowSeconds: 6600, range80HighSeconds: 8400),
            3,
            'great',
            ['2:00–2:10 h', 'under 1:50 h', 'up to 2:20 h'],
            ['wow', 'great', 'pace', 'within', 'long'],
            true,
        ];
        yield 'inside it: the player\'s pace' => [
            new TimePredictionResult(7100, 6800, 7400, 1.0, range80LowSeconds: 6400, range80HighSeconds: 7900),
            3,
            'pace',
            ['1:53–2:03 h', 'under 1:50 h', 'up to 2:10 h'],
            ['wow', 'great', 'pace', 'within', 'long'],
            true,
        ];
        yield 'past it, inside the whole range' => [
            new TimePredictionResult(6600, 6400, 6900, 1.0, range80LowSeconds: 6000, range80HighSeconds: 7200),
            3,
            'within',
            ['1:47–1:55 h', 'under 1:40 h', 'up to 2:00 h'],
            ['wow', 'great', 'pace', 'within', 'long'],
            false,
        ];
        yield 'past everything: it took its time' => [
            new TimePredictionResult(6250, 6000, 6500, 1.0, range80LowSeconds: 5700, range80HighSeconds: 6800),
            3,
            'long',
            ['1:40–1:48 h', 'under 1:35 h', 'up to 1:53 h'],
            ['wow', 'great', 'pace', 'within', 'long'],
            false,
        ];
        // Stored by a model before the whole range (v2): no Wow line to tell
        yield 'without the whole range' => [
            new TimePredictionResult(7500, 7200, 7800, 1.0),
            2,
            'great',
            ['2:00–2:10 h'],
            ['great', 'pace', 'long'],
            true,
        ];
    }

    /**
     * @param non-empty-string $zone
     * @param non-empty-list<string> $shown the box and the limits under the bar
     * @param list<string> $zones
     */
    #[DataProvider('storedPredictions')]
    public function testTheCardReadsTheSolveAgainstTheShownPrediction(TimePredictionResult $result, int $modelVersion, string $zone, array $shown, array $zones, bool $mint): void
    {
        $browser = self::createClient();
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_WITH_STRIPE);
        self::storePrediction($browser, $result, $modelVersion);

        $crawler = $browser->request('GET', '/en/time-added/' . PuzzleSolvingTimeFixture::TIME_42);

        $this->assertResponseIsSuccessful();
        $card = $crawler->filter('[data-testid="recap-prediction"]');
        self::assertCount(1, $card);
        self::assertSame($zone, $card->attr('data-zone'));
        self::assertSame($zone, $card->attr('data-texts'));
        self::assertCount(0, $crawler->filter('[data-testid="recap-prediction-detail"]'), 'The box and the flag say it');

        // One of the set's texts, translated
        self::assertContains($crawler->filter('[data-testid="recap-prediction-headline"]')->text(), self::textsOf($zone, 'headline'));

        // One line under it, never two: a good fact the page shows nowhere else, else a kind word
        $line = $crawler->filter('[data-testid="recap-prediction-message"], [data-testid="recap-prediction-good-news"]');
        self::assertCount(1, $line);
        self::assertTrue($line->attr('data-testid') === 'recap-prediction-good-news' || in_array($line->text(), self::textsOf($zone, 'message'), true));

        // The bar: one picture with words, a zone for every line the prediction has, the named ones named
        $bar = $crawler->filter('[data-testid="recap-prediction-bar"]');
        self::assertSame('img', $bar->attr('role'));
        self::assertStringStartsWith('Our prediction: ', (string) $bar->attr('aria-label'));
        self::assertSame(array_values(array_diff($zones, ['pace'])), $bar->filter('.range-bar__zone')->each(static fn ($node): string => preg_match('/range-bar__zone--(wow|great|within|long)/', (string) $node->attr('class'), $match) === 1 ? $match[1] : ''));
        self::assertSame(array_values(array_intersect_key(['wow' => 'Wow', 'great' => 'Great'], array_flip($zones))), array_values(array_filter($bar->filter('.range-bar__zone')->each(static fn ($node): string => $node->text()), static fn (string $name): bool => $name !== '')));
        self::assertSame($shown, $bar->filter('.range-bar__range, .range-bar__limit')->each(static fn ($node): string => $node->text()));
        // The same words once more as a list, for large letters
        $words = count($shown) === 3 ? ['Wow, ' . $shown[1], 'Great', $shown[2]] : [];
        self::assertSame($words, $bar->filter('.range-bar__word')->each(static fn ($node): string => $node->text()));
        self::assertSame('Your time 1:56:40', $bar->filter('.range-bar__flag')->text());
        self::assertSame(!$mint, str_contains((string) $bar->attr('class'), 'range-bar--quiet'));

        // No odds and no failure words anywhere on the page
        $text = $crawler->filter('main')->text();
        self::assertDoesNotMatchRegularExpression('/\b\d+ in \d+\b|half of/i', $text);
        self::assertStringNotContainsString('than predicted', $text);
        self::assertStringNotContainsString('your window', $text);
    }

    /**
     * @param 'headline'|'message' $kind
     *
     * @return list<string>
     */
    private static function textsOf(string $set, string $kind): array
    {
        $textSet = RecapTextSet::from($set);
        $translator = self::getContainer()->get(TranslatorInterface::class);

        return array_map(
            static fn (string $key): string => $translator->trans($key, locale: 'en'),
            [...RecapTextPicker::keys($textSet, $kind), ...RecapTextPicker::keys($textSet, $kind . '_you')],
        );
    }

    public function testARepeatSaysWhatItRestedOnAndWhy(): void
    {
        $browser = self::createClient();
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_WITH_STRIPE);
        self::storePrediction($browser, new TimePredictionResult(7300, 6900, 7700, 1.0, isPersonalized: true, personalSolveCount: 1, predictedAttemptNumber: 2, lastTimeSeconds: 8000, range80LowSeconds: 6500, range80HighSeconds: 8100), 3);

        $crawler = $browser->request('GET', '/en/time-added/' . PuzzleSolvingTimeFixture::TIME_42);

        $this->assertResponseIsSuccessful();
        self::assertSame('From your earlier time here', $crawler->filter('[data-testid="recap-prediction-basis"]')->text());
        self::assertSame(1, substr_count($crawler->filter('[data-testid="recap-prediction"] .range-bar')->first()->text(), 'Our prediction'));
        self::assertStringContainsString('Based on your earlier time on this puzzle', $crawler->filter('details[data-testid="recap-prediction-why"]')->text(), 'the whole sentence in "Why?"');

        // The web: "Why?" expands in place
        $why = $crawler->filter('details[data-testid="recap-prediction-why"]');
        self::assertCount(1, $why);
        $facts = $crawler->filter('[data-testid="recap-prediction-facts"]')->text();
        self::assertStringContainsString('2:13:20', $facts);
        self::assertStringContainsString('Your first time on this puzzle', $facts);
        // (8000 - 7300) / 8000 = 8.75 %
        self::assertStringContainsString('about 9%', $facts);
        self::assertStringContainsString('The wider range we expected', $facts);
        self::assertDoesNotMatchRegularExpression('/\b\d+ in \d+\b/', $facts, 'The odds are on the methodology page only');
        self::assertCount(1, $crawler->filter('[data-testid="recap-prediction-facts"] a[href="/en/methodology"]'));
        self::assertStringNotContainsString('kinds of puzzles suit you', (string) $browser->getResponse()->getContent());
    }

    public function testALongBreakIsOnTheCard(): void
    {
        $browser = self::createClient();
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_WITH_STRIPE);

        /** @var Connection $database */
        $database = self::getContainer()->get(Connection::class);
        // The player's first solve of the puzzle, four months and a few days before this one
        $database->executeStatement(
            <<<SQL
            INSERT INTO puzzle_solving_time (id, player_id, puzzle_id, seconds_to_solve, tracked_at, finished_at, verified, first_attempt, unboxed, suspicious, puzzlers_count, puzzling_type)
            SELECT '018d0006-0000-0000-0000-0000000009aa', player_id, puzzle_id, 6100, finished_at - INTERVAL '4 months 5 days', finished_at - INTERVAL '4 months 5 days', true, true, false, false, 1, 'solo'
            FROM puzzle_solving_time WHERE id = :id
            SQL,
            ['id' => PuzzleSolvingTimeFixture::TIME_42],
        );
        // 7000 s: past the likely range, inside the wider one
        self::storePrediction($browser, new TimePredictionResult(6300, 6000, 6600, 1.0, isPersonalized: true, personalSolveCount: 1, predictedAttemptNumber: 2, lastTimeSeconds: 6100, range80LowSeconds: 5700, range80HighSeconds: 7200), 9);

        $crawler = $browser->request('GET', '/en/time-added/' . PuzzleSolvingTimeFixture::TIME_42);

        $this->assertResponseIsSuccessful();
        self::assertSame('after_break', $crawler->filter('[data-testid="recap-prediction"]')->attr('data-texts'));
        self::assertContains($crawler->filter('[data-testid="recap-prediction-headline"]')->text(), self::textsOf('after_break', 'headline'));
        self::assertSame('4 months since you last solved this puzzle. We took that into account.', $crawler->filter('[data-testid="recap-prediction-break"]')->text());

        // An earlier solve known only to its month: no count of months that could be one off
        $database->executeStatement("UPDATE puzzle_solving_time SET finished_at_precision = 'month' WHERE id = '018d0006-0000-0000-0000-0000000009aa'");
        $crawler = $browser->request('GET', '/en/time-added/' . PuzzleSolvingTimeFixture::TIME_42);
        self::assertCount(0, $crawler->filter('[data-testid="recap-prediction-break"]'));

        // v12 counts the time away from everything: with no other result since, its line is the one that is said
        $database->executeStatement("UPDATE puzzle_solving_time SET finished_at_precision = NULL WHERE id = '018d0006-0000-0000-0000-0000000009aa'");
        $database->executeStatement(
            "DELETE FROM puzzle_solving_time other USING puzzle_solving_time this_time WHERE this_time.id = :id AND other.player_id = this_time.player_id AND other.id NOT IN (:id, '018d0006-0000-0000-0000-0000000009aa')",
            ['id' => PuzzleSolvingTimeFixture::TIME_42],
        );
        self::storePrediction($browser, new TimePredictionResult(6300, 6000, 6600, 1.0, isPersonalized: true, personalSolveCount: 1, predictedAttemptNumber: 2, lastTimeSeconds: 6100, range80LowSeconds: 5700, range80HighSeconds: 7300), ShownPredictionModel::OWN_RECORD_VERSION);
        self::storeOwnRecordPrediction($database, PuzzleSolvingTimeFixture::TIME_42);
        $crawler = $browser->request('GET', '/en/time-added/' . PuzzleSolvingTimeFixture::TIME_42);
        self::assertSame('Good to see you back after about 4 months! Our prediction is a little less sure this time.', $crawler->filter('[data-testid="recap-prediction-away"]')->text());
        self::assertCount(0, $crawler->filter('[data-testid="recap-prediction-break"]'), 'One line, not two');

        // Another puzzle the week before: no break from puzzling, the time since this puzzle is said again
        $database->executeStatement(
            "INSERT INTO puzzle_solving_time (id, player_id, puzzle_id, seconds_to_solve, tracked_at, finished_at, verified, first_attempt, unboxed, suspicious, puzzlers_count, puzzling_type)
            SELECT '018d0006-0000-0000-0000-0000000009ab', player_id, (SELECT id FROM puzzle WHERE id <> puzzle_id ORDER BY id LIMIT 1), NULL, finished_at - INTERVAL '7 days', finished_at - INTERVAL '7 days', true, true, false, false, 1, 'solo'
            FROM puzzle_solving_time WHERE id = :id",
            ['id' => PuzzleSolvingTimeFixture::TIME_42],
        );
        $crawler = $browser->request('GET', '/en/time-added/' . PuzzleSolvingTimeFixture::TIME_42);
        self::assertCount(0, $crawler->filter('[data-testid="recap-prediction-away"]'));
        self::assertCount(1, $crawler->filter('[data-testid="recap-prediction-break"]'));
    }

    public function testAFirstTryFromThePictureSaysSo(): void
    {
        $browser = self::createClient();
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_WITH_STRIPE);
        self::storePrediction($browser, new TimePredictionResult(7100, 6800, 7400, 1.12, range80LowSeconds: 6400, range80HighSeconds: 7900), 3);
        self::storeSideRow('statistical', 3, 'image', 0, 'scaled_500', 1.12);

        $crawler = $browser->request('GET', '/en/time-added/' . PuzzleSolvingTimeFixture::TIME_42);

        $this->assertResponseIsSuccessful();
        self::assertSame('From your pace and the picture', $crawler->filter('[data-testid="recap-prediction-basis"]')->text());
        self::assertStringContainsString('Based on your pace at other piece counts and the picture - nobody had solved this one before', $crawler->filter('[data-testid="recap-prediction"]')->text());
        $facts = $crawler->filter('[data-testid="recap-prediction-facts"]')->text();
        self::assertStringContainsString('This puzzle next to an average 1500-piece one (judging by the picture)', $facts);
        self::assertStringContainsString('about 12% harder', $facts);
    }

    public function testAFirstTryOfTheCandidateModelIsTunedToPuzzlesLikeThis(): void
    {
        $browser = self::createClient();
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_WITH_STRIPE);
        self::storePrediction($browser, new TimePredictionResult(7100, 6800, 7400, 0.9, range80LowSeconds: 6400, range80HighSeconds: 7900), ShownPredictionModel::CANDIDATE_VERSION);
        self::storeSideRow('candidate', ShownPredictionModel::CANDIDATE_VERSION, 'solves', 14, 'own', 0.9);

        $crawler = $browser->request('GET', '/en/time-added/' . PuzzleSolvingTimeFixture::TIME_42);

        $this->assertResponseIsSuccessful();
        self::assertSame('From your pace and 14 other times here', $crawler->filter('[data-testid="recap-prediction-basis"]')->text());
        $facts = $crawler->filter('[data-testid="recap-prediction-facts"]')->text();
        self::assertStringContainsString('(from the times of 14 puzzlers)', $facts);
        self::assertStringContainsString('about 10% easier', $facts);
        self::assertStringContainsString('We also looked at which kinds of puzzles suit you.', $facts);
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
        self::assertSame('back_dated', $crawler->filter('[data-testid="recap-prediction"]')->attr('data-texts'));
        self::assertContains($crawler->filter('[data-testid="recap-prediction-headline"]')->text(), self::textsOf('back_dated', 'headline'));
        self::assertSame('Back then we would have predicted 1h 40min – 1h 48min.', str_replace("\u{00A0}", ' ', $crawler->filter('[data-testid="recap-prediction-detail"]')->text()));
        self::assertStringContainsString('range-bar--quiet', (string) $crawler->filter('[data-testid="recap-prediction-bar"]')->attr('class'), 'No verdict');
        self::assertSame('Our prediction', $crawler->filter('[data-testid="recap-prediction-bar"] .range-bar__label')->text());
        self::assertStringStartsWith('Back then', (string) $crawler->filter('[data-testid="recap-prediction-bar"]')->attr('aria-label'));
        self::assertCount(0, $crawler->filter('[data-testid="recap-prediction-good-news"]'));
        self::assertCount(0, $crawler->filter('[data-testid="recap-prediction-message"]'));
        self::assertStringContainsString('Your next try', $crawler->filter('[data-testid="recap-prediction-next"]')->text());

        // A best time the next try is expected no faster than is named here too - an unboxed one, so the prediction stays
        $database->executeStatement(
            <<<'SQL'
            INSERT INTO puzzle_solving_time
            SELECT (jsonb_populate_record(t, jsonb_build_object('id', gen_uuid_v7(), 'unboxed', true, 'first_attempt', false, 'seconds_to_solve', 5000))).*
            FROM puzzle_solving_time t
            WHERE t.id = :id
            SQL,
            ['id' => PuzzleSolvingTimeFixture::TIME_42],
        );
        $crawler = $browser->request('GET', '/en/time-added/' . PuzzleSolvingTimeFixture::TIME_42);
        self::assertStringContainsString('your best set the bar high!', $crawler->filter('[data-testid="recap-prediction-next"]')->text());

        // Another member: the time in the headline, and no prediction that was never made
        self::moveTime42To(PlayerFixture::PLAYER_ADMIN);
        $crawler = $browser->request('GET', '/en/time-added/' . PuzzleSolvingTimeFixture::TIME_42);

        $this->assertResponseIsSuccessful();
        self::assertSame('Finished in 1:56:40', $crawler->filter('[data-testid="recap-prediction-headline"]')->text());
        self::assertSame('Back then we would have predicted 1h 40min – 1h 48min.', str_replace("\u{00A0}", ' ', $crawler->filter('[data-testid="recap-prediction-detail"]')->text()));
        self::assertCount(0, $crawler->filter('[data-testid="recap-prediction-message"]'));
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
        self::assertMatchesRegularExpression('/^[\d:]+–[\d:]+ (min|h)$/', $next->filter('.recap-prediction__next-time')->text());
    }

    /**
     * The player's last times on our ranges, inside "Why?" - the player and an admin only
     */
    public function testWhyStartsWithTheLastTimesOnOurRanges(): void
    {
        $browser = self::createClient();
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_WITH_STRIPE);
        self::storePrediction($browser, new TimePredictionResult(7100, 6800, 7400, 1.0, range80LowSeconds: 6400, range80HighSeconds: 7900), 3);
        $url = '/en/time-added/' . PuzzleSolvingTimeFixture::TIME_42;
        $record = '[data-testid="recap-prediction-record"]';

        self::assertCount(0, $browser->request('GET', $url)->filter($record), 'one solve is no record');

        /** @var Connection $database */
        $database = self::getContainer()->get(Connection::class);

        foreach (range(1, 11) as $days) {
            self::copyTime42($database, $days, $days <= 2 ? ['seconds_to_solve' => 9000] : []);
        }

        $crawler = $browser->request('GET', $url);
        $this->assertResponseIsSuccessful();
        $shown = $crawler->filter('[data-testid="recap-prediction-why"] [data-testid="recap-prediction-facts"] ' . $record);
        self::assertCount(1, $shown);
        self::assertSame('10 of your last 12 times were in our range or faster', $shown->filter('h3')->text());
        self::assertCount(12, $shown->filter('.prediction-record__plot .prediction-record__dot'));
        self::assertCount(2, $shown->filter('.prediction-record__plot .prediction-record__dot--longer'));
        self::assertCount(1, $shown->filter('.prediction-record__plot .prediction-record__dot--current'));
        self::assertStringContainsString('2 took longer', (string) $shown->filter('[role="img"]')->attr('aria-label'));
        self::assertSame('Our range', $shown->filter('.range-bar__box')->text());

        // The apps: in their sheet, with the same facts
        $sheet = $browser->request('GET', $url . '/prediction', server: ['HTTP_USER_AGENT' => self::IOS_USER_AGENT]);
        self::assertCount(1, $sheet->filter($record));

        // Somebody else's result: nothing of their history
        $database->executeStatement('UPDATE puzzle_solving_time SET player_id = :other WHERE player_id = :player', ['other' => PlayerFixture::PLAYER_ADMIN, 'player' => PlayerFixture::PLAYER_WITH_STRIPE]);
        $crawler = $browser->request('GET', $url);
        self::assertCount(1, $crawler->filter('[data-testid="recap-prediction"]'));
        self::assertCount(0, $crawler->filter($record));
    }

    public function testATimeWaitingForVerificationIsNoBestInTheHistory(): void
    {
        $browser = self::createClient();
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_WITH_STRIPE);

        /** @var Connection $database */
        $database = self::getContainer()->get(Connection::class);
        self::copyTime42($database, 1, ['seconds_to_solve' => 999999]);
        $page = static fn (): Crawler => $browser->request('GET', '/en/time-added/' . PuzzleSolvingTimeFixture::TIME_42);
        $compared = $page();
        self::assertStringContainsString('faster than last time', $compared->filter('[data-testid="result-faster"]')->text());
        // Said once on the whole page
        self::assertSame(1, substr_count($compared->filter('main')->text(), 'faster than'));
        self::assertGreaterThanOrEqual(1, $compared->filter('[data-testid="recap-history"] s')->count());

        $database->executeStatement('UPDATE puzzle_solving_time SET suspicious = true WHERE id = :id', ['id' => PuzzleSolvingTimeFixture::TIME_42]);
        $waitingPage = $page();
        self::assertCount(0, $waitingPage->filter('[data-testid="result-faster"]'));
        $waiting = $waitingPage->filter('[data-testid="recap-history"]');
        self::assertStringNotContainsString('faster', $waiting->text());
        self::assertCount(2, $waiting->filter('[data-testid="recap-try"]'), 'both are still listed');
        self::assertCount(0, $waiting->filter('s'), 'and not compared');
        self::assertCount(0, OwnIconFinder::find($waiting->filter('.is-current'), 'best'), 'nor called the best');
    }

    public function testManyTriesAreAsShortAsFour(): void
    {
        $browser = self::createClient();
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_WITH_STRIPE);
        $url = '/en/time-added/' . PuzzleSolvingTimeFixture::TIME_42;

        /** @var Connection $database */
        $database = self::getContainer()->get(Connection::class);

        foreach (range(1, 3) as $days) {
            self::copyTime42($database, $days, ['seconds_to_solve' => 8000 + $days]);
        }

        $crawler = $browser->request('GET', $url);
        $this->assertResponseIsSuccessful();
        self::assertCount(4, $crawler->filter('[data-testid="recap-try"]'));
        self::assertCount(0, $crawler->filter('.recap-try-more, [data-testid="recap-history-more"]'), 'four tries are not many');

        foreach (range(4, 24) as $days) {
            self::copyTime42($database, $days, ['seconds_to_solve' => $days === 10 ? 6000 : 8000 + $days]);
        }

        $crawler = $browser->request('GET', $url);
        $this->assertResponseIsSuccessful();
        $entries = $crawler->filter('[data-testid="recap-try"]');
        self::assertCount(25, $entries);
        $shown = $entries->reduce(static fn (Crawler $entry): bool => str_contains((string) $entry->attr('class'), 'recap-try-more') === false);
        self::assertSame(
            ['1:56:40', '2:13:21', '1:40:00', '2:13:44'],
            $shown->each(static fn (Crawler $entry): string => trim(str_replace('your fastest', '', $entry->filter('.rp-try__time')->text()))),
            'newest first: this one, the one before, the fastest, the first',
        );
        $more = $crawler->filter('[data-testid="recap-history-more"]');
        self::assertSame('Show 21 more', $more->text());
        self::assertCount(21, $crawler->filter('[data-controller="show-rest"] [data-show-rest-target="row"]'));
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
        self::assertStringContainsString('The wider range we expected', $crawler->filter('[data-testid="recap-prediction-sheet"]')->text());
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
        // Somebody else's time with a prediction (1:55–2:08 h, as another member sees it in the test below)
        self::storePrediction($browser, new TimePredictionResult(7300, 6900, 7700, 1.0, isPersonalized: true, personalSolveCount: 1, predictedAttemptNumber: 2, lastTimeSeconds: 8000, range80LowSeconds: 6500, range80HighSeconds: 8100), 3);

        foreach ([PuzzleSolvingTimeFixture::TIME_01 => 'recap_solo', PuzzleSolvingTimeFixture::TIME_42 => 'recap_solo_other'] as $timeId => $feature) {
            $crawler = $browser->request('GET', '/en/time-added/' . $timeId);

            $this->assertResponseIsSuccessful();
            self::assertCount(1, $crawler->filter('[data-testid="recap-prediction-locked"] [data-bs-target="#membersExclusiveModal"]'));
            self::assertSame($feature, $crawler->filter('[data-testid="recap-prediction-locked"]')->attr('data-members-glass'));
            self::assertCount(0, $crawler->filter('[data-testid="recap-prediction"]'));
            self::assertCount(0, $crawler->filter('[data-testid="recap-prediction-next"]'));
            // Behind the lock is a drawn shape: no prediction, neither a real nor a made-up one
            self::assertCount(0, $crawler->filter('.range-bar'));
            self::assertStringNotContainsString('1:55–2:08', (string) $browser->getResponse()->getContent());
        }
    }

    /**
     * Another member (not the player, not an admin) sees the time, our prediction and the bar - nothing of the
     * player's history: no basis, no "Why?" facts (earlier times, dates, the expected speed-up), no next try
     */
    public function testAnotherMemberSeesThePredictionButNoneOfThePlayersHistory(): void
    {
        $browser = self::createClient();
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_WITH_STRIPE);
        self::storePrediction($browser, new TimePredictionResult(7300, 6900, 7700, 1.0, isPersonalized: true, personalSolveCount: 1, predictedAttemptNumber: 2, lastTimeSeconds: 8000, range80LowSeconds: 6500, range80HighSeconds: 8100), 3);
        self::moveTime42To(PlayerFixture::PLAYER_ADMIN);

        $crawler = $browser->request('GET', '/en/time-added/' . PuzzleSolvingTimeFixture::TIME_42);

        $this->assertResponseIsSuccessful();
        self::assertSame('other', $crawler->filter('[data-testid="recap-prediction"]')->attr('data-texts'));
        self::assertSame('Finished in 1:56:40', $crawler->filter('[data-testid="recap-prediction-headline"]')->text());
        self::assertSame(['Our prediction', '1:55–2:08 h', 'Time 1:56:40'], $crawler->filter('[data-testid="recap-prediction-bar"]')->filter('.range-bar__label, .range-bar__range, .range-bar__flag')->each(static fn ($node): string => $node->text()));
        self::assertCount(0, $crawler->filter('[data-testid="recap-prediction-message"]'));
        self::assertCount(0, $crawler->filter('[data-testid="recap-prediction-good-news"]'));
        self::assertSame('', implode('', $crawler->filter('[data-testid="recap-prediction-bar"] .range-bar__zone')->each(static fn ($node): string => $node->text())));
        self::assertCount(0, $crawler->filter('[data-testid="recap-prediction-bar"] .range-bar__limit'));
        self::assertStringContainsString('range-bar--quiet', (string) $crawler->filter('[data-testid="recap-prediction-bar"]')->attr('class'));
        self::assertMatchesRegularExpression('/^Our prediction: .+\. The time: .+\.$/', (string) $crawler->filter('[data-testid="recap-prediction-bar"]')->attr('aria-label'));
        self::assertCount(0, $crawler->filter('[data-testid="recap-prediction-basis"]'));
        self::assertCount(0, $crawler->filter('[data-testid="recap-prediction-why"]'));
        self::assertCount(0, $crawler->filter('[data-testid="recap-prediction-facts"]'));
        self::assertCount(0, $crawler->filter('[data-testid="recap-prediction-next"]'));
        $content = (string) $browser->getResponse()->getContent();
        self::assertStringNotContainsString('2:13:20', $content);
        self::assertStringNotContainsString('Your first time', $content);
        self::assertStringNotContainsString('Your time', $crawler->filter('[data-testid="recap-prediction"]')->text());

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
        self::assertSame('pace', $crawler->filter('[data-testid="recap-prediction"]')->attr('data-texts'));
        self::assertSame('From your earlier time here', $crawler->filter('[data-testid="recap-prediction-basis"]')->text());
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

        /** @var Connection $database */
        $database = self::getContainer()->get(Connection::class);
        // A size with MSP Rating and skill tiers
        $database->executeStatement('UPDATE puzzle SET pieces_count = 500 WHERE id = (SELECT puzzle_id FROM puzzle_solving_time WHERE id = :id)', ['id' => PuzzleSolvingTimeFixture::TIME_42]);
        $crawler = $browser->request('GET', '/en/time-added/' . PuzzleSolvingTimeFixture::TIME_42);
        self::assertCount(1, $crawler->filter('[data-testid="recap-competition"]'), 'No canary: the row must be there for the player');
        self::moveTime42To($owner);

        if ($flag !== null) {
            $database->executeStatement("UPDATE player SET {$flag} = true WHERE id = :id", ['id' => $owner]);
        }

        $crawler = $browser->request('GET', '/en/time-added/' . PuzzleSolvingTimeFixture::TIME_42);

        if ($browser->getResponse()->isSuccessful()) {
            self::assertCount(0, $crawler->filter('[data-testid^="recap-prediction"]'));
            self::assertCount(0, $crawler->filter('[data-testid^="recap-competition"]'), 'MSP Rating and skill tier');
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
}
