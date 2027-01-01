<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Controller\Stopwatch;

use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Message\AddPuzzleSolvingTime;
use SpeedPuzzling\Web\Message\AddStopwatchPeople;
use SpeedPuzzling\Web\Message\BlockUser;
use SpeedPuzzling\Web\Message\PrepareStopwatch;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PuzzleFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\StopwatchFixture;
use SpeedPuzzling\Web\Tests\HiddenResults\HiddenResultScenario;
use SpeedPuzzling\Web\Tests\OverridesFeatureFlagEnv;
use SpeedPuzzling\Web\Tests\TestingLogin;
use SpeedPuzzling\Web\Value\SolvingTimeSource;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\Routing\RouterInterface;

/**
 * The stopwatch page with the people it is for: before Start, running, stopped, in the list, in the save form
 */
final class StopwatchTogetherPageTest extends WebTestCase
{
    use HiddenResultScenario;
    use OverridesFeatureFlagEnv;

    private const string PAGE = '/en/stopwatch/' . StopwatchFixture::STOPWATCH_PAUSED;

    protected function tearDown(): void
    {
        $this->restoreFeatureFlagEnv();
        parent::tearDown();
    }

    public function testSwitchedOffThePageIsAsItWas(): void
    {
        $browser = $this->browser('nobody');

        foreach (['/en/stopwatch?new=1', self::PAGE] as $address) {
            $page = $browser->request('GET', $address);
            self::assertResponseIsSuccessful();
            self::assertCount(0, $page->filter('#stopwatch-people-row, .swp-prepared, [data-stopwatch-puzzle-before-start-value], [data-action="stopwatch#backToZero"]'), $address);
        }

        self::assertTrue($this->isHidden($browser->request('GET', '/en/stopwatch?new=1'), '.stopwatch-pick-compact'));
        self::assertTrue($this->isHidden($browser->request('GET', '/en/puzzle-stopwatch/' . PuzzleFixture::PUZZLE_500_01 . '?new=1'), '[data-stopwatch-target="puzzleChange"]'));
    }

    public function testBeforeStartThePuzzleAndThePeopleCanBeChosen(): void
    {
        $browser = $this->browser('everybody');

        $page = $browser->request('GET', '/en/stopwatch?new=1');
        self::assertFalse($this->isHidden($page, '.stopwatch-pick-compact'));
        self::assertSame('Solving with somebody? Add people', $page->filter('.swp-ask')->text());
        self::assertSame('/en/stopwatch-people/new', $page->filter('.swp-ask a')->attr('href'));
        self::assertTrue($this->isHidden($page, '.swp-prepared'));

        $page = $browser->request('GET', '/en/puzzle-stopwatch/' . PuzzleFixture::PUZZLE_500_01 . '?new=1');
        self::assertFalse($this->isHidden($page, '[data-stopwatch-target="puzzleChange"]'));
        self::assertSame('/en/stopwatch-people/new?puzzle=' . PuzzleFixture::PUZZLE_500_01, $page->filter('.swp-ask a')->attr('href'));
    }

    public function testAPreparedOneWaitsForItsStart(): void
    {
        $browser = $this->browser('everybody');
        $id = $this->prepare(['Anna', 'Ben']);

        $page = $browser->request('GET', '/en/stopwatch/' . $id);
        self::assertSame('With Anna and Ben', $page->filter('.swp-with__names')->text());
        self::assertSame('They will be in the result', $page->filter('.swp-with__when')->text());
        self::assertSame('/en/stopwatch-people/' . $id, $page->filter('.swp-with')->attr('href'));
        self::assertFalse($this->isHidden($page, '[data-stopwatch-target="startBtn"]'));
        self::assertFalse($this->isHidden($page, '.swp-prepared'));
        self::assertCount(0, $page->filter('.stopwatch-rank, .stopwatch-rank-locked'));

        // Another day it is in the list: it opens, nothing there starts it
        $row = $browser->request('GET', '/en/stopwatch?new=1')->filter('[data-stopwatch-shelf-id="' . $id . '"]');
        self::assertSame('Prepared', $row->filter('.stopwatch-shelf-status')->text());
        self::assertSame('With Anna and Ben', $row->filter('.stopwatch-shelf-with')->text());
        self::assertSame('/en/stopwatch/' . $id, $row->filter('.stopwatch-shelf-open')->attr('href'));
        self::assertTrue($this->isHidden($row, '[data-stopwatch-shelf-continue]'));
        self::assertTrue($this->isHidden($row, '[data-stopwatch-shelf-stop]'));
    }

    public function testStoppedItKeepsThePeopleAndTheyAreInTheSaveForm(): void
    {
        $browser = $this->browser('nobody');
        $code = $this->code(PlayerFixture::PLAYER_WITH_STRIPE);
        $this->bus()->dispatch(new AddStopwatchPeople(Uuid::fromString(StopwatchFixture::STOPWATCH_PAUSED), PlayerFixture::PLAYER_REGULAR_USER_ID, [$code, 'Anna']));

        // Also with the switch off: who is on a list stays on it
        $page = $browser->request('GET', self::PAGE);
        self::assertStringStartsWith('Stopped', $page->filter('.swp-with__when')->text());
        self::assertSame('Back to 0:00', $page->filter('.stopwatch-reset-link')->text());

        $page = $browser->request('GET', '/en/save-stopwatch/' . StopwatchFixture::STOPWATCH_PAUSED);
        self::assertResponseIsSuccessful();
        self::assertSame([$code, 'Anna'], $page->filter('input[name="group_players[]"]')->extract(['value']));
    }

    /** The row on the page behind the window goes with whoever was taken out */
    public function testTakingSomebodyOutChangesTheRowBehindTheWindow(): void
    {
        $browser = $this->browser('everybody');
        $id = $this->prepare(['Anna', 'Ben']);
        $window = ['HTTP_TURBO_FRAME' => 'modal-frame'];

        $page = $browser->request('GET', '/en/stopwatch-people/' . $id, server: $window);
        self::assertStringNotContainsString('turbo-stream', (string) $browser->getResponse()->getContent());
        $browser->submit($page->filter('form[action$="/remove"]')->first()->form(), serverParameters: [...$window, 'HTTP_ORIGIN' => 'http://localhost']);

        $answer = (string) $browser->getResponse()->getContent();
        self::assertStringContainsString('<turbo-stream action="update" target="stopwatch-people-row">', $answer);
        self::assertStringContainsString('With Ben', $answer);
    }

    /** Somebody who blocked the player hears nothing of the result, and the line must not tell that by leaving them out */
    public function testTheLineReadsTheSameAfterABlock(): void
    {
        $browser = $this->browser('everybody');
        $lines = [];

        foreach (['before', 'after'] as $minute => $moment) {
            if ($moment === 'after') {
                $this->bus()->dispatch(new BlockUser(blockerId: PlayerFixture::PLAYER_WITH_STRIPE, blockedId: PlayerFixture::PLAYER_REGULAR));
            }

            $timeId = $this->save([$this->code(PlayerFixture::PLAYER_WITH_STRIPE), $this->code(PlayerFixture::PLAYER_WITH_FAVORITES)], '03:21:0' . $minute);
            $lines[$moment] = $browser->request('GET', '/en/time-added/' . $timeId)->filter('[data-testid="result-counts-for"]')->text();
        }

        self::assertStringContainsString(PlayerFixture::PLAYER_WITH_STRIPE_NAME, $lines['before']);
        self::assertSame($lines['before'], $lines['after']);
    }

    /** Kept back it is no result yet: nobody finds it under a bell, and there is no page that could say so */
    public function testAResultKeptBackSaysNothing(): void
    {
        $browser = $this->browser('everybody');
        $hiddenId = $this->saveHidden(payloadOverrides: [
            'groupPlayers' => [$this->code(PlayerFixture::PLAYER_WITH_STRIPE)],
            'createdVia' => SolvingTimeSource::Stopwatch,
        ]);

        $browser->request('GET', '/en/time-added/' . $hiddenId);
        self::assertResponseStatusCodeSame(404);
    }

    public function testManyNamesAreCountedNeverCut(): void
    {
        $browser = $this->browser('everybody');

        foreach (
            [
                'en' => ['With Eva, Tom and Ida', 'With Eva, Tom and 1 more', 'With Eva and 2 more'],
                'cs' => ["S tebou: Eva, Tom a\u{a0}Ida", "S tebou: Eva, Tom a\u{a0}1 další", "S tebou: Eva a\u{a0}2 další"],
                'ja' => ['Eva、Tom、Idaさんと一緒', 'Eva、Tomさん、ほか1人と一緒', 'Evaさん、ほか2人と一緒'],
            ] as $locale => $texts
        ) {
            $stopwatchId = Uuid::uuid7();
            $this->bus()->dispatch(new PrepareStopwatch($stopwatchId, PlayerFixture::PLAYER_REGULAR_USER_ID, null, ['Eva', 'Tom', 'Ida']));
            $page = $browser->request('GET', self::getContainer()->get(RouterInterface::class)->generate('stopwatch', ['_locale' => $locale, 'stopwatchId' => $stopwatchId->toString()]));
            $names = $page->filter('.swp-with__names');

            self::assertSame($texts[0], $names->text());
            self::assertSame($texts, json_decode((string) $names->attr('data-names-fit-texts-value'), true, flags: JSON_THROW_ON_ERROR));
        }
    }

    public function testTheSavedResultSaysWhoElseItCountsFor(): void
    {
        foreach (['everybody', 'nobody'] as $setting) {
            foreach ([[SolvingTimeSource::Stopwatch, true, true], [SolvingTimeSource::Stopwatch, false, false], [SolvingTimeSource::Form, true, false]] as $case => [$source, $withPlayer, $isSaid]) {
                $browser = $this->browser($setting);
                $people = $withPlayer ? [$this->code(PlayerFixture::PLAYER_WITH_STRIPE), 'Anna'] : ['Anna'];
                $timeId = $this->save($people, sprintf('03:%02d:%02d', strlen($setting), $case), $source);

                $line = $browser->request('GET', '/en/time-added/' . $timeId)->filter('[data-testid="result-counts-for"]');
                self::assertResponseIsSuccessful();
                self::assertSame(
                    $isSaid && $setting === 'everybody' ? ['It counts for ' . PlayerFixture::PLAYER_WITH_STRIPE_NAME . ' too, and they find it under the bell.'] : [],
                    $line->each(static fn (Crawler $text): string => $text->text()),
                    $setting . ' ' . $case,
                );
            }
        }
    }

    /**
     * @param list<string> $people
     */
    private function prepare(array $people): string
    {
        $id = Uuid::uuid7();
        $this->bus()->dispatch(new PrepareStopwatch($id, PlayerFixture::PLAYER_REGULAR_USER_ID, PuzzleFixture::PUZZLE_500_01, $people));
        self::getContainer()->get(EntityManagerInterface::class)->clear();

        return $id->toString();
    }

    /**
     * @param list<string> $people
     */
    private function save(array $people, string $time, SolvingTimeSource $source = SolvingTimeSource::Stopwatch): string
    {
        $timeId = Uuid::uuid7();
        $this->bus()->dispatch(new AddPuzzleSolvingTime(
            timeId: $timeId,
            userId: PlayerFixture::PLAYER_REGULAR_USER_ID,
            puzzleId: PuzzleFixture::PUZZLE_1500_01,
            competitionId: null,
            time: $time,
            comment: null,
            finishedPuzzlesPhoto: null,
            groupPlayers: $people,
            finishedAt: null,
            firstAttempt: false,
            unboxed: false,
            createdVia: $source,
        ));

        return $timeId->toString();
    }

    private function isHidden(Crawler $page, string $selector): bool
    {
        $element = $page->filter($selector);
        self::assertCount(1, $element, $selector);

        return in_array('d-none', explode(' ', (string) $element->attr('class')), true);
    }

    private function code(string $playerId): string
    {
        $code = self::getContainer()->get(Connection::class)->fetchOne('SELECT code FROM player WHERE id = ?', [$playerId]);
        self::assertIsString($code);

        return '#' . strtoupper($code);
    }

    private function browser(string $setting): KernelBrowser
    {
        self::ensureKernelShutdown();
        $this->overrideFeatureFlagEnvValue('STOPWATCH_TOGETHER', $setting);
        $browser = self::createClient();
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_REGULAR);

        return $browser;
    }
}
