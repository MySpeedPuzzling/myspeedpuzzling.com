<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Controller\Stopwatch;

use Doctrine\DBAL\Connection;
use PHPUnit\Framework\Attributes\TestWith;
use Psr\Clock\ClockInterface;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Message\AddPuzzleSolvingTime;
use SpeedPuzzling\Web\Message\AddStopwatchPeople;
use SpeedPuzzling\Web\Message\ArchivePuzzlingTeam;
use SpeedPuzzling\Web\Services\PuzzlersGrouping;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PuzzleFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\StopwatchFixture;
use SpeedPuzzling\Web\Tests\OverridesFeatureFlagEnv;
use SpeedPuzzling\Web\Tests\TestingLogin;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * "Who is solving with you?" and "Who is solving", the windows of a stopwatch for several people
 */
final class StopwatchPeopleWindowTest extends WebTestCase
{
    use OverridesFeatureFlagEnv;

    private const string STOPWATCH = StopwatchFixture::STOPWATCH_PAUSED;
    private const string LIST = '/en/stopwatch-people/' . self::STOPWATCH;
    private const array WINDOW = ['HTTP_TURBO_FRAME' => 'modal-frame'];

    private int $savedResults = 0;

    protected function tearDown(): void
    {
        $this->restoreFeatureFlagEnv();
        parent::tearDown();
    }

    public function testTheSwitchSaysWhoMayAddPeople(): void
    {
        foreach (['nobody' => [404, 404], 'admins' => [404, 200], 'everybody' => [200, 200], 'yes' => [404, 404]] as $setting => $expected) {
            foreach ([PlayerFixture::PLAYER_REGULAR, PlayerFixture::PLAYER_ADMIN] as $i => $player) {
                $browser = $this->browser($setting, $player);
                $browser->request('GET', '/en/stopwatch-people/new');
                self::assertResponseStatusCodeSame($expected[$i], $setting);
            }
        }
    }

    /** Switched off again: who is on a list is seen and can be taken off it, nobody is added */
    public function testSwitchedOffAListIsStillThere(): void
    {
        $browser = $this->browser('nobody');
        $this->add(['Anna']);

        $browser->request('GET', self::LIST . '/add');
        self::assertResponseStatusCodeSame(404);
        $page = $browser->request('GET', self::LIST);
        self::assertSame(['You', 'Anna'], $this->names($page));
        self::assertCount(0, $page->filter('.swp-row--add'));

        $browser->submit($page->filter('form[action$="/remove"]')->form(), serverParameters: ['HTTP_ORIGIN' => 'http://localhost']);
        self::assertResponseRedirects('/en/stopwatch/' . self::STOPWATCH, 303);
    }

    public function testItOffersTheTeamsAndPeopleOfTheAddForm(): void
    {
        $browser = $this->browser('everybody', PlayerFixture::PLAYER_WITH_STRIPE);
        $this->solvedWith(['Anna', 'Ben']);
        $this->solvedWith(['Anna', 'Ben']);
        $this->solvedWith(['Anna']);
        $this->solvedWith(['Old Partner']);
        $this->solvedWith(['Clara', 'Old Partner']);
        $this->archive('Clara', 'Old Partner');
        $this->archive('Old Partner');

        $page = $browser->request('GET', '/en/stopwatch-people/new?puzzle=' . PuzzleFixture::PUZZLE_500_01, server: self::WINDOW);

        self::assertResponseIsSuccessful();
        self::assertSame('Who is solving with you?', $page->filter('.modal-title')->text());
        self::assertSame(['Anna and Ben 2× together'], $this->lines($page, 'team'));
        self::assertSame(['Anna,Ben'], $page->filter('[data-stopwatch-people-target="team"] input')->extract(['value']));
        $people = $this->lines($page, 'person');
        self::assertContains('Anna 3× together', $people);
        self::assertContains('Ben 2× together', $people);
        self::assertContains('Clara 1× together', $people);
        self::assertNotContains('Old Partner 2× together', $people, 'whose pair is archived');
        self::assertSame((string) PuzzlersGrouping::MOST_CO_PUZZLERS, $page->filter('#stopwatch-people')->attr('data-stopwatch-people-room-value'));
    }

    #[TestWith([true])]
    #[TestWith([false])]
    public function testAddPreparesAStopwatchAndOpensIt(bool $inWindow): void
    {
        $browser = $this->browser('everybody');
        $page = $browser->request('GET', '/en/stopwatch-people/new?puzzle=' . PuzzleFixture::PUZZLE_500_02, server: $inWindow ? self::WINDOW : []);
        $id = (string) $page->filter('input[name="stopwatch"]')->attr('value');

        for ($tap = 0; $tap < 2; $tap++) {
            $this->send($browser, $page, ['Anna', 'Ben'], $inWindow);

            if ($inWindow) {
                self::assertResponseIsSuccessful();
                self::assertStringContainsString('<turbo-stream action="visit" url="/en/stopwatch/' . $id . '" replace>', (string) $browser->getResponse()->getContent());
            } else {
                self::assertResponseRedirects('/en/stopwatch/' . $id, 303);
            }
        }

        self::assertSame(
            [['puzzle_id' => PuzzleFixture::PUZZLE_500_02, 'status' => 'not_started', 'people' => 2]],
            self::getContainer()->get(Connection::class)->fetchAllAssociative(
                'SELECT puzzle_id, status, (SELECT COUNT(*) FROM stopwatch_person WHERE stopwatch_id = stopwatch.id) AS people FROM stopwatch WHERE id NOT IN (?, ?)',
                [StopwatchFixture::STOPWATCH_PAUSED, StopwatchFixture::STOPWATCH_RUNNING],
            ),
        );
    }

    /** What was chosen comes back ticked, and nobody was added */
    public function testWhatIsNotTakenSaysWhyAndKeepsTheChoice(): void
    {
        $browser = $this->browser('everybody');
        $this->add(['Anna']);
        $page = $browser->request('GET', self::LIST . '/add', server: self::WINDOW);
        self::assertSame('14', $page->filter('#stopwatch-people')->attr('data-stopwatch-people-room-value'));
        $guests = array_map(static fn (int $number): string => 'Guest ' . $number, range(1, PuzzlersGrouping::MOST_CO_PUZZLERS));
        $code = $this->code(PlayerFixture::PLAYER_ADMIN);

        foreach (
            [
            'nobody' => [[], 'Choose at least one person.'],
            'too many' => [$guests, 'That is the maximum of 15 co-puzzlers.'],
            'too long' => [[$code, str_repeat('a', 251)], 'One of the puzzlers\' names is too long - use at most 250 characters.'],
            ] as $case => [$people, $words]
        ) {
            $answer = $this->send($browser, $page, $people);
            self::assertResponseStatusCodeSame(422, $case);
            self::assertSame($words, $answer->filter('[role="alert"]')->text(), $case);
            self::assertEqualsCanonicalizing($people, $answer->filter('ul [data-stopwatch-people-target="person"] input[checked]')->extract(['value']), $case);
        }

        $browser->request('POST', self::LIST . '/add', ['_token' => 'wrong', 'people' => ['Ben']], server: self::WINDOW);
        self::assertResponseStatusCodeSame(422);
        self::assertSame(['You', 'Anna'], $this->names($browser->request('GET', self::LIST)));
    }

    public function testTheNamesWithACrossForEverybodyElse(): void
    {
        $browser = $this->browser('everybody');
        $this->add([$this->code(PlayerFixture::PLAYER_WITH_STRIPE), 'Anna']);

        $page = $browser->request('GET', self::LIST, server: self::WINDOW);
        self::assertSame('Who is solving', $page->filter('.modal-title')->text());
        self::assertSame(['You', PlayerFixture::PLAYER_WITH_STRIPE_NAME, 'Anna'], $this->names($page));
        self::assertSame(['Remove ' . PlayerFixture::PLAYER_WITH_STRIPE_NAME, 'Remove Anna'], $page->filter('.swp-remove')->extract(['aria-label']));
        self::assertSame(self::LIST . '/add', $page->filter('.swp-row--add')->attr('href'));

        // Who is on it is not offered again
        self::assertNotContains('Anna', $browser->request('GET', self::LIST . '/add')->filter('[data-stopwatch-people-target="person"] input')->extract(['value']));

        $page = $this->remove($browser, $page);
        self::assertSame(['You', 'Anna'], $this->names($page));
        self::assertCount(1, $page->filter('[autofocus]'), 'the button that had the focus is gone');

        // The last one: a stopwatch of one's own again
        $this->remove($browser, $page);
        self::assertStringContainsString('<turbo-stream action="visit" url="/en/stopwatch/' . self::STOPWATCH . '" replace>', (string) $browser->getResponse()->getContent());
        self::assertSame(['You'], $this->names($browser->request('GET', self::LIST)));
    }

    /** What the page sends when it is online again: twice when the first answer was lost. It works with the switch off, too */
    public function testBackToZeroOverTheApi(): void
    {
        $browser = $this->browser('nobody');
        $this->add(['Anna']);
        $new = Uuid::uuid7()->toString();
        $url = '/api/stopwatch/' . self::STOPWATCH . '/back-to-zero';

        foreach (['' => 400, '{"newStopwatchId": "0"}' => 400, '{"newStopwatchId": "' . $new . '"}' => 200] as $body => $status) {
            for ($sent = 0; $sent < 2; $sent++) {
                $browser->request('POST', $url, server: ['CONTENT_TYPE' => 'application/json'], content: $body);
                self::assertResponseStatusCodeSame($status, $body);
            }
        }

        self::assertSame(['You', 'Anna'], $this->names($browser->request('GET', '/en/stopwatch-people/' . $new)));
        $browser->request('GET', self::LIST);
        self::assertResponseStatusCodeSame(404);
    }

    private function remove(KernelBrowser $browser, Crawler $page): Crawler
    {
        $browser->submit($page->filter('form[action$="/remove"]')->first()->form(), serverParameters: [...self::WINDOW, 'HTTP_ORIGIN' => 'http://localhost']);
        self::assertResponseIsSuccessful();

        return $browser->getCrawler();
    }

    /**
     * @param list<string> $people
     */
    private function send(KernelBrowser $browser, Crawler $page, array $people, bool $inWindow = true): Crawler
    {
        $form = $page->filter('#stopwatch-people');

        return $browser->request('POST', (string) $form->attr('action'), [
            '_token' => $form->filter('input[name="_token"]')->attr('value'),
            'stopwatch' => $form->filter('input[name="stopwatch"]')->attr('value'),
            'people' => $people,
        ], server: [...($inWindow ? self::WINDOW : []), 'HTTP_ORIGIN' => 'http://localhost']);
    }

    /**
     * @return list<string>
     */
    private function names(Crawler $page): array
    {
        return $page->filter('[data-testid="stopwatch-people"] .swp-row__name')->each(static fn (Crawler $name): string => $name->text());
    }

    /**
     * @return list<string>
     */
    private function lines(Crawler $page, string $target): array
    {
        return $page->filter('ul [data-stopwatch-people-target="' . $target . '"] .swp-row__words')->each(static fn (Crawler $line): string => $line->text());
    }

    /**
     * @param list<string> $people
     */
    private function add(array $people): void
    {
        self::getContainer()->get(MessageBusInterface::class)->dispatch(new AddStopwatchPeople(Uuid::fromString(self::STOPWATCH), PlayerFixture::PLAYER_REGULAR_USER_ID, $people));
    }

    /**
     * @param list<string> $guests
     */
    private function solvedWith(array $guests): void
    {
        self::getContainer()->get(MessageBusInterface::class)->dispatch(new AddPuzzleSolvingTime(
            timeId: Uuid::uuid7(),
            userId: PlayerFixture::PLAYER_WITH_STRIPE_USER_ID,
            puzzleId: PuzzleFixture::PUZZLE_1500_01,
            competitionId: null,
            // Another second each: the same one twice would be one result
            time: sprintf('03:00:%02d', $this->savedResults++),
            comment: null,
            finishedPuzzlesPhoto: null,
            groupPlayers: $guests,
            finishedAt: self::getContainer()->get(ClockInterface::class)->now(),
            firstAttempt: false,
            unboxed: false,
        ));
    }

    private function archive(string ...$guests): void
    {
        $teamId = self::getContainer()->get(Connection::class)->fetchOne(
            'SELECT team_id FROM puzzling_team_member GROUP BY team_id HAVING STRING_AGG(guest_name, \',\' ORDER BY guest_name) = ?',
            [implode(',', $guests)],
        );
        self::assertIsString($teamId);
        self::getContainer()->get(MessageBusInterface::class)->dispatch(new ArchivePuzzlingTeam($teamId, PlayerFixture::PLAYER_WITH_STRIPE));
    }

    private function code(string $playerId): string
    {
        $code = self::getContainer()->get(Connection::class)->fetchOne('SELECT code FROM player WHERE id = ?', [$playerId]);
        self::assertIsString($code);

        return '#' . strtoupper($code);
    }

    private function browser(string $setting, string $player = PlayerFixture::PLAYER_REGULAR): KernelBrowser
    {
        self::ensureKernelShutdown();
        $this->overrideFeatureFlagEnvValue('STOPWATCH_TOGETHER', $setting);
        $browser = self::createClient();
        TestingLogin::asPlayer($browser, $player);

        return $browser;
    }
}
