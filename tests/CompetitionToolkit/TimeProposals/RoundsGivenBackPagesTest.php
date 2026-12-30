<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\CompetitionToolkit\TimeProposals;

use SpeedPuzzling\Web\Tests\DataFixtures\OfficialResultsFixture as Cup;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\TestClock;
use SpeedPuzzling\Web\Tests\TestingLogin;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\DomCrawler\Crawler;

/**
 * The four places where somebody takes over another name of the event say first what becomes of their rounds
 * (Component\RoundsGivenBack): "Change name", "Is this you?" on the event page, the claim link, "This is me" on a competitor page.
 */
final class RoundsGivenBackPagesTest extends WebTestCase
{
    use TakesOverAnotherName;

    private const string CHANGE_NAME = '/en/join-event/' . Cup::COMPETITION_RESULTS_CUP . '?participant=' . Cup::PARTICIPANT_BEN;
    private const string EVENT_PAGE = '/en/events/results-cup';
    private const string CLAIM_LINK = '/en/claim/' . self::TOKEN;
    private const string COMPETITOR_PAGE = '/en/competitor/' . Cup::COMPETITION_RESULTS_CUP . '/p/' . Cup::PARTICIPANT_BEN;

    private const string GIVES_BACK = 'You give back your round still ahead: Group B.';
    private const string AGAIN = ' You can choose rounds again under the new name while registration is open.';
    private const string AGAIN_IF_FREE = ' You can choose rounds again under the new name while registration is open and there is a free spot.';
    private const string ONLY_THE_ORGANISER = ' You can\'t choose this round again yourself, only the organiser can put you back.';
    private const string CHANGED = 'Your rounds have changed since you opened the page.';
    private const string REFEREE = ' Final is running: if you change now, the referee enters your time.';

    private KernelBrowser $browser;

    protected function setUp(): void
    {
        $this->browser = self::createClient();
        self::aPlayerInTheFinal();
        // Named as they are, so the event page asks them
        self::db()->executeStatement('UPDATE competition_participant SET name = (SELECT name FROM player WHERE id = ?), country = NULL, claim_token = ? WHERE id = ?', [PlayerFixture::PLAYER_WITH_FAVORITES, self::TOKEN, Cup::PARTICIPANT_BEN]);
        // The second of its two days is still to come, so registration may be open
        self::db()->executeStatement('UPDATE competition SET date_to = ? WHERE id = ?', [TestClock::now()->modify('+1 day')->format('Y-m-d H:i:s'), Cup::COMPETITION_RESULTS_CUP]);
        TestingLogin::asPlayer($this->browser, PlayerFixture::PLAYER_WITH_FAVORITES);
    }

    public function testEveryPlaceSaysIt(): void
    {
        self::roundsAreChosen();

        self::assertSame(self::GIVES_BACK . self::AGAIN . self::REFEREE, $this->said(self::CHANGE_NAME));
        self::assertSame(self::GIVES_BACK . self::AGAIN . self::REFEREE, $this->said(self::COMPETITOR_PAGE));
        // The link proves who they are: their time still counts
        self::assertSame(self::GIVES_BACK . self::AGAIN, $this->said(self::CLAIM_LINK));

        self::assertCount(1, $this->browser->getCrawler()->filter('[data-claim-stay]'), 'and a way out that changes nothing');

        // The organiser decides first - by the link nobody does
        self::db()->executeStatement("UPDATE competition SET participant_claims = 'approval' WHERE id = ?", [Cup::COMPETITION_RESULTS_CUP]);

        foreach ([self::CHANGE_NAME, self::COMPETITOR_PAGE] as $page) {
            self::assertSame('Once the organiser confirms, you give back your round still ahead: Group B.' . self::AGAIN, $this->said($page), $page);
        }

        self::assertSame(self::GIVES_BACK . self::AGAIN, $this->said(self::CLAIM_LINK));
    }

    /** "Is this you?" asks only whoever is not going: here they wait for their round */
    public function testTheCardOnTheEventPageSaysIt(): void
    {
        $this->onlyWaitsForGroupB();

        self::assertSame(self::GIVES_BACK . self::AGAIN_IF_FREE, $this->said(self::EVENT_PAGE));

        $this->browser->submit($this->form($this->browser->request('GET', self::EVENT_PAGE))->form(['told_rounds' => Cup::ROUND_PAIRS]));
        self::assertStringContainsString(self::CHANGED, $this->browser->followRedirect()->text());
        self::assertNull($this->playerOf(Cup::PARTICIPANT_BEN));

        self::db()->executeStatement("UPDATE competition SET participant_claims = 'approval' WHERE id = ?", [Cup::COMPETITION_RESULTS_CUP]);
        self::assertSame('Once the organiser confirms, you give back your round still ahead: Group B.' . self::AGAIN_IF_FREE, $this->said(self::EVENT_PAGE));
    }

    public function testTheSecondHalfIsSaidOnlyWhereItIsTrue(): void
    {
        self::roundsAreChosen();

        self::assertCount(1, $this->form($this->browser->request('GET', self::CLAIM_LINK))->filter('.notice.is-info'));

        // Full, and theirs goes to somebody else
        self::db()->update('competition_round', ['registration_capacity' => 1], ['id' => Cup::ROUND_GROUP_B]);
        self::assertSame(self::GIVES_BACK . self::AGAIN_IF_FREE, $this->said(self::CLAIM_LINK));

        // The organiser puts people into rounds, or the registration is over
        self::db()->executeStatement('UPDATE competition SET registration_by_round = false WHERE id = ?', [Cup::COMPETITION_RESULTS_CUP]);
        self::assertSame(self::GIVES_BACK . self::ONLY_THE_ORGANISER, $this->said(self::CLAIM_LINK));
        self::db()->executeStatement('UPDATE competition SET registration_by_round = true, registration_closes_at = ? WHERE id = ?', [TestClock::now()->modify('-1 hour')->format('Y-m-d H:i:s'), Cup::COMPETITION_RESULTS_CUP]);
        self::assertSame(self::GIVES_BACK . self::ONLY_THE_ORGANISER, $this->said(self::CLAIM_LINK));
        self::assertCount(1, $this->form($this->browser->request('GET', self::CLAIM_LINK))->filter('.notice.is-waiting'), 'orange: it may be gone for good');

        // Not open yet: they cannot choose now, and will
        self::db()->executeStatement('UPDATE competition SET registration_opens_at = ?, registration_closes_at = NULL WHERE id = ?', [TestClock::now()->modify('+1 hour')->format('Y-m-d H:i:s'), Cup::COMPETITION_RESULTS_CUP]);
        self::assertSame(self::GIVES_BACK, $this->said(self::CLAIM_LINK));
    }

    /** Rounds chosen or left meanwhile, in another window: nothing happens, and the page says what is given back by now */
    public function testOtherRoundsByNowAreSaidAgainFirst(): void
    {
        self::roundsAreChosen();

        foreach ([self::CHANGE_NAME, self::COMPETITOR_PAGE, self::CLAIM_LINK] as $url) {
            $form = $this->form($this->browser->request('GET', $url))->form(['told_rounds' => Cup::ROUND_PAIRS]);
            $this->browser->submit($form);
            self::assertResponseStatusCodeSame(303, $url);
            $back = $this->browser->followRedirect();
            self::assertStringContainsString(self::CHANGED, $back->text(), $url);
            self::assertStringContainsString(self::GIVES_BACK, $this->form($back)->text(), $url);
            self::assertNull($this->playerOf(Cup::PARTICIPANT_BEN), $url);
        }

        $this->browser->submit($this->form($this->browser->request('GET', self::CHANGE_NAME))->form());
        self::assertSame(PlayerFixture::PLAYER_WITH_FAVORITES, $this->playerOf(Cup::PARTICIPANT_BEN));
        // The place in the round that runs went along
        self::assertSame(Cup::PARTICIPANT_BEN, self::db()->fetchOne('SELECT participant_id FROM competition_participant_round WHERE id = ?', [self::OWN_ENTRY]));
        self::assertSame(0, self::db()->fetchOne('SELECT COUNT(*) FROM competition_participant_round place INNER JOIN competition_participant person ON person.id = place.participant_id WHERE place.round_id = ? AND person.id IN (?, ?) AND person.deleted_at IS NULL', [Cup::ROUND_GROUP_B, self::OWN_ROW, Cup::PARTICIPANT_BEN]));
    }

    public function testNobodyWithoutRoundsReadsAnything(): void
    {
        self::db()->delete('competition_participant_round', ['id' => self::OWN_ENTRY]);

        foreach ([self::CHANGE_NAME, self::COMPETITOR_PAGE, self::CLAIM_LINK] as $url) {
            $page = $this->browser->request('GET', $url);
            self::assertCount(0, $page->filter('[data-rounds-given-back]'), $url);
            self::assertSame('', $this->form($page)->filter('input[name="told_rounds"]')->attr('value'), $url);
        }
    }

    private function onlyWaitsForGroupB(): void
    {
        self::roundsAreChosen();
        self::db()->delete('competition_participant_round', ['participant_id' => self::OWN_ROW]);
        self::db()->delete('competition_round_registration', ['participant_id' => self::OWN_ROW, 'round_id' => Cup::ROUND_FINAL]);
        self::db()->update('competition_round_registration', ['waiting_since' => TestClock::now()->modify('-1 day')->format('Y-m-d H:i:s')], ['participant_id' => self::OWN_ROW]);
        self::db()->update('competition_participant', ['registration_status' => 'waitlisted'], ['id' => self::OWN_ROW]);
    }

    /** @phpstan-impure */
    private function said(string $url): string
    {
        $page = $this->browser->request('GET', $url);
        self::assertResponseIsSuccessful($url);

        return $this->form($page)->filter('[data-rounds-given-back]')->text();
    }

    /** The form that takes over the name */
    private function form(Crawler $page): Crawler
    {
        $form = $page->filter('form:has(input[name="told_rounds"])');
        self::assertCount(1, $form, $this->browser->getRequest()->getPathInfo());

        return $form;
    }
}
