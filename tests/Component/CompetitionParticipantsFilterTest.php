<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Component;

use SpeedPuzzling\Web\Component\CompetitionParticipants;
use SpeedPuzzling\Web\Tests\DataFixtures\CompetitionFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\TestingLogin;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\UX\LiveComponent\Test\InteractsWithLiveComponents;

/**
 * The filters above "Who's going" (docs/design-system/filters.md): kept in the address, so Back brings them again, and first
 * tries for members only - also for somebody who types or is sent the address.
 */
final class CompetitionParticipantsFilterTest extends WebTestCase
{
    use InteractsWithLiveComponents;

    private const string EVENT = '/en/events/wjpc-2024';

    private KernelBrowser $browser;

    protected function setUp(): void
    {
        $this->browser = self::createClient();
    }

    public function testAMemberSwitchesFirstTriesOnAndOffWithThePill(): void
    {
        TestingLogin::asPlayer($this->browser, PlayerFixture::PLAYER_WITH_STRIPE);
        $list = $this->createLiveComponent('CompetitionParticipants', ['competitionId' => CompetitionFixture::COMPETITION_WJPC_2024], $this->browser);

        self::assertSame(['First tries' => 'false'], $this->pills($list->render()->crawler()));

        $list->call('toggleFilter', ['filter' => 'first_tries']);
        self::assertSame(['First tries' => 'true'], $this->pills($list->render()->crawler()));

        $list->call('toggleFilter', ['filter' => 'first_tries']);
        self::assertSame(['First tries' => 'false'], $this->pills($list->render()->crawler()));
    }

    public function testTheAddressBringsTheFiltersBackForAMember(): void
    {
        TestingLogin::asPlayer($this->browser, PlayerFixture::PLAYER_WITH_STRIPE);
        $page = $this->browser->request('GET', self::EVENT);
        $round = (string) $page->filter('[data-live-round-id-param]')->first()->attr('data-live-round-id-param');

        self::assertSame(['First tries' => 'false'], $this->pills($page), 'A fresh visit starts without filters');
        self::assertCount(0, $page->filter('[data-live-round-id-param].text-light'));

        $page = $this->browser->request('GET', self::EVENT, ['first_tries' => '1', 'rounds' => [$round]]);

        self::assertSame(['First tries' => 'true'], $this->pills($page));
        self::assertSame([$round], $page->filter('[data-live-round-id-param].text-light')->extract(['data-live-round-id-param']));
    }

    public function testFirstTriesFromTheAddressAreIgnoredWithoutAMembership(): void
    {
        foreach ([null, PlayerFixture::PLAYER_REGULAR] as $viewer) {
            $this->browser->getCookieJar()->clear();

            if ($viewer !== null) {
                TestingLogin::asPlayer($this->browser, $viewer);
            }

            $page = $this->browser->request('GET', self::EVENT, ['first_tries' => '1']);
            self::assertSame([], $this->pills($page));
            self::assertSame('#membersExclusiveModal', $page->filter('[data-testid="filters-locked"]')->attr('data-bs-target'));

            $list = $this->createLiveComponent('CompetitionParticipants', ['competitionId' => CompetitionFixture::COMPETITION_WJPC_2024, 'firstTryOnly' => true], $this->browser);
            $component = $list->call('toggleFilter', ['filter' => 'first_tries'])->component();
            self::assertInstanceOf(CompetitionParticipants::class, $component);
            self::assertFalse($component->firstTryOnly);
        }
    }

    /**
     * Without rounds the row of filters is not on the page, so nothing there could switch a filter off again
     */
    public function testAnEventWithoutRoundsHasNoFilter(): void
    {
        TestingLogin::asPlayer($this->browser, PlayerFixture::PLAYER_WITH_STRIPE);

        $list = $this->createLiveComponent('CompetitionParticipants', ['competitionId' => CompetitionFixture::COMPETITION_CZECH_NATIONALS_2024, 'firstTryOnly' => true], $this->browser);
        self::assertCount(0, $list->render()->crawler()->filter('.filter-bar'));

        $component = $list->component();
        self::assertInstanceOf(CompetitionParticipants::class, $component);
        self::assertFalse($component->firstTryOnly);
    }

    public function testAWrongAddressShowsTheWholeList(): void
    {
        TestingLogin::asPlayer($this->browser, PlayerFixture::PLAYER_WITH_STRIPE);
        $everybody = $this->browser->request('GET', self::EVENT)->filter('.wjpc-participant-name')->count();
        self::assertGreaterThan(0, $everybody);

        foreach (['rounds=abc', 'rounds[]=', 'rounds[]=abc', 'rounds[][a]=b', 'rounds[]=018d0000-0000-0000-0000-00000000ffff', 'first_tries[]=1', 'first_tries=', 'first_tries=0'] as $query) {
            $page = $this->browser->request('GET', self::EVENT . '?' . $query);

            self::assertResponseIsSuccessful($query);
            self::assertCount($everybody, $page->filter('.wjpc-participant-name'), $query);
            self::assertCount(0, $page->filter('[data-live-round-id-param].text-light'), $query);
            self::assertSame(['First tries' => 'false'], $this->pills($page), $query);
        }

        // Live reads any other word as a yes: the pill says so, and a tap switches it off
        self::assertSame(['First tries' => 'true'], $this->pills($this->browser->request('GET', self::EVENT . '?first_tries=xyz')));
    }

    public function testSearchEnginesHearOfTheAddressWithoutFiltersOnly(): void
    {
        self::assertCount(0, $this->browser->request('GET', self::EVENT)->filter('a[href*="first_tries"], a[href*="rounds"]'));

        $page = $this->browser->request('GET', self::EVENT . '?rounds[]=abc&first_tries=1');

        self::assertSame('http://localhost' . self::EVENT, $page->filter('link[rel="canonical"]')->attr('href'));
        self::assertCount(0, $page->filter('link[rel="alternate"][hreflang]'));
    }

    /**
     * @return array<string, null|string>
     */
    private function pills(Crawler $page): array
    {
        $pills = [];

        foreach ($page->filter('.filter-bar [aria-pressed]') as $pill) {
            $pill = new Crawler($pill);
            $pills[trim($pill->text())] = $pill->attr('aria-pressed');
        }

        return $pills;
    }
}
