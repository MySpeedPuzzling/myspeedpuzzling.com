<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Controller;

use DateTimeImmutable;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Entity\PuzzleRedirect;
use SpeedPuzzling\Web\Events\PuzzleSolved;
use SpeedPuzzling\Web\MessageHandler\RecalculatePuzzleStatisticsOnSolvingTimeChange;
use SpeedPuzzling\Web\Query\GetUserPuzzleStatuses;
use SpeedPuzzling\Web\Services\PuzzleIntelligence\PuzzleIntelligenceRecalculator;
use SpeedPuzzling\Web\Tests\ComparisonSeeding;
use SpeedPuzzling\Web\Tests\DataFixtures\CollectionFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PuzzleFixture;
use SpeedPuzzling\Web\Tests\HomeFeedSeeding;
use SpeedPuzzling\Web\Tests\PuzzlePictureSeeding;
use SpeedPuzzling\Web\Tests\QueryCountAssertions;
use SpeedPuzzling\Web\Tests\TestingLogin;
use SpeedPuzzling\Web\Value\PuzzleCardShape;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\DomCrawler\Crawler;

/**
 * The puzzle's card (docs/features/puzzle-card.md). What "Your box" says in every case: PuzzleCardBoxTest.
 */
final class PuzzleCardControllerTest extends WebTestCase
{
    use ComparisonSeeding;
    use HomeFeedSeeding;
    use QueryCountAssertions;

    private const string MEMBER = PlayerFixture::PLAYER_WITH_STRIPE;
    private const string FREE = PlayerFixture::PLAYER_REGULAR;
    private const string STREAM = 'text/vnd.turbo-stream.html, text/html, application/xhtml+xml';

    public function testAGuestGetsThePuzzleItsNumbersAndOneWay(): void
    {
        $browser = self::createClient();
        $puzzle = $this->puzzle('A quiet harbour');
        $solver = $this->seedPlayer('Fast Fiona');
        $this->solo($solver, $puzzle, 1800);
        $this->solo($this->seedPlayer('Slow Sam'), $puzzle, 3600);
        $this->countNumbers($puzzle);

        $card = $this->card($browser, $puzzle);

        self::assertResponseIsSuccessful();
        $content = (string) $browser->getResponse()->getContent();
        self::assertStringStartsWith('<turbo-frame id="puzzle-card">', trim($content));
        self::assertStringNotContainsString('<html', $content);
        self::assertStringContainsString('Turbo-Frame', (string) $browser->getResponse()->headers->get('Vary'));

        $name = $card->filter('#puzzle-card-name a[data-turbo-frame="_top"]');
        self::assertSame('A quiet harbour', trim($name->text()));
        self::assertSame('/en/puzzle/' . $puzzle, $name->attr('href'));
        self::assertSame(['Fastest', 'Median', 'Solved'], self::texts($card, '.puzzle-card-numbers dt'));
        self::assertSame(['00:30:00', '00:45:00', '2×'], self::texts($card, '.puzzle-card-numbers dd'));

        self::assertCount(0, $card->filter('.puzzle-card-box, .puzzle-card-toggles, .puzzle-card-difficulty'));
        self::assertSame(['Open the puzzle'], self::texts($card, '.puzzle-card-buttons a'));
        self::assertStringNotContainsString('Fiona', $content, 'Numbers only, nobody is named');
    }

    public function testADirectVisitIsANoindexPageWithThePuzzleAsCanonical(): void
    {
        $browser = self::createClient();

        $page = $browser->request('GET', '/en/puzzle-card/' . PuzzleFixture::PUZZLE_500_01);

        self::assertResponseIsSuccessful();
        self::assertSame('noindex, follow', $page->filter('meta[name="robots"]')->attr('content'));
        self::assertStringEndsWith('/en/puzzle/' . PuzzleFixture::PUZZLE_500_01, (string) $page->filter('link[rel="canonical"]')->attr('href'));
        self::assertCount(0, $page->filter('link[rel="alternate"][hreflang]'));
        self::assertCount(1, $page->filter('h1'));
        self::assertCount(1, $page->filter('turbo-frame#puzzle-card .puzzle-card'));
        self::assertStringContainsString('Turbo-Frame', (string) $browser->getResponse()->headers->get('Vary'));
    }

    public function testAPuzzleThatIsGoneSaysSoAndAMergedOneOpensTheSurvivor(): void
    {
        $browser = self::createClient();

        $gone = $this->card($browser, Uuid::uuid7()->toString());
        self::assertResponseStatusCodeSame(404);
        self::assertSame("This puzzle's card isn't available.", trim($gone->filter('turbo-frame#puzzle-card .players-card-unavailable p')->text()));

        // Kept secret by a competition: the very same words
        $secret = $this->seedPuzzle(500, 'Nobody knows me', hideUntil: new DateTimeImmutable('2099-01-01'));
        $hidden = $this->card($browser, $secret);
        self::assertResponseStatusCodeSame(404);
        self::assertSame($gone->filter('turbo-frame')->outerHtml(), $hidden->filter('turbo-frame')->outerHtml());

        $merged = Uuid::uuid7();
        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $entityManager->persist(new PuzzleRedirect(Uuid::uuid7(), $merged, Uuid::fromString(PuzzleFixture::PUZZLE_500_01), new DateTimeImmutable('2025-01-01')));
        $entityManager->flush();
        $this->card($browser, $merged->toString());
        self::assertResponseRedirects('/en/puzzle-card/' . PuzzleFixture::PUZZLE_500_01, 301);
    }

    /**
     * The picture a competition keeps until its start: neither the card nor its page has its address, for nobody
     */
    public function testAPictureKeptSecretIsNowhere(): void
    {
        $browser = self::createClient();
        $puzzle = $this->seedPuzzle(500, 'Known by name', $this->seedManufacturer('Kept'), image: 'kept-secret-box.jpg', imageRatio: 1.4, hideImageUntil: new DateTimeImmutable('2099-01-01'));

        foreach ([null, self::FREE, self::MEMBER, PlayerFixture::PLAYER_ADMIN] as $viewer) {
            if ($viewer !== null) {
                TestingLogin::asPlayer($browser, $viewer);
            }

            foreach ([true, false] as $inFrame) {
                $card = $inFrame ? $this->card($browser, $puzzle) : $browser->request('GET', '/en/puzzle-card/' . $puzzle);
                self::assertResponseIsSuccessful();
                self::assertStringNotContainsString('kept-secret-box', (string) $browser->getResponse()->getContent());
                self::assertCount(1, $card->filter('.puzzle-card-picture.is-empty'));
            }
        }

        // Control: after the reveal it is there
        $this->database()->update('puzzle', ['hide_image_until' => '2000-01-01'], ['id' => $puzzle]);
        $this->card($browser, $puzzle);
        self::assertStringContainsString('kept-secret-box', (string) $browser->getResponse()->getContent());
    }

    /**
     * The picture opens as large as the screen, in the photos' viewer - without a picture there is nothing to open
     */
    public function testThePictureOpensBig(): void
    {
        $browser = self::createClient();
        $with = $this->seedPuzzle(500, 'With a box', $this->seedManufacturer('Boxed'), image: 'harbour-box.jpg', imageRatio: 1.4);

        $picture = $this->card($browser, $with)->filter('.puzzle-card-picture[data-controller="photo-viewer"] a[data-photo-viewer-target="item"]');
        self::assertSame('Open the picture of With a box full size', $picture->attr('aria-label'));
        self::assertStringContainsString('harbour-box', (string) $picture->attr('href'));
        self::assertSame('photo-viewer#open', $picture->attr('data-action'));
        self::assertSame('', $picture->filter('img')->attr('alt'), 'The link says it');

        self::assertCount(0, $this->card($browser, $this->puzzle('Without'))->filter('.puzzle-card-picture a, [data-controller="photo-viewer"]'));
    }

    /**
     * What stands in the card until it is there has the card's own parts, and only what the viewer's card has
     */
    public function testWhatWaitsHasThePartsOfTheCard(): void
    {
        $browser = self::createClient();
        $page = $browser->request('GET', '/en/recent-activity');
        self::assertResponseIsSuccessful();
        $waiting = $page->filter('template#puzzle-card-waiting');
        self::assertCount(1, $waiting->filter('#puzzle-card-name [data-waiting-name]'));
        self::assertCount(0, $waiting->filter('[data-waiting-box], .puzzle-card-toggles, .puzzle-card-difficulty, .btn-outline-secondary'));
        self::assertCount(2, $waiting->filter('a[data-puzzle-card-page]'));

        TestingLogin::asPlayer($browser, self::MEMBER);
        $waiting = $browser->request('GET', '/en/recent-activity')->filter('template#puzzle-card-waiting');
        $card = $this->card($browser, PuzzleFixture::PUZZLE_500_01);
        self::assertCount(1, $waiting->filter('[data-waiting-box].puzzle-card-box'));
        self::assertCount(1, $waiting->filter('.puzzle-card-difficulty'));
        self::assertCount($card->filter('.puzzle-status-toggle')->count(), $waiting->filter('.puzzle-status-toggle'));
        self::assertSame(self::texts($card, '.puzzle-card-buttons > *'), self::texts($waiting, '.puzzle-card-buttons > *'));
        self::assertCount(1, $waiting->filter('a[data-puzzle-card-add*="00000000-0000-0000-0000-000000000000"]'));
        self::assertCount(2, $card->filter('a[data-puzzle-card-page]'));
    }

    /**
     * Nobody gets a prediction before the picture is shown, so there is no lock either: it would promise a member something.
     * And where nobody has solved the puzzle, "Not solved yet" does not stand over the sentence that says the same.
     */
    public function testNoLockAndNothingSaidTwiceWhileThePictureIsSecret(): void
    {
        $browser = self::createClient();
        $brand = $this->seedManufacturer('Kept too');
        $secret = new DateTimeImmutable('2099-01-01');
        $untouched = $this->seedPuzzle(500, 'Untouched', $brand, hideImageUntil: $secret);
        $noClock = $this->seedPuzzle(500, 'No clock', $brand, hideImageUntil: $secret);
        $timed = $this->seedPuzzle(500, 'Timed', $brand, hideImageUntil: $secret);

        foreach ([self::FREE, self::MEMBER] as $viewer) {
            $this->solo($viewer, $noClock, null);
            $this->solo($viewer, $timed, 3000);
        }

        $this->countNumbers($untouched, $noClock, $timed);

        foreach ([self::FREE, self::MEMBER] as $viewer) {
            TestingLogin::asPlayer($browser, $viewer);

            $card = $this->card($browser, $untouched);
            self::assertCount(0, $card->filter('.puzzle-card-box'));
            self::assertCount(1, $card->filter('.puzzle-card-numbers.is-empty'));

            $card = $this->card($browser, $noClock);
            self::assertSame('no_estimate', $card->filter('.puzzle-card-box')->attr('data-lead'), 'Solved without a time: that is said');

            $card = $this->card($browser, $timed);
            $box = $card->filter('.puzzle-card-box');
            self::assertSame(['own_best', null], [$box->attr('data-lead'), $box->attr('data-second-line')]);
            self::assertStringNotContainsString('has-two-lines', (string) $box->attr('class'));

            foreach ([$untouched, $noClock, $timed] as $puzzle) {
                self::assertCount(0, $this->card($browser, $puzzle)->filter('[data-bs-target="#membersExclusiveModal"]'));
            }
        }

        // Control: once the picture is shown a free player meets the lock, but not on the puzzle nobody has solved
        $this->database()->executeStatement("UPDATE puzzle SET hide_image_until = '2000-01-01' WHERE id IN (:a, :b)", ['a' => $untouched, 'b' => $noClock]);
        TestingLogin::asPlayer($browser, self::FREE);
        self::assertSame('for_members', $this->card($browser, $noClock)->filter('.puzzle-card-box')->attr('data-lead'));
        $card = $this->card($browser, $untouched);
        self::assertCount(0, $card->filter('.puzzle-card-box'));
        self::assertCount(1, $card->filter('.puzzle-card-numbers.is-empty'));
    }

    public function testNumbersWithoutASoloTime(): void
    {
        $browser = self::createClient();
        $nobody = $this->puzzle('Untouched');
        $pairOnly = $this->puzzle('For two');
        [$one, $two] = [$this->seedPlayer('One'), $this->seedPlayer('Two')];
        $this->seedTime($one, $pairOnly, 2700, new DateTimeImmutable('2025-03-01'), teamId: $this->seedTeam([$one, $two]));
        $untimed = $this->puzzle('No clock');
        $this->solo($one, $untimed, null);
        $waiting = $this->puzzle('Waits');
        $this->solo($one, $waiting, 60, suspicious: true);
        $this->countNumbers($nobody, $pairOnly, $untimed, $waiting);

        $card = $this->card($browser, $nobody);
        self::assertCount(0, $card->filter('.puzzle-card-numbers dt'));
        self::assertSame('Nobody has a time yet. Be the first.', trim($card->filter('.puzzle-card-numbers.is-empty')->text()));

        $card = $this->card($browser, $pairOnly);
        self::assertSame(['Fastest pair', 'Solved'], self::texts($card, '.puzzle-card-numbers dt'));
        self::assertSame(['00:45:00', '1×'], self::texts($card, '.puzzle-card-numbers dd'));

        self::assertSame(['Solved'], self::texts($this->card($browser, $untimed), '.puzzle-card-numbers dt'));

        $this->card($browser, $waiting);
        self::assertStringNotContainsString('00:01:00', (string) $browser->getResponse()->getContent(), 'A time that waits for verification is nobody\'s record');
    }

    public function testUnderTheirOwnWaitingTimeItIsNobodyElse(): void
    {
        $browser = self::createClient();
        [$untouched, $solo, $together] = [$this->puzzle('Untouched'), $this->puzzle('Waits'), $this->puzzle('Waits for two')];
        $partner = $this->seedPlayer('One');
        $this->solo(self::FREE, $solo, 60, suspicious: true);
        $this->seedTime(self::FREE, $together, 80, new DateTimeImmutable('2025-03-01'), suspicious: true, teamId: $this->seedTeam([self::FREE, $partner]));
        $this->countNumbers($untouched, $solo, $together);
        $says = fn (string $puzzle): string => trim($this->card($browser, $puzzle)->filter('.puzzle-card-numbers.is-empty')->text());

        TestingLogin::asPlayer($browser, self::FREE);
        self::assertSame('Nobody else has a time yet.', $says($solo));
        self::assertSame('Nobody else has a time yet.', $says($together));
        self::assertSame('Nobody has a time yet. Be the first.', $says($untouched));

        // The list on the puzzle's page says it of the open tab, Solo: alone nobody has one of the pair's puzzle, they neither
        $pageSays = static fn (string $puzzle): string => trim($browser->request('GET', '/en/puzzle/' . $puzzle)->filter('[data-testid="be-first-to-solve"]')->text());
        self::assertSame('Nobody else has a time yet.', $pageSays($solo));
        self::assertSame('Nobody has a time yet. Be the first.', $pageSays($together));
        self::assertSame('Nobody has a time yet. Be the first.', $pageSays($untouched));

        // Somebody else is told nothing of a time that waits
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_WITH_FAVORITES);
        self::assertSame('Nobody has a time yet. Be the first.', $says($solo));
        self::assertSame('Nobody has a time yet. Be the first.', $pageSays($solo));
    }

    public function testAFreePlayerSeesTheLockAndNoTimeBehindIt(): void
    {
        $browser = $this->browser(self::FREE);
        $open = $this->puzzle('Solved by others');
        $mine = $this->puzzle('Solved once');
        $this->seedDifficulty($open, 3);
        $this->solo(self::MEMBER, $open, 3000);
        $this->countNumbers($open);
        $this->solo(self::FREE, $mine, 3725);

        $card = $this->card($browser, $open);
        $box = $card->filter('.puzzle-card-box');
        self::assertSame('for_members', $box->attr('data-lead'));
        self::assertSame('Your likely time, for members', trim($box->filter('button[data-bs-target="#membersExclusiveModal"]')->text()));
        self::assertDoesNotMatchRegularExpression('/\d{2}:\d{2}/', $box->html());
        self::assertCount(0, $card->filter('.puzzle-card-difficulty'));
        // What is free stands before the lock
        self::assertStringContainsString('puzzle-card-numbers', (string) $box->previousAll()->first()->attr('class'));

        $box = $this->card($browser, $mine)->filter('.puzzle-card-box');
        self::assertSame(['own_best', 'for_members'], [$box->attr('data-lead'), $box->attr('data-second-line')]);
        self::assertSame('01:02:05', trim($box->filter('.puzzle-card-box-time')->text()));
        self::assertStringContainsString('#1 of 1 · solved 1×', $box->text());
        self::assertCount(1, $box->filter('.puzzle-card-box-next button[data-bs-target="#membersExclusiveModal"]'));
        self::assertCount(0, $box->filter('.range-chip'));
    }

    /**
     * Also somebody who has solved the puzzle sees the prediction for the next try - and never one that says "slower"
     */
    public function testAMemberSeesTheNextTryUnderTheirBest(): void
    {
        $browser = self::createClient();
        $puzzle = PuzzleFixture::PUZZLE_500_01;
        $this->solo(self::MEMBER, $puzzle, 6000);
        $this->database()->executeStatement('UPDATE puzzle_solving_time SET seconds_to_solve = 6000, suspicious = false, unboxed = false WHERE player_id = :player AND puzzle_id = :puzzle', ['player' => self::MEMBER, 'puzzle' => $puzzle]);
        self::getContainer()->get(PuzzleIntelligenceRecalculator::class)->recalculate();
        TestingLogin::asPlayer($browser, self::MEMBER);

        foreach ([['likely', 0.75], ['bar_high', 1.1]] as [$secondLine, $ratio]) {
            $this->database()->executeStatement('UPDATE player_improvement_ratio SET median_ratio = :ratio', ['ratio' => $ratio]);
            $this->database()->executeStatement('UPDATE global_improvement_ratio SET median_ratio = :ratio', ['ratio' => $ratio]);
            $box = $this->card($browser, $puzzle)->filter('.puzzle-card-box');

            self::assertSame(['own_best', $secondLine], [$box->attr('data-lead'), $box->attr('data-second-line')]);
            self::assertStringContainsString('has-two-lines', (string) $box->attr('class'));
            self::assertSame('01:40:00', trim($box->filter('.puzzle-card-box-time')->text()));
            self::assertCount($secondLine === 'likely' ? 1 : 0, $box->filter('.range-chip'));
        }

        // Switched off: one line, nothing predicted
        $this->database()->executeStatement('UPDATE player SET time_predictions_opted_out = true WHERE id = :id', ['id' => self::MEMBER]);
        $box = $this->card($browser, $puzzle)->filter('.puzzle-card-box');
        self::assertSame(['own_best', null], [$box->attr('data-lead'), $box->attr('data-second-line')]);
        self::assertStringNotContainsString('has-two-lines', (string) $box->attr('class'));
    }

    public function testATimeTogetherSaysWithWhomAndNeverNamesAPrivatePartner(): void
    {
        $browser = $this->browser(self::FREE);
        $pair = $this->puzzle('For two');
        $this->seedTime(self::FREE, $pair, 2700, new DateTimeImmutable('2025-03-01'), teamId: $this->seedTeam([self::FREE], ['Aunt Olive']));
        // Tracked by the partner, and faster alone - but that one waits for verification
        $partner = $this->seedPlayer('Hidden Hana', private: true, code: 'hanahidden');
        $withPrivate = $this->puzzle('With somebody private');
        $this->seedTime($partner, $withPrivate, 2400, new DateTimeImmutable('2025-03-01'), teamId: $this->seedTeam([$partner, self::FREE]));
        $this->solo(self::FREE, $withPrivate, 70, suspicious: true);

        $box = $this->card($browser, $pair)->filter('.puzzle-card-box');
        self::assertSame('pair_best', $box->attr('data-lead'));
        self::assertStringContainsString('with Aunt Olive', $box->text());

        $box = $this->card($browser, $withPrivate)->filter('.puzzle-card-box');
        self::assertSame(['pair_best', 'waiting'], [$box->attr('data-lead'), $box->attr('data-second-line')]);
        self::assertSame('00:40:00', trim($box->filter('.puzzle-card-box-time')->text()));
        self::assertStringContainsString('00:01:10', $box->filter('.puzzle-card-box-next')->text());
        $content = (string) $browser->getResponse()->getContent();

        foreach (['Hidden Hana', 'hanahidden', 'HANAHIDDEN', $partner] as $trace) {
            self::assertStringNotContainsString($trace, $content);
        }
    }

    /**
     * The list says how high the card opens before it comes: for every mix of results the statuses of the list and the
     * card itself say the same
     */
    public function testTheListAndTheCardAgreeOnTheHeight(): void
    {
        $browser = $this->browser(self::FREE);
        $team = $this->seedTeam([self::FREE], ['Aunt Olive']);
        $day = new DateTimeImmutable('2025-03-01');
        $solve = [
            'solo' => fn (string $puzzle): string => $this->solo(self::FREE, $puzzle, 3000),
            'unboxed' => function (string $puzzle): void {
                $id = $this->solo(self::FREE, $puzzle, 3100);
                $this->database()->executeStatement('UPDATE puzzle_solving_time SET unboxed = true WHERE id = :id', ['id' => $id]);
            },
            'solo waits' => fn (string $puzzle): string => $this->solo(self::FREE, $puzzle, 90, suspicious: true),
            'pair' => fn (string $puzzle): string => $this->seedTime(self::FREE, $puzzle, 2000, $day, teamId: $team),
            'pair waits' => fn (string $puzzle): string => $this->seedTime(self::FREE, $puzzle, 80, $day, suspicious: true, teamId: $team),
            'no time' => fn (string $puzzle): string => $this->solo(self::FREE, $puzzle, null),
            'secret picture' => fn (string $puzzle): int|string => $this->database()->update('puzzle', ['hide_image_until' => '2099-01-01'], ['id' => $puzzle]),
        ];
        // The words of the second line: whose time it is about stands there, for the lock as for the range
        $expected = [
            [['solo'], 'own_best', 'Your next try'],
            [['solo', 'unboxed', 'pair'], 'own_best', 'Your next try'],
            [['unboxed'], 'own_best', 'Your next try'],
            [['unboxed', 'solo waits', 'pair'], 'own_best', 'Your next try'],
            [['solo waits'], 'waiting', 'Likely for you'],
            [['pair'], 'pair_best', 'Likely for you solo'],
            [['pair', 'solo waits'], 'pair_best', 'Solo 00:01:30'],
            [['pair', 'pair waits'], 'pair_best', 'Likely for you solo'],
            [['pair waits'], 'waiting', 'Likely for you solo'],
            [['pair waits', 'solo waits'], 'waiting', 'Likely for you'],
            [['solo', 'secret picture'], 'own_best', null],
            [['pair', 'secret picture'], 'pair_best', null],
            [['solo waits', 'secret picture'], 'waiting', null],
            [['pair', 'solo waits', 'secret picture'], 'pair_best', 'Solo 00:01:30'],
            [['no time'], 'for_members', null],
            // Nobody has solved it: no box
            [[], null, null],
        ];

        foreach ($expected as [$results, $lead, $secondLine]) {
            $twoLines = $secondLine !== null;
            $case = implode(', ', $results) ?: 'nothing';
            $puzzle = $this->puzzle('Case ' . $case);

            foreach ($results as $result) {
                $solve[$result]($puzzle);
            }

            $box = $this->card($browser, $puzzle)->filter('.puzzle-card-box');
            self::assertSame($lead === null ? [] : [$lead], $box->extract(['data-lead']), $case);
            self::assertSame($twoLines, $box->count() > 0 && str_contains((string) $box->attr('class'), 'has-two-lines'), $case);
            self::assertSame($twoLines ? [$secondLine] : [], self::texts($box, '.puzzle-card-box-next > span:first-child'), $case);

            $statuses = self::getContainer()->get(GetUserPuzzleStatuses::class);
            $statuses->reset();
            $lines = $statuses->byPlayerId(self::FREE)->puzzleCardLines[$puzzle] ?? null;
            self::assertSame($twoLines, $lines?->areTwo(predictionsOff: false) ?? false, $case);
        }
    }

    /**
     * docs/features/puzzle-card.md "What a list says": on every page that opens the card a row says the shape the card then has,
     * and what stands there until it comes is on the page once
     */
    public function testEveryPageSaysTheShapeOfTheCards(): void
    {
        $browser = self::createClient();
        $pages = static fn (string $owner): array => [
            'library' => '/en/collection/' . CollectionFixture::COLLECTION_PUBLIC,
            'solved' => '/en/solved-puzzles/' . $owner,
            'unsolved' => '/en/unsolved-puzzles/' . $owner,
            'wishlist' => '/en/wish-list/' . $owner,
            'lent' => '/en/lend-borrow-list/' . $owner,
            'profile' => '/en/player-profile/' . $owner,
            'results' => '/en/player-results/' . $owner,
            'recent activity' => '/en/recent-activity',
            'home' => '/en/hub',
            // Signed in it is the homepage only with its language (the domain root goes to Home)
            'homepage' => '/de',
        ];
        self::seedHomeFeed(self::getContainer(), [self::FREE, self::MEMBER, PlayerFixture::PLAYER_ADMIN]);
        $this->database()->executeStatement(<<<SQL
            UPDATE player SET solved_puzzles_visibility = 'public', unsolved_puzzles_visibility = 'public',
                wish_list_visibility = 'public', lend_borrow_list_visibility = 'public'
            SQL);
        $rowsOf = $shapes = $wrong = [];

        foreach ([self::FREE => self::MEMBER, self::MEMBER => self::FREE] as $viewer => $owner) {
            TestingLogin::asPlayer($browser, $viewer);
            $cards = [];

            foreach ($pages($owner) as $name => $address) {
                $page = $browser->request('GET', $address);
                self::assertResponseIsSuccessful($name);
                $rows = $page->filter('[data-opens-puzzle-card]');
                $rowsOf[$name] = ($rowsOf[$name] ?? 0) + $rows->count();

                if ($rows->count() > 0) {
                    self::assertCount(1, $page->filter('template#puzzle-card-waiting'), $name);
                }

                foreach ($rows as $row) {
                    self::assertInstanceOf(\DOMElement::class, $row);
                    $card = $row->getAttribute('data-opens-puzzle-card');
                    $says = $row->getAttribute('data-card-box');
                    $cards[$card] ??= self::shape($browser->request('GET', $card, server: ['HTTP_TURBO_FRAME' => 'puzzle-card']));
                    $shapes[$says] = true;

                    if ($cards[$card] !== $says) {
                        $wrong[$name . ' ' . $card] = $says . ', not ' . $cards[$card];
                    }
                }
            }
        }

        self::assertSame([], array_keys($rowsOf, 0, true), 'Every page has rows that open a card');
        self::assertCount(count(PuzzleCardShape::cases()), $shapes);
        self::assertSame([], $wrong);
    }

    public static function shape(Crawler $card): string
    {
        return match (true) {
            $card->filter('.puzzle-card-box')->count() === 0 => 'none',
            $card->filter('.puzzle-card-numbers ~ .puzzle-card-box')->count() === 1 => 'under',
            $card->filter('.puzzle-card-box.has-two-lines')->count() === 1 => 'two',
            default => 'one',
        };
    }

    public function testTheHeartAndTheCollectionAreDrawnAnewByTheAnswerOfATap(): void
    {
        $browser = $this->browser(self::FREE);
        $puzzle = $this->puzzle('Wished for');

        $switches = $this->card($browser, $puzzle)->filter('.puzzle-card-switches-' . $puzzle);
        self::assertSame('/en/wishlist/' . $puzzle . '/add', $switches->filter('form')->attr('action'));
        self::assertSame('false', $switches->filter('[data-toggle="wish"]')->attr('aria-pressed'));
        self::assertSame('modal-frame', $switches->filter('a[data-toggle="collection"]')->attr('data-turbo-frame'));

        $browser->request('POST', '/en/wishlist/' . $puzzle . '/add', ['context' => 'detail', 'toggle' => 'tap', 'removeOnCollectionAdd' => '1'], server: ['HTTP_ACCEPT' => self::STREAM]);
        self::assertResponseIsSuccessful();
        $stream = new Crawler((string) $browser->getResponse()->getContent());
        $drawn = $stream->filter('turbo-stream[targets=".puzzle-card-switches-' . $puzzle . '"]');
        self::assertCount(1, $drawn);
        self::assertStringContainsString('aria-pressed="true"', $drawn->html());

        $switches = $this->card($browser, $puzzle)->filter('.puzzle-card-switches-' . $puzzle);
        self::assertSame('true', $switches->filter('[data-toggle="wish"]')->attr('aria-pressed'));
        self::assertSame('Wishlist', trim($switches->filter('[data-toggle="wish"] .puzzle-status-toggle-word')->text()), 'The word stays');
    }

    /**
     * The same number as on the puzzle's page, for the one who blocked a seller as well
     */
    public function testTheOffersAreThoseOfThePage(): void
    {
        $browser = $this->browser(self::FREE);
        /** @var array{puzzle_id: string, player_id: string} $offer */
        $offer = $this->database()->fetchAssociative('SELECT puzzle_id, player_id FROM sell_swap_list_item WHERE player_id <> :me ORDER BY id LIMIT 1', ['me' => self::FREE]);
        $count = fn (): string => trim($this->card($browser, $offer['puzzle_id'])->filter('[data-testid="puzzle-card-offers"] .puzzle-status-toggle-word')->text());
        $before = (int) $count();
        self::assertGreaterThan(0, $before);
        /** @var int $ofSeller */
        $ofSeller = $this->database()->fetchOne('SELECT count(*) FROM sell_swap_list_item WHERE puzzle_id = :puzzle AND player_id = :seller', ['puzzle' => $offer['puzzle_id'], 'seller' => $offer['player_id']]);

        $this->seedBlock(self::FREE, $offer['player_id']);

        self::assertSame($before - $ofSeller, (int) $count());
    }

    /**
     * What one card costs. The signed-in ones carry what every signed-in request loads (the profile).
     */
    public function testTheStatementBudgets(): void
    {
        $browser = self::createClient();
        $puzzle = $this->puzzle('Counted');
        $solved = $this->puzzle('Counted, solved');
        $this->solo(self::FREE, $solved, 3000);
        $this->solo(self::MEMBER, $solved, 3000);
        $pictured = $this->seedPuzzle(500, 'Counted, pictured', $this->seedManufacturer('Pictured'), image: 'counted.jpg', imageRatio: 1.4);
        $boxed = $this->seedPuzzle(500, 'Counted, boxed', $this->seedManufacturer('Boxed too'), image: 'counted-too.jpg', imageRatio: 1.4);
        PuzzlePictureSeeding::picture($this->database(), $boxed, 'counted-box.jpg');

        foreach (
            [
                [null, $puzzle, 2, 'guest: is it secret, the card'],
                [self::FREE, $puzzle, 6, 'free, not solved'],
                [self::FREE, $solved, 8, 'free, solved'],
                [self::MEMBER, $puzzle, 7, 'member, not solved'],
                [self::MEMBER, $solved, 9, 'member, solved'],
                // One more: the box it is sold in with others, for the second large picture as on the puzzle's page. Asked only
                // with a main picture and without a box picture of its own, which comes with the card's own statement
                [self::MEMBER, $pictured, 8, 'member, not solved, with a picture: its box too'],
                [self::MEMBER, $boxed, 7, 'member, not solved, with a picture and its own box picture'],
            ] as [$viewer, $puzzleId, $budget, $who]
        ) {
            if ($viewer !== null) {
                TestingLogin::asPlayer($browser, $viewer);
            }

            $this->card($browser, $puzzleId);
            $this->startCountingQueries($browser);
            $this->card($browser, $puzzleId);
            self::assertResponseIsSuccessful();
            $this->assertQueryCountAtMost($browser, $budget, $who . "\n" . implode("\n", array_map(static fn (string $sql): string => substr((string) preg_replace('/\s+/', ' ', $sql), 0, 110), $this->executedSql($browser))));
        }
    }

    private function puzzle(string $name): string
    {
        return $this->seedPuzzle(500, $name, $this->seedManufacturer('Brand of ' . $name));
    }

    private function countNumbers(string ...$puzzleIds): void
    {
        foreach ($puzzleIds as $puzzleId) {
            self::getContainer()->get(RecalculatePuzzleStatisticsOnSolvingTimeChange::class)(new PuzzleSolved(Uuid::uuid7(), Uuid::fromString($puzzleId)));
        }

        self::getContainer()->get(EntityManagerInterface::class)->flush();
    }

    private function solo(string $playerId, string $puzzleId, null|int $seconds, bool $suspicious = false): string
    {
        return $this->seedTime($playerId, $puzzleId, $seconds, new DateTimeImmutable('2025-03-01'), suspicious: $suspicious);
    }

    private function browser(string $playerId): KernelBrowser
    {
        $browser = self::createClient();
        TestingLogin::asPlayer($browser, $playerId);

        return $browser;
    }

    private function card(KernelBrowser $browser, string $puzzleId): Crawler
    {
        return $browser->request('GET', '/en/puzzle-card/' . $puzzleId, server: ['HTTP_TURBO_FRAME' => 'puzzle-card']);
    }

    /**
     * @return list<string>
     */
    private static function texts(Crawler $crawler, string $selector): array
    {
        return $crawler->filter($selector)->each(static fn (Crawler $node): string => trim($node->text()));
    }

    private function database(): Connection
    {
        return self::getContainer()->get(Connection::class);
    }
}
