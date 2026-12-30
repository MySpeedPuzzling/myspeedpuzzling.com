<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Controller\OfficialResults;

use DateTimeImmutable;
use Doctrine\DBAL\Connection;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Message\AddPuzzleSolvingTime;
use SpeedPuzzling\Web\Tests\CompetitionToolkit\RoundPuzzleFormatSetup;
use SpeedPuzzling\Web\Tests\DataFixtures\OfficialResultsFixture as F;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PuzzleFixture;
use SpeedPuzzling\Web\Tests\QueryCountAssertions;
use SpeedPuzzling\Web\Tests\TestClock;
use SpeedPuzzling\Web\Tests\TestingLogin;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * "Your official times" of an event (official-results.md): the card on the event's page, the list, the first line of a
 * round's page, and the way there after connecting to a name - on the Results Cup, where PLAYER_ADMIN is Anna: 1:00:00 in
 * Group A, 1:30:00 with Ben in the pairs.
 */
final class OwnOfficialTimesTest extends WebTestCase
{
    use QueryCountAssertions;
    use RoundPuzzleFormatSetup;

    private const string LIST_URL = '/en/your-official-times/' . F::COMPETITION_RESULTS_CUP;
    private const string EVENT_URL = '/en/events/results-cup';
    private const string GROUP_A_URL = '/en/events/results-cup/results/group-a';
    private const string ANNA = 'participant_round:' . F::ENTRY_A_ANNA;
    private const string SHARKS = 'team:' . F::TEAM_SHARKS;

    private KernelBrowser $browser;

    protected function setUp(): void
    {
        $this->browser = self::createClient();
        $this->database()->executeStatement('UPDATE competition_round SET results_published_at = ' . TestClock::SQL_NOW . ' WHERE id = :id', ['id' => F::ROUND_PAIRS]);
    }

    public function testTheCardCountsTheRowsTheListOffers(): void
    {
        TestingLogin::asPlayer($this->browser, PlayerFixture::PLAYER_ADMIN);

        $page = $this->browser->request('GET', self::EVENT_URL);
        self::assertSelectorTextContains('[data-own-official-times]', '2 of your times are not on your profile yet.');
        self::assertSame(self::LIST_URL, $page->filter('[data-own-official-times-action]')->attr('href'));

        $list = $this->browser->request('GET', self::LIST_URL);
        self::assertResponseIsSuccessful();
        self::assertStringContainsString('no-store', (string) $this->browser->getResponse()->headers->get('Cache-Control'));
        self::assertSelectorExists('meta[name="robots"][content="noindex, nofollow"]');
        self::assertSame([self::ANNA => 'offer', self::SHARKS => 'offer'], self::states($list));
        self::assertStringContainsString('01:00:00', self::row($list, self::ANNA)->text());
        self::assertStringContainsString('with Ben Steady', self::row($list, self::SHARKS)->text());

        // The very buttons of the rounds' own pages
        foreach ([self::GROUP_A_URL => self::ANNA, '/en/events/results-cup/results/pairs' => self::SHARKS] as $url => $entry) {
            $button = self::row($list, $entry)->filter('[data-official-add-to-profile]')->attr('href');
            $round = $this->browser->request('GET', $url);
            self::assertSame($button, $round->filter('[data-official-entry="' . $entry . '"] [data-official-add-to-profile]')->attr('href'));
        }

        // Added: off the list. All of them: nothing left, no card
        $this->addTime(PuzzleFixture::PUZZLE_1000_05, '1:00:00', F::COMPETITION_RESULTS_CUP);
        self::assertSame([self::SHARKS => 'offer'], self::states($this->browser->request('GET', self::LIST_URL)));
        $this->unpublishThePairs();
        $this->browser->request('GET', self::LIST_URL);
        self::assertSelectorTextContains('[data-testid="own-official-times-none"]', 'All your times are on your profile');
        $this->browser->request('GET', self::EVENT_URL);
        self::assertSelectorNotExists('[data-own-official-times]');
    }

    /**
     * A time they typed themselves in the event's days, a few seconds off: linked first, and counted by "Link my results"
     */
    public function testATimeThatMayBeTheSameSolveIsLinkedFirst(): void
    {
        $day = $this->database()->fetchOne('SELECT date_from FROM competition WHERE id = :id', ['id' => F::COMPETITION_RESULTS_CUP]);
        self::assertIsString($day);
        $this->addTime(PuzzleFixture::PUZZLE_1000_05, '1:00:07', null, new DateTimeImmutable($day));
        // Another try of these days: the nearest time is the one named
        $this->addTime(PuzzleFixture::PUZZLE_1000_05, '0:41:00', null, new DateTimeImmutable($day)->modify('+1 day'));
        TestingLogin::asPlayer($this->browser, PlayerFixture::PLAYER_ADMIN);

        $row = self::row($this->browser->request('GET', self::LIST_URL), self::ANNA);
        self::assertStringContainsString('You already have 01:00:07 on this puzzle', $row->filter('[data-maybe-the-same]')->text());
        self::assertSame('/en/new-event/' . F::COMPETITION_RESULTS_CUP . '/link-results?from=event', $row->filter('.btn')->first()->attr('href'));
        self::assertCount(1, $row->filter('[data-official-add-to-profile]'));

        // The card on the round's page says the same as the list, with the same buttons in the same order and look
        $offer = $this->browser->request('GET', self::GROUP_A_URL)->filter('[data-official-own-offer]');
        self::assertCount(1, $offer);
        self::assertSame($row->filter('[data-maybe-the-same]')->text(), $offer->filter('[data-maybe-the-same]')->text());
        $buttons = static fn (Crawler $of): array => $of->filter('.btn')->extract(['href', 'class', '_text']);
        self::assertCount(2, $buttons($row));
        self::assertSame($buttons($row), $buttons($offer));

        $this->browser->request('GET', self::EVENT_URL);
        self::assertSelectorTextContains('[data-own-official-times]', '1 of your times is not on your profile yet.');
        self::assertSelectorTextContains('[data-link-my-results]', '2 of your results');
    }

    /**
     * A time of theirs linked to the event but to no round is linked to it, not added again
     */
    public function testATimeOfTheEventWithoutARoundIsLinked(): void
    {
        $this->addTime(PuzzleFixture::PUZZLE_1000_05, '1:00:00', F::COMPETITION_RESULTS_CUP);
        $this->database()->executeStatement('UPDATE puzzle_solving_time SET competition_round_id = NULL WHERE player_id = :player AND competition_id = :event', ['player' => PlayerFixture::PLAYER_ADMIN, 'event' => F::COMPETITION_RESULTS_CUP]);
        TestingLogin::asPlayer($this->browser, PlayerFixture::PLAYER_ADMIN);

        $list = $this->browser->request('GET', self::LIST_URL);
        self::assertSame([self::SHARKS => 'offer', self::ANNA => 'link_to_round'], self::states($list), 'Those to add first.');

        $this->browser->submit($list->filter('[data-official-link-to-round]')->form());
        self::assertResponseRedirects(self::LIST_URL);
        self::assertSame([self::SHARKS => 'offer'], self::states($this->browser->followRedirect()));
    }

    /**
     * The list is the session's player's: the same address tells somebody else nothing of Anna
     */
    public function testNobodyReadsSomebodyElsesTimes(): void
    {
        // Hugo - on the list too, with nothing of his published
        $this->unpublishThePairs();
        TestingLogin::asPlayer($this->browser, PlayerFixture::PLAYER_REGULAR);
        $list = $this->browser->request('GET', self::LIST_URL);
        self::assertSelectorTextContains('[data-testid="own-official-times-none"]', 'No official times of yours here yet');
        self::assertStringNotContainsString('Anna', $list->filter('main')->text());
        $this->browser->request('GET', self::EVENT_URL);
        self::assertSelectorNotExists('[data-own-official-times]');

        self::ensureKernelShutdown();
        $guest = self::createClient();
        $guest->request('GET', self::LIST_URL);
        self::assertResponseRedirects();
    }

    /**
     * A partner is the organiser's name of them, as in the pair's own row on the round's page: never a private player's
     * profile, nor a link to it
     */
    public function testAPrivatePartnerIsTheOrganisersNameOnly(): void
    {
        $this->database()->executeStatement('UPDATE competition_participant SET player_id = :player WHERE id = :id', ['player' => PlayerFixture::PLAYER_PRIVATE, 'id' => F::PARTICIPANT_BEN]);
        TestingLogin::asPlayer($this->browser, PlayerFixture::PLAYER_ADMIN);

        $list = $this->browser->request('GET', self::LIST_URL)->filter('[data-own-official-times-list]');
        self::assertStringContainsString('with Ben Steady', $list->text());
        self::assertStringNotContainsString('Jane Smith', $list->html());
        self::assertStringNotContainsString(PlayerFixture::PLAYER_PRIVATE, $list->html());
    }

    public function testNoListForADraftAndForAnOnlineEvent(): void
    {
        TestingLogin::asPlayer($this->browser, PlayerFixture::PLAYER_ADMIN);

        foreach (['is_draft', 'is_online'] as $flag) {
            $this->database()->executeStatement("UPDATE competition SET {$flag} = true WHERE id = :id", ['id' => F::COMPETITION_RESULTS_CUP]);

            // An admin sees the draft's page - nobody's time goes to one
            $this->browser->request('GET', self::EVENT_URL);
            self::assertResponseIsSuccessful();
            self::assertSelectorNotExists('[data-own-official-times]', $flag);
            $this->browser->request('GET', self::GROUP_A_URL);
            self::assertSelectorExists('[data-official-results]');
            self::assertSelectorNotExists('[data-official-own-offer]', $flag);
            $this->browser->request('GET', self::LIST_URL);
            self::assertResponseStatusCodeSame(404, $flag);

            $this->database()->executeStatement("UPDATE competition SET {$flag} = false WHERE id = :id", ['id' => F::COMPETITION_RESULTS_CUP]);
        }
    }

    public function testARoundsPageStartsWithTheOwnOffer(): void
    {
        $this->startCountingQueries($this->browser);
        $this->browser->request('GET', self::GROUP_A_URL);
        self::assertSelectorNotExists('[data-official-own-offer]');
        self::assertSame(0, $this->looseTimesStatements(), 'A guest pays nothing.');

        TestingLogin::asPlayer($this->browser, PlayerFixture::PLAYER_ADMIN);
        $this->startCountingQueries($this->browser);
        $page = $this->browser->request('GET', self::GROUP_A_URL);
        self::assertSame(1, $this->looseTimesStatements());
        self::assertSelectorTextContains('[data-official-own-offers]', 'Your official time:');
        self::assertSelectorTextContains('[data-official-own-offer]', '01:00:00');
        self::assertSelectorNotExists('[data-official-own-offer] [data-link-the-same]');
        $html = (string) $this->browser->getResponse()->getContent();
        self::assertLessThan(strpos($html, 'class="round-puzzle"'), strpos($html, 'data-official-own-offer'), 'Before the puzzles and their "Add my time".');
        self::assertSame(
            $page->filter('[data-official-add-to-profile]')->attr('href'),
            $page->filter('[data-official-own-offer-action]')->attr('href'),
        );

        $this->addTime(PuzzleFixture::PUZZLE_1000_05, '1:00:00', F::COMPETITION_RESULTS_CUP);
        $this->startCountingQueries($this->browser);
        $this->browser->request('GET', self::GROUP_A_URL);
        self::assertSelectorNotExists('[data-official-own-offer]');
        self::assertSame(0, $this->looseTimesStatements(), 'Nor does somebody with nothing to add.');
    }

    /**
     * How often the last request looked for a time that may be the same solve (GetLinkableSolvingTimes::likelyOnPuzzles())
     */
    private function looseTimesStatements(): int
    {
        return count(array_filter(
            $this->executedSql($this->browser),
            static fn (string $sql): bool => str_contains($sql, 'SELECT pst.puzzle_id, pst.puzzling_type, pst.seconds_to_solve'),
        ));
    }

    /**
     * Hugo solved three puzzles of a round people choose from: a row and a line for each but the one still kept secret,
     * which is not said to be there
     */
    public function testEachChosenPuzzleIsOfferedAndTheSecretOneNot(): void
    {
        $this->unpublishThePairs();
        $big = self::addRoundPuzzles($this->database());
        self::makePick($this->database(), 3);
        $this->database()->executeStatement('UPDATE competition_round SET results_published_at = ' . TestClock::SQL_NOW . ' WHERE id = :id', ['id' => self::ROUND]);
        $this->database()->executeStatement('UPDATE competition_participant_round SET result_puzzles = :puzzles WHERE id = :id', [
            'id' => F::ENTRY_B_HUGO,
            'puzzles' => json_encode([
                ['roundPuzzleId' => $big, 'done' => true, 'atSeconds' => 2700],
                ['roundPuzzleId' => self::PUBLIC, 'done' => true, 'atSeconds' => 4500],
                ['roundPuzzleId' => self::SECRET, 'done' => true, 'atSeconds' => 6000],
            ], JSON_THROW_ON_ERROR),
        ]);
        TestingLogin::asPlayer($this->browser, PlayerFixture::PLAYER_REGULAR);

        $list = $this->browser->request('GET', self::LIST_URL);
        self::assertSame(['Puzzle 17', self::PUBLIC_NAME], $list->filter('[data-own-official-time] .form-check-label:not([for$="first-try"])')->each(static fn (Crawler $name): string => $name->text()));
        self::assertStringNotContainsString(self::SECRET_NAME, (string) $this->browser->getResponse()->getContent());

        $page = $this->browser->request('GET', '/en/events/results-cup/results/group-b');
        $links = static fn (Crawler $buttons): array => $buttons->each(static fn (Crawler $button): string => (string) $button->attr('href'));
        self::assertCount(1, $page->filter('[data-official-own-offers]'));
        self::assertCount(2, $page->filter('[data-official-own-offer]'));
        self::assertSame(
            $links($page->filter('[data-official-add-to-profile]')),
            $links($page->filter('[data-official-own-offer-action]')),
        );
        self::assertSelectorTextContains('[data-official-own-offer]', '00:45:00');
        self::assertStringNotContainsString(self::SECRET_NAME, (string) $this->browser->getResponse()->getContent());
    }

    /**
     * Ben is on the list with a time in Group A and nobody's yet
     */
    public function testConnectingToANameLeadsToItsTimes(): void
    {
        $this->database()->executeStatement("UPDATE competition_participant SET claim_token = 'C1aimBenSteady22222222' WHERE id = :id", ['id' => F::PARTICIPANT_BEN]);
        $this->database()->executeStatement('UPDATE competition SET competitor_pages = true WHERE id = :id', ['id' => F::COMPETITION_RESULTS_CUP]);

        // The join page
        TestingLogin::asPlayer($this->browser, PlayerFixture::PLAYER_WITH_FAVORITES);
        $this->browser->request('POST', '/en/join-event/' . F::COMPETITION_RESULTS_CUP, ['participant_id' => F::PARTICIPANT_BEN]);
        self::assertResponseRedirects(self::LIST_URL);
        $list = $this->browser->followRedirect();
        self::assertSame(['participant_round:' . F::ENTRY_A_BEN => 'offer', self::SHARKS => 'offer'], self::states($list));
        self::assertSelectorExists('[data-flash="success"]');

        // "This is me" on the competitor page
        $this->unlinkBen();
        $page = $this->browser->request('GET', '/en/competitor/' . F::COMPETITION_RESULTS_CUP . '/p/' . F::PARTICIPANT_BEN);
        $this->browser->submit($page->filter('[data-competitor-claim-person] form')->form());
        self::assertResponseRedirects(self::LIST_URL);

        // The claim slip
        $this->unlinkBen();
        $page = $this->browser->request('GET', '/en/claim/C1aimBenSteady22222222');
        $this->browser->request('POST', '/en/claim/C1aimBenSteady22222222', [
            '_token' => (string) $page->filter('[data-claim-confirm]')->closest('form')?->filter('input[name="_token"]')->attr('value'),
        ], server: ['HTTP_ORIGIN' => 'http://localhost']);
        self::assertResponseRedirects(self::LIST_URL);

        // Nothing to add: where that way always led
        $this->unlinkBen();
        $this->database()->executeStatement('UPDATE competition_round SET results_published_at = NULL WHERE competition_id = :id', ['id' => F::COMPETITION_RESULTS_CUP]);
        $this->browser->request('POST', '/en/join-event/' . F::COMPETITION_RESULTS_CUP, ['participant_id' => F::PARTICIPANT_BEN]);
        self::assertResponseRedirects(self::EVENT_URL);
    }

    private function unpublishThePairs(): void
    {
        $this->database()->executeStatement('UPDATE competition_round SET results_published_at = NULL WHERE id = :id', ['id' => F::ROUND_PAIRS]);
    }

    private function unlinkBen(): void
    {
        $this->database()->executeStatement('UPDATE competition_participant SET player_id = NULL, connected_at = NULL, connected_via = NULL WHERE id = :id', ['id' => F::PARTICIPANT_BEN]);
    }

    /**
     * @return array<string, string> entry => state, in the order of the page
     */
    private static function states(Crawler $list): array
    {
        $states = [];

        foreach ($list->filter('[data-own-official-time]')->each(static fn (Crawler $row): array => [(string) $row->attr('data-own-official-time'), (string) $row->attr('data-state')]) as [$entry, $state]) {
            $states[$entry] = $state;
        }

        return $states;
    }

    private static function row(Crawler $list, string $entry): Crawler
    {
        return $list->filter('[data-own-official-time="' . $entry . '"]');
    }

    private function addTime(string $puzzleId, string $time, null|string $competitionId, null|DateTimeImmutable $finishedAt = null): void
    {
        self::getContainer()->get(MessageBusInterface::class)->dispatch(new AddPuzzleSolvingTime(
            timeId: Uuid::uuid7(),
            userId: 'auth0|admin003',
            puzzleId: $puzzleId,
            competitionId: $competitionId,
            time: $time,
            comment: null,
            finishedPuzzlesPhoto: null,
            groupPlayers: [],
            finishedAt: $finishedAt,
            firstAttempt: false,
            unboxed: false,
        ));
    }

    private function database(): Connection
    {
        return self::getContainer()->get(Connection::class);
    }
}
