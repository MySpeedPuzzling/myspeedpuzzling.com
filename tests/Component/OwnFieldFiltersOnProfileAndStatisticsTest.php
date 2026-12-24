<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Component;

use SpeedPuzzling\Web\Tests\CustomFieldsScenario;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\TestingLogin;
use SpeedPuzzling\Web\Value\CustomFieldType;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\UX\LiveComponent\Test\InteractsWithLiveComponents;
use Symfony\UX\LiveComponent\Test\TestLiveComponent;

/**
 * The owner's own fields as filters on their profile's puzzle list (free) and on their statistics (members), and never
 * for anybody else (docs/features/own-field-filters.md F1, F5, F6).
 */
final class OwnFieldFiltersOnProfileAndStatisticsTest extends WebTestCase
{
    use InteractsWithLiveComponents;

    private const string FREE = PlayerFixture::PLAYER_REGULAR;
    private const string FREE_USER = PlayerFixture::PLAYER_REGULAR_USER_ID;
    private const string MEMBER = PlayerFixture::PLAYER_WITH_STRIPE;
    private const string MEMBER_USER = PlayerFixture::PLAYER_WITH_STRIPE_USER_ID;

    private KernelBrowser $browser;
    private CustomFieldsScenario $scenario;

    protected function setUp(): void
    {
        $this->browser = self::createClient();
        $this->scenario = new CustomFieldsScenario(self::getContainer());
    }

    public function testTheOwnerFiltersTheirProfileListByAChoice(): void
    {
        [$acquired, $bought] = $this->boughtAndTraded(self::FREE, self::FREE_USER);
        TestingLogin::asPlayer($this->browser, self::FREE);

        $list = $this->profileList(self::FREE);
        $html = $list->render()->toString();
        self::assertStringContainsString('data-testid="profile-own-fields-open"', $html);
        self::assertStringNotContainsString('data-testid="profile-own-chip"', $html, 'The fields are read only once opened');
        $rowsBefore = $this->rowsOf($html);
        self::assertGreaterThan(1, $rowsBefore);

        $list->call('openOwnFields');
        $opened = new Crawler($list->render()->toString());
        self::assertSame(['Bought', 'Traded', 'Not filled'], $opened->filter('[data-testid="profile-own-field"][data-field="' . $acquired . '"] [data-testid="profile-own-chip"]')->each(static fn (Crawler $chip): string => trim($chip->text())));

        $list->call('toggleOwn', ['field' => $acquired, 'token' => $this->token($opened, 'profile-own-chip', 'Bought')]);
        $filtered = $list->render()->toString();
        self::assertSame(1, $this->rowsOf($filtered));
        self::assertStringContainsString($bought, $filtered, 'The row of the bought result is the one left');
        self::assertStringNotContainsString('Bought', $this->propsOf($filtered), 'The props carry a code, never the value');
        self::assertStringContainsString($acquired, $this->propsOf($filtered));
        self::assertCount(1, (new Crawler($filtered))->filter('.filter-pill-count'));

        $list->call('resetFilters');
        self::assertSame($rowsBefore, $this->rowsOf($list->render()->toString()));
    }

    public function testAVisitorGetsNothingOfTheOwnersFields(): void
    {
        [$acquired] = $this->boughtAndTraded(self::FREE, self::FREE_USER);
        TestingLogin::asPlayer($this->browser, self::MEMBER);

        $list = $this->profileList(self::FREE);
        $html = $list->render()->toString();
        self::assertStringNotContainsString('profile-own-fields', $html);
        $rows = $this->rowsOf($html);

        // Calling the actions by hand changes nothing
        $list->call('openOwnFields');
        $list->call('toggleOwn', ['field' => $acquired, 'token' => 'none']);
        $after = $list->render()->toString();
        self::assertSame($rows, $this->rowsOf($after));
        self::assertStringNotContainsString('profile-own-fields', $after);
        self::assertStringNotContainsString($acquired, $after);

        // Nor on the statistics
        $statistics = $this->statistics(self::FREE);
        self::assertStringNotContainsString('statistics-own-fields', $statistics->render()->toString());
    }

    public function testAMemberCountsAndFiltersTheirStatisticsByAChoice(): void
    {
        [$acquired] = $this->boughtAndTraded(self::MEMBER, self::MEMBER_USER);
        TestingLogin::asPlayer($this->browser, self::MEMBER);

        $statistics = $this->statistics(self::MEMBER);
        $page = new Crawler($statistics->render()->toString());
        $solves = $this->solves($page);
        $chips = $page->filter('[data-testid="statistics-own-field"][data-field="' . $acquired . '"] [data-testid="statistics-own-chip"]');
        self::assertSame(['Bought 1', 'Traded 1', 'Not filled ' . ($solves - 2)], $chips->each(static fn (Crawler $chip): string => preg_replace('/\s+/', ' ', trim($chip->text())) ?? ''));

        $statistics->call('toggleOwn', ['field' => $acquired, 'token' => $this->token($page, 'statistics-own-chip', 'Bought')]);
        $filtered = new Crawler($statistics->render()->toString());
        self::assertSame(1, $this->solves($filtered));
        // Facet counts: the field's own choice keeps its other values counted
        self::assertSame(['Bought 1', 'Traded 1', 'Not filled ' . ($solves - 2)], $filtered->filter('[data-testid="statistics-own-chip"]')->each(static fn (Crawler $chip): string => preg_replace('/\s+/', ' ', trim($chip->text())) ?? ''));
        $pill = $filtered->filter('[data-testid="statistics-filters"] .filter-pill--chosen');
        self::assertStringEndsWith(': Bought', trim($pill->filter('.filter-pill-words')->text()));
        self::assertSame('1', $filtered->filter('[data-testid="statistics-filters"] .filter-pill-count')->text());

        // Its × takes the field's filter away
        $statistics->call('removeFilter', ['filter' => 'own', 'value' => (string) $pill->filter('.filter-pill-remove')->attr('data-live-value-param')]);
        self::assertSame($solves, $this->solves(new Crawler($statistics->render()->toString())));
        $statistics->call('toggleOwn', ['field' => $acquired, 'token' => $this->token($page, 'statistics-own-chip', 'Bought')]);

        $statistics->call('clearFilters');
        self::assertSame($solves, $this->solves(new Crawler($statistics->render()->toString())));
    }

    public function testAFreeOwnerHasNoStatisticsSectionAndTheFilterIsStripped(): void
    {
        [$acquired] = $this->boughtAndTraded(self::FREE, self::FREE_USER);
        TestingLogin::asPlayer($this->browser, self::FREE);

        $statistics = $this->createLiveComponent('PlayerStatistics', ['playerId' => self::FREE, 'showAll' => true, 'own' => [$acquired => 'none']], $this->browser);
        $statistics->setRouteLocale('en');
        self::assertStringNotContainsString('statistics-own-fields', $statistics->render()->toString());
    }

    /**
     * @return array{string, string, string}
     */
    private function boughtAndTraded(string $playerId, string $userId): array
    {
        $acquired = $this->scenario->field($playerId, 'Acquired', CustomFieldType::Choice, ['Bought', 'Traded']);
        $bought = $this->scenario->result($userId);
        $traded = $this->scenario->result($userId, time: '05:30:00', daysAgo: 4);
        $this->scenario->setValues($bought, $playerId, [$acquired => 'Bought']);
        $this->scenario->setValues($traded, $playerId, [$acquired => 'Traded']);
        $this->scenario->forgetLoadedEntities();

        return [$acquired, $bought, $traded];
    }

    private function profileList(string $playerId): TestLiveComponent
    {
        $component = $this->createLiveComponent('PlayerSolvedPuzzles', ['playerId' => $playerId], $this->browser);
        $component->setRouteLocale('en');

        return $component;
    }

    private function rowsOf(string $html): int
    {
        return substr_count($html, 'data-controller="row-link"');
    }

    private function propsOf(string $html): string
    {
        $props = (new Crawler($html))->filter('[data-live-props-value]')->first()->attr('data-live-props-value');
        self::assertNotNull($props);

        return html_entity_decode($props);
    }

    private function statistics(string $playerId): TestLiveComponent
    {
        $component = $this->createLiveComponent('PlayerStatistics', ['playerId' => $playerId, 'showAll' => true], $this->browser);
        $component->setRouteLocale('en');

        return $component;
    }

    private function token(Crawler $page, string $testId, string $label): string
    {
        $chip = $page->filter('[data-testid="' . $testId . '"]')->reduce(static fn (Crawler $chip): bool => preg_match('/^' . preg_quote($label, '/') . '(\s+[\d,]+)?$/u', trim((string) preg_replace('/\s+/u', ' ', $chip->text()))) === 1);
        self::assertCount(1, $chip, 'One chip ' . $label);

        return (string) $chip->attr('data-live-token-param');
    }

    private function solves(Crawler $page): int
    {
        self::assertSame(1, preg_match('~data-testid="statistics-solves">([\d,]+)</dd>~', $page->html(), $match));

        return (int) str_replace(',', '', $match[1]);
    }
}
