<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Component;

use DateTimeImmutable;
use SpeedPuzzling\Web\Query\GetUserPuzzleStatuses;
use SpeedPuzzling\Web\Tests\ComparisonSeeding;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\TestingLogin;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\UX\LiveComponent\Test\InteractsWithLiveComponents;

/**
 * The puzzle's page shows a player their own time that waits for verification (docs/features/puzzle-page.md "My card first"): a
 * line of its own, in no number and without a place - and to everybody else such a time does not exist.
 */
final class PuzzleTimesWaitingTimeTest extends WebTestCase
{
    use ComparisonSeeding;
    use InteractsWithLiveComponents;

    private const string ME = PlayerFixture::PLAYER_REGULAR;
    private const string PARTNER = PlayerFixture::PLAYER_WITH_FAVORITES;

    private KernelBrowser $browser;
    private string $puzzleId;

    protected function setUp(): void
    {
        $this->browser = self::createClient();
        $this->puzzleId = $this->seedPuzzle(500, 'Waits here', $this->seedManufacturer('Brand of the waiting one'));
        $this->time(PlayerFixture::PLAYER_WITH_STRIPE, 3600);
    }

    public function testAloneAndTogetherItIsALineOfTheirOwnAndEverybodyElsesPageStaysAsItWas(): void
    {
        $others = [null, PlayerFixture::PLAYER_WITH_STRIPE, PlayerFixture::PLAYER_ADMIN];
        // But for the second it was rendered in and the forms' tokens, which are new in every render
        $pages = fn (): array => array_map(fn (null|string $viewer): string => (string) preg_replace('~((?:name="msp-rendered-at" content|name="_token" value|-token-value)=")[^"]+~', '$1', $this->page($viewer)), $others);
        $before = $pages();
        self::assertCount(0, $this->lines(self::ME));

        $alone = $this->time(self::ME, 61, suspicious: true);
        $pair = $this->time(self::ME, 83, suspicious: true, teamId: $this->seedTeam([self::ME, self::PARTNER]));

        $lines = $this->lines(self::ME);
        self::assertCount(2, $lines);
        $texts = $lines->each(static fn (Crawler $line): string => $line->text());
        self::assertSame(['/en/result/' . $alone, '/en/result/' . $pair], self::sorted($lines->extract(['href'])));
        self::assertCount(2, $lines->filter('[data-testid="suspicious-badge"]'));
        self::assertStringContainsString('00:01:01', implode(' ', $texts));
        self::assertStringContainsString('00:01:23', implode(' ', $texts));
        self::assertCount(1, array_filter($texts, static fn (string $text): bool => str_contains($text, 'Pair')));

        foreach ($texts as $text) {
            self::assertStringContainsString('Your time', $text);
            self::assertStringContainsString('Verification needed', $text);
            self::assertStringNotContainsStringIgnoringCase('suspicious', $text);
        }

        // In the pair, not in the other one
        $partners = $this->lines(self::PARTNER);
        self::assertSame(['/en/result/' . $pair], $partners->extract(['href']));

        self::assertSame($before, $pages(), 'To everybody else the page is the same as before, to the last letter');
    }

    public function testItIsInNoNumberAndHasNoPlace(): void
    {
        $this->time(self::ME, 4000);
        $numbers = fn (): array => [
            trim($this->crawler(self::ME)->filter('[data-testid="my-best"]')->text()),
            $this->crawler(self::ME)->filter('.my-attempts-fold')->text(),
            $this->crawler(self::ME)->filter('.puzzle-category-types')->text(''),
            $this->crawler(self::ME)->filter('.times-list')->text(''),
        ];
        $before = $numbers();
        self::assertStringContainsString('01:06:40', $before[0]);

        $this->time(self::ME, 61, suspicious: true);

        self::assertSame($before, $numbers(), 'Faster than all of them, it changes nothing');
        $line = $this->lines(self::ME);
        self::assertCount(1, $line);
        // What counts leads
        self::assertStringContainsString('numbers', (string) $line->previousAll()->first()->attr('class'));
        self::assertDoesNotMatchRegularExpression('/#\d|[+−]\d/u', $line->text());
    }

    public function testItStaysOnTheOtherTabsAndHidesNothingTheyHaveWithOthers(): void
    {
        $this->time(self::ME, 2500, teamId: $this->seedTeam([self::ME, self::PARTNER]));
        self::assertCount(1, $this->crawler(self::ME)->filter('[data-testid="my-result-with-others"]'));
        $this->time(self::ME, 61, suspicious: true);

        $page = $this->crawler(self::ME);
        self::assertCount(1, $page->filter('[data-testid="my-waiting-time"]'));
        self::assertCount(1, $page->filter('[data-testid="my-result-with-others"]'));

        $component = $this->createLiveComponent('PuzzleTimes', ['puzzleId' => $this->puzzleId, 'piecesCount' => 500, 'category' => 'solo'], $this->browser);
        $component->setRouteLocale('en');
        $component->call('changeResultsCategory', ['category' => 'duo']);
        $line = new Crawler($component->render()->toString())->filter('[data-testid="my-waiting-time"]');
        self::assertCount(1, $line);
        // Alone, under the tab of the pairs: said, as a pair is under Solo
        self::assertStringContainsString('Solo', $line->text());
        self::assertStringNotContainsString('Solo', $page->filter('[data-testid="my-waiting-time"]')->text());
    }

    /**
     * The sentence is about the open tab: what waits alone says nothing about the pairs
     */
    public function testNobodyElseIsSaidOnTheTabOfItsKindOnly(): void
    {
        $this->puzzleId = $this->seedPuzzle(500, 'Nobody yet', $this->seedManufacturer('Brand of nobody'));
        $says = function (string $category): string {
            TestingLogin::asPlayer($this->browser, self::ME);
            $component = $this->createLiveComponent('PuzzleTimes', ['puzzleId' => $this->puzzleId, 'piecesCount' => 500, 'category' => $category], $this->browser);
            $component->setRouteLocale('en');

            return trim(new Crawler($component->render()->toString())->filter('[data-testid="be-first-to-solve"]')->text());
        };
        $invites = 'Nobody has a time yet. Be the first.';
        self::assertSame([$invites, $invites, $invites], array_map($says, ['solo', 'duo', 'group']));

        $this->time(self::ME, 61, suspicious: true);
        self::getContainer()->get(GetUserPuzzleStatuses::class)->reset();
        self::assertSame(['Nobody else has a time yet.', $invites, $invites], array_map($says, ['solo', 'duo', 'group']));

        $this->time(self::ME, 83, suspicious: true, teamId: $this->seedTeam([self::ME, self::PARTNER]));
        self::getContainer()->get(GetUserPuzzleStatuses::class)->reset();
        self::assertSame(['Nobody else has a time yet.', 'Nobody else has a time yet.', $invites], array_map($says, ['solo', 'duo', 'group']));
    }

    private function time(string $playerId, int $seconds, bool $suspicious = false, null|string $teamId = null): string
    {
        return $this->seedTime($playerId, $this->puzzleId, $seconds, new DateTimeImmutable('2025-03-01'), suspicious: $suspicious, teamId: $teamId);
    }

    private function lines(string $viewer): Crawler
    {
        return $this->crawler($viewer)->filter('#puzzle-me [data-testid="my-waiting-time"]');
    }

    private function crawler(string $viewer): Crawler
    {
        return new Crawler($this->page($viewer));
    }

    private function page(null|string $viewer): string
    {
        $this->browser->getCookieJar()->clear();
        $this->browser->restart();

        if ($viewer !== null) {
            TestingLogin::asPlayer($this->browser, $viewer);
        }

        $this->browser->request('GET', '/en/puzzle/' . $this->puzzleId);
        self::assertResponseIsSuccessful();

        return (string) $this->browser->getResponse()->getContent();
    }

    /**
     * @param array<mixed> $values
     *
     * @return list<mixed>
     */
    private static function sorted(array $values): array
    {
        sort($values);

        return $values;
    }
}
