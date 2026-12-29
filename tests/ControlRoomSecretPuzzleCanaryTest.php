<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests;

use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Entity\CompetitionRound;
use SpeedPuzzling\Web\Entity\CompetitionRoundPuzzle;
use SpeedPuzzling\Web\Message\AddPuzzleToCompetitionRound;
use SpeedPuzzling\Web\Message\ChangeRoundPuzzleReveal;
use SpeedPuzzling\Web\Tests\DataFixtures\CompetitionRoundFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\ManufacturerFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\OnlineRoundsFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Value\BrandCodeList;
use SpeedPuzzling\Web\Value\EanList;
use SpeedPuzzling\Web\Value\PuzzleHideMode;
use SpeedPuzzling\Web\Value\RoundPuzzleReveal;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * A host shares or films the control room and has the Round Stopwatch on a screen, so a secret puzzle stays secret there
 * too: until it is revealed neither page holds its name, its picture's address or its id - anywhere in the page's code, nor
 * in an answer the page's script reads. `competition_round_puzzle.id` is there on purpose: "Reveal now" posts to it, and it
 * leads to no puzzle.
 *
 * Each part of what is hidden is looked for, then revealed and found - a canary that finds nothing at any time proves nothing.
 */
final class ControlRoomSecretPuzzleCanaryTest extends WebTestCase
{
    private const string ROUND = OnlineRoundsFixture::ROUND_ONLINE_SOLO;
    private const string CONTROL_ROOM = '/en/online-rounds/' . self::ROUND . '/control';
    private const string SECRET_PUZZLES = '/en/online-rounds/' . self::ROUND . '/secret-puzzles';
    // The hosts' Stage page has the same start on it
    private const string STAGE = '/en/online-competitions/' . OnlineRoundsFixture::COMPETITION_ONLINE_TEST_CUP . '/stage?round=' . self::ROUND;
    private const string STAGE_CLOCK = '/en/online-rounds/' . self::ROUND . '/clock.json';
    private const string STOPWATCH = '/en/manage-round-stopwatch/' . self::ROUND;

    private KernelBrowser $browser;

    protected function setUp(): void
    {
        $this->browser = self::createClient();
        TestingLogin::asPlayer($this->browser, PlayerFixture::PLAYER_ADMIN);
    }

    public function testNothingOfASecretPuzzleIsOnTheHostsPagesBeforeItsReveal(): void
    {
        $byHand = $this->secret('Quokkavale', RoundPuzzleReveal::Manual);
        $atGo = $this->secret('Axolotlburg', RoundPuzzleReveal::Stopwatch);

        $page = $this->nothingOf([$byHand, $atGo]);
        $rows = $page->filter('[data-secret-puzzle]');
        self::assertSame(
            ['Secret puzzle 1 Secret until you reveal it · 750 pieces Reveal now: Secret puzzle 1', 'Secret puzzle 2 Secret until GO · 750 pieces Reveal now: Secret puzzle 2'],
            $rows->each(static fn (Crawler $row): string => $row->text()),
        );
        self::assertCount(0, $rows->filter('img'));
        self::assertSame('Reveal secret puzzle 2 at GO', trim($page->filter('label[for="online-control-reveal"]')->text()));
        self::assertSame(
            'Reveal secret puzzle 1 now? Everybody sees its picture and name at once, you too. It can never be hidden again.',
            $rows->eq(0)->filter('button')->attr('data-reveal-question'),
        );

        // The first one revealed: its name and picture are there, the other one's still nowhere - not in the answer either
        $answer = $this->reveal($byHand);
        self::assertStringContainsString($byHand['name'], $answer['puzzles']);
        self::assertStringContainsString($byHand['picture'], $answer['puzzles']);
        self::assertStringContainsString('Revealed at ', $answer['puzzles']);
        self::assertStringContainsString('Secret puzzle 2', $answer['puzzles'], 'a number stays with its puzzle');
        self::assertIsString($answer['atStart']);
        $page = $this->nothingOf([$atGo]);
        self::assertStringContainsString($byHand['name'], $page->filter('[data-secret-puzzle]')->eq(0)->text());
        self::assertCount(1, $page->filter('[data-secret-puzzle] button'));

        // Both out: nothing is left for the start to reveal
        $answer = $this->reveal($atGo);
        self::assertStringContainsString($atGo['name'], $answer['puzzles']);
        self::assertNull($answer['atStart']);
        $page = $this->browser->request('GET', self::CONTROL_ROOM);
        self::assertStringContainsString($atGo['picture'], $page->filter('[data-secret-puzzle]')->eq(1)->html());
        self::assertCount(0, $page->filter('#online-control-reveal'));

        // A second host pressing the same button a moment later gets the rows as they are - no mistake, no message waiting
        self::assertSame($answer['puzzles'], $this->reveal($atGo)['puzzles']);
        $page = $this->browser->request('GET', '/en/manage-round-puzzles/' . self::ROUND);
        self::assertCount(0, $page->filter('.alert-success, .alert-danger'));
    }

    public function testACountdownAndARunKeepTheSecretToo(): void
    {
        $atGo = $this->secret('Axolotlburg', RoundPuzzleReveal::Stopwatch);
        $page = $this->nothingOf([$atGo]);
        self::assertSame('Secret puzzle Secret until GO · 750 pieces Reveal now', $page->filter('[data-secret-puzzle]')->text());
        self::assertSame('Reveal the puzzle at GO', trim($page->filter('label[for="online-control-reveal"]')->text()));
        $hash = (string) $page->filter('#online-control-reveal')->attr('data-reveal-hash');
        $stage = $this->browser->request('GET', self::STAGE);
        self::assertSame('Reveal the puzzle at GO', trim($stage->filter('label[for="online-control-reveal"]')->text()));
        self::assertSame($hash, $stage->filter('#online-control-reveal')->attr('data-reveal-hash'));
        self::assertNotNull($stage->filter('[data-online-control-target="testMark"]')->attr('hidden'));
        self::assertSame(['count' => 1, 'startedAtMs' => null, 'revealAtMs' => null], $this->atStartOnTheStage());

        // A countdown that reveals
        $this->post('/en/round-stopwatch/' . self::ROUND . '/schedule', ['countdown' => '10', 'reveal' => '1', 'reveal_hash' => $hash]);
        self::assertResponseIsSuccessful();
        self::assertStringContainsString('Secret until GO', $this->nothingOf([$atGo])->filter('[data-secret-puzzle]')->text());
        $said = $this->atStartOnTheStage();
        self::assertNotNull($said['startedAtMs']);
        self::assertSame([1, $said['startedAtMs']], [$said['count'], $said['revealAtMs']]);

        // One that does not (a test start): the puzzle waits for the host now, not for GO
        $this->post('/en/round-stopwatch/' . self::ROUND . '/cancel', []);
        self::assertResponseIsSuccessful();
        $this->post('/en/round-stopwatch/' . self::ROUND . '/schedule', ['countdown' => '10']);
        self::assertResponseIsSuccessful();
        self::assertStringContainsString('Secret until you reveal it', $this->nothingOf([$atGo])->filter('[data-secret-puzzle]')->text());
        $said = $this->atStartOnTheStage();
        self::assertNotNull($said['startedAtMs']);
        self::assertSame([1, null], [$said['count'], $said['revealAtMs']]);
        self::assertNull($this->browser->request('GET', self::STAGE)->filter('[data-online-control-target="testMark"]')->attr('hidden'));

        self::getContainer()->get(Connection::class)->executeStatement(
            "UPDATE competition_round SET stopwatch_status = 'running', stopwatch_started_at = :at WHERE id = :id",
            ['at' => TestClock::now()->modify('-1 minute')->format('Y-m-d H:i:s'), 'id' => self::ROUND],
        );
        $whileItRuns = $this->nothingOf([$atGo]);
        self::assertStringContainsString('Secret until you reveal it', $whileItRuns->filter('[data-secret-puzzle]')->text());

        // Neither a stale list nor a foreign press names it
        $this->post('/en/reveal-round-puzzle/' . $atGo['id'], [], 'wrong');
        self::assertResponseStatusCodeSame(403);
        self::assertSame('{"error":"invalid_csrf"}', $this->browser->getResponse()->getContent());
    }

    /**
     * @return array{count: int, startedAtMs: null|int, revealAtMs: null|int}
     */
    private function atStartOnTheStage(): array
    {
        $this->browser->request('GET', self::STAGE_CLOCK);
        self::assertResponseIsSuccessful();
        $answer = json_decode((string) $this->browser->getResponse()->getContent(), true, flags: JSON_THROW_ON_ERROR);
        self::assertIsArray($answer);
        self::assertIsArray($answer['secretAtStart']);

        /** @var array{count: int, startedAtMs: null|int, revealAtMs: null|int} $said */
        $said = $answer['secretAtStart'];

        return $said;
    }

    /**
     * The name of a puzzle hidden by its picture only is public: it stands there, its picture's address does not.
     */
    public function testAPuzzleHiddenByItsPictureShowsItsNameOnly(): void
    {
        $secret = $this->secret('Quokkavale & <b>Sons</b>', RoundPuzzleReveal::Manual, PuzzleHideMode::ImageOnly);

        $page = $this->browser->request('GET', self::CONTROL_ROOM);
        self::assertStringNotContainsString($secret['picture'], (string) $this->browser->getResponse()->getContent());
        self::assertSame($secret['name'] . ' Picture secret until you reveal it · 750 pieces Reveal now', $page->filter('[data-secret-puzzle]')->text());
        self::assertStringStartsWith('Reveal the picture of “' . $secret['name'] . '” now? Everybody sees it at once', (string) $page->filter('[data-secret-puzzle] button')->attr('data-reveal-question'));

        self::assertStringContainsString($secret['picture'], $this->reveal($secret)['puzzles']);
    }

    /**
     * An unboxed puzzle's picture waits for the results: "Reveal now" lets out the name alone, and says so.
     */
    public function testTheRevealOfAnUnboxedPuzzleKeepsItsPicture(): void
    {
        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $round = $entityManager->find(CompetitionRound::class, self::ROUND);
        self::assertNotNull($round);
        $round->changeUnboxed(true);
        $entityManager->flush();
        $secret = $this->secret('Quokkavale', RoundPuzzleReveal::Manual);

        $page = $this->nothingOf([$secret]);
        self::assertStringContainsString('Its picture comes later.', (string) $page->filter('[data-secret-puzzle] button')->attr('data-reveal-question'));

        $answer = $this->reveal($secret)['puzzles'];
        self::assertStringContainsString($secret['name'], $answer);
        self::assertStringContainsString('Picture secret until the results are published', $answer);
        self::assertStringNotContainsString($secret['picture'], $answer);
        self::assertStringNotContainsString('<button', $answer);
    }

    /**
     * The same puzzle secret in another round: revealed here, nobody sees it until that round lets it out as well - the
     * question says so before, and the row does not name it after.
     */
    public function testAPuzzleAnotherRoundKeepsStaysNamelessAfterItsReveal(): void
    {
        $secret = $this->secret('Quokkavale', RoundPuzzleReveal::Manual);
        $this->keptByAnotherRound($secret);

        $page = $this->nothingOf([$secret]);
        self::assertStringContainsString('Another round keeps it secret too, so nobody sees it yet.', (string) $page->filter('[data-secret-puzzle] button')->attr('data-reveal-question'));

        $answer = $this->reveal($secret)['puzzles'];
        $row = trim(new Crawler($answer)->filter('[data-secret-puzzle] .mng-row-main')->text());
        self::assertSame('Secret puzzle Revealed here. Another round still keeps it secret.', $row);
        self::assertStringNotContainsString('<button', $answer);
        $this->nothingOf([$secret]);
    }

    /**
     * Hidden by hand after it was added to the round: no other round is to blame, and none is named.
     */
    public function testAPuzzleHiddenByHandBlamesNoOtherRound(): void
    {
        $secret = $this->secret('Quokkavale', RoundPuzzleReveal::Manual);
        $this->reveal($secret);
        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $row = $entityManager->find(CompetitionRoundPuzzle::class, $secret['id']);
        self::assertNotNull($row);
        $row->puzzle->hideUntil = TestClock::now()->modify('+3 days');
        $row->puzzle->hideImageUntil = $row->puzzle->hideUntil;
        $entityManager->flush();
        $entityManager->clear();

        $text = $this->nothingOf([$secret])->filter('[data-secret-puzzle]')->text();
        self::assertStringContainsString('Still secret on all of MySpeedPuzzling', $text);
        self::assertStringNotContainsString('nother round', $text);
    }

    /**
     * The same for a puzzle meant for GO: both pages of the start say that the start lets nothing out yet.
     */
    public function testAPuzzleForGoThatAnotherRoundKeepsSaysSoAtTheStart(): void
    {
        $secret = $this->secret('Quokkavale', RoundPuzzleReveal::Stopwatch);
        $this->keptByAnotherRound($secret);

        $page = $this->nothingOf([$secret]);
        self::assertStringContainsString('Nobody sees it yet, another round still keeps it secret', $page->filter('[data-online-control-reveal]')->text());
        $stopwatch = $this->browser->request('GET', self::STOPWATCH);
        self::assertStringContainsString('– nobody sees it yet, another round still keeps it secret', $stopwatch->filter('[data-stopwatch-reveal-item]')->text());
    }

    /**
     * @param array{id: string, puzzleId: string, name: string, picture: string} $secret
     */
    private function keptByAnotherRound(array $secret): void
    {
        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $row = $entityManager->find(CompetitionRoundPuzzle::class, $secret['id']);
        $otherRound = $entityManager->find(CompetitionRound::class, CompetitionRoundFixture::ROUND_CZECH_FINAL);
        self::assertNotNull($row);
        self::assertNotNull($otherRound);
        $entityManager->persist(new CompetitionRoundPuzzle(
            id: Uuid::uuid7(),
            round: $otherRound,
            puzzle: $row->puzzle,
            hideUntilRoundStarts: true,
            hideMode: PuzzleHideMode::Entirely,
            revealMode: RoundPuzzleReveal::Manual,
            hidesEverywhere: true,
        ));
        $entityManager->flush();
        $entityManager->clear();
    }

    /**
     * @param non-empty-list<array{id: string, puzzleId: string, name: string, picture: string}> $secrets
     * @return Crawler the control room
     */
    private function nothingOf(array $secrets): Crawler
    {
        $controlRoom = $this->browser->request('GET', self::CONTROL_ROOM);
        self::assertResponseIsSuccessful();
        $contents = ['the control room' => (string) $this->browser->getResponse()->getContent()];
        $urls = json_decode((string) $controlRoom->filter('[data-controller~="online-control"]')->attr('data-online-control-urls-value'), true, flags: JSON_THROW_ON_ERROR);
        self::assertIsArray($urls);
        self::assertIsString($urls['live']);
        $read = $controlRoom->filter('[data-online-control-target="secretPuzzles"]')->attr('data-url');
        self::assertSame(self::SECRET_PUZZLES, $read);

        foreach ([$urls['live'], $read, self::STAGE, self::STAGE_CLOCK, self::STOPWATCH, '/round-stopwatch-state/' . self::ROUND] as $url) {
            $this->browser->request('GET', $url);
            self::assertResponseIsSuccessful($url);
            // JSON escapes: read as the script reads it
            $content = (string) $this->browser->getResponse()->getContent();
            $contents[$url] = json_validate($content) ? var_export(json_decode($content, true, flags: JSON_THROW_ON_ERROR), true) : $content;
        }

        foreach ($contents as $where => $content) {
            foreach ($secrets as $secret) {
                foreach (['name', 'picture', 'puzzleId'] as $part) {
                    self::assertStringNotContainsString($secret[$part], $content, sprintf('%s of a secret puzzle in %s', $part, $where));
                }
            }
        }

        return $controlRoom;
    }

    /**
     * @param array{id: string, puzzleId: string, name: string, picture: string} $secret
     * @return array{puzzles: string, atStart: null|string}
     */
    private function reveal(array $secret): array
    {
        $this->post('/en/reveal-round-puzzle/' . $secret['id'], [], $this->tokenOf($secret['id']));
        self::assertResponseIsSuccessful();
        self::assertStringContainsString('no-store', (string) $this->browser->getResponse()->headers->get('Cache-Control'));
        $answer = json_decode((string) $this->browser->getResponse()->getContent(), true, flags: JSON_THROW_ON_ERROR);
        self::assertIsArray($answer);
        self::assertIsString($answer['puzzles']);
        self::assertTrue($answer['atStart'] === null || is_string($answer['atStart']));

        return ['puzzles' => $answer['puzzles'], 'atStart' => $answer['atStart']];
    }

    /** @var array<string, string> */
    private array $tokens = [];

    private function tokenOf(string $roundPuzzleId): string
    {
        $button = $this->browser->request('GET', self::CONTROL_ROOM)->filter('[data-secret-puzzle="' . $roundPuzzleId . '"] button');

        // The page of a host who has not heard of the reveal yet still has it
        return $this->tokens[$roundPuzzleId] ??= (string) $button->attr('data-reveal-token');
    }

    /**
     * @param array<string, string> $fields
     */
    private function post(string $url, array $fields, string $token = 'csrf-token'): void
    {
        $this->browser->request('POST', $url, ['_token' => $token, ...$fields], server: ['HTTP_ORIGIN' => 'http://localhost', 'HTTP_ACCEPT' => 'application/json']);
    }

    /**
     * A puzzle made for the round the way an organiser makes it, with a picture
     *
     * @return array{id: string, puzzleId: string, name: string, picture: string}
     */
    private function secret(string $name, RoundPuzzleReveal $reveal, PuzzleHideMode $hideMode = PuzzleHideMode::Entirely): array
    {
        $id = Uuid::uuid7();
        $bus = self::getContainer()->get(MessageBusInterface::class);
        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $round = $entityManager->find(CompetitionRound::class, self::ROUND);
        self::assertNotNull($round);
        $bus->dispatch(new AddPuzzleToCompetitionRound(
            roundPuzzleId: $id,
            roundId: self::ROUND,
            userId: PlayerFixture::PLAYER_ADMIN,
            brand: ManufacturerFixture::MANUFACTURER_RAVENSBURGER,
            puzzle: $name,
            piecesCount: 750,
            puzzlePhoto: null,
            eans: EanList::fromStored(null),
            brandCodes: BrandCodeList::fromStored(null),
            hideUntilRoundStarts: true,
            hideMode: $hideMode,
            shownAutomaticRevealAt: $round->automaticRevealAt(),
        ));
        $bus->dispatch(new ChangeRoundPuzzleReveal($id->toString(), $hideMode, $reveal));
        $entityManager->clear();
        $row = $entityManager->find(CompetitionRoundPuzzle::class, $id);
        self::assertNotNull($row);
        $puzzleId = $row->puzzle->id->toString();
        $picture = 'canary-' . substr(md5($name), 0, 12) . '.jpg';
        self::getContainer()->get(Connection::class)->executeStatement('UPDATE puzzle SET image = :image WHERE id = :id', ['image' => $picture, 'id' => $puzzleId]);
        $entityManager->clear();

        return ['id' => $id->toString(), 'puzzleId' => $puzzleId, 'name' => $name, 'picture' => $picture];
    }
}
