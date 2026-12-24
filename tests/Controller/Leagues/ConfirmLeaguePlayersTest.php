<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Controller\Leagues;

use DateTimeImmutable;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Query\GetParticipantsToConfirm;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PuzzleFixture;
use SpeedPuzzling\Web\Tests\Services\Leagues\PuzzlePlan\PuzzlePlanSeason;
use SpeedPuzzling\Web\Tests\TestClock;
use SpeedPuzzling\Web\Tests\TestingLogin;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\DomCrawler\Crawler;

/**
 * Players who only picked their own names, confirmed by the league's organiser (docs/features/leagues/puzzle-plan.md
 * "Confirming a picked name"): the list under "Who sees the plan", the same on the teams page, and whom it never touches.
 * Two evenings, Amber Owls and Birch Street on Mondays, Cedar Hill on Tuesdays; the first Monday began an hour ago.
 */
final class ConfirmLeaguePlayersTest extends WebTestCase
{
    private const string ORGANISER = PlayerFixture::PLAYER_WITH_STRIPE;
    private const string PLAYER = PlayerFixture::PLAYER_REGULAR;
    private const string OTHER = PlayerFixture::PLAYER_WITH_FAVORITES;
    private const string PUZZLE = PuzzleFixture::PUZZLE_1000_01;
    private const string LINKED_AT = '2026-10-02 08:00:00';

    private KernelBrowser $browser;
    private Connection $database;
    private PuzzlePlanSeason $season;

    protected function setUp(): void
    {
        $this->browser = self::createClient();
        $this->browser->disableReboot();
        $this->database = self::getContainer()->get(Connection::class);
        $this->season = PuzzlePlanSeason::create(self::getContainer()->get(EntityManagerInterface::class), self::ORGANISER, new DateTimeImmutable('2026-10-14 11:00:00'), 2, [
            'Monday' => ['teams' => ['Amber Owls', 'Birch Street']],
            'Tuesday' => ['teams' => ['Cedar Hill'], 'day' => 1],
        ], [PuzzleFixture::PUZZLE_500_01, PuzzleFixture::PUZZLE_500_02]);
        $this->database->executeStatement("UPDATE league SET plan_visibility = 'night_start' WHERE id = :league", ['league' => $this->season->leagueId]);
        $this->database->executeStatement('INSERT INTO league_puzzle_set_item (id, league_id, puzzle_id, copies, position) VALUES (gen_uuid_v7(), :league, :puzzle, 3, 1)', ['league' => $this->season->leagueId, 'puzzle' => self::PUZZLE]);
        $this->database->executeStatement('INSERT INTO league_planned_puzzle (id, league_id, entrant_id, round_id, puzzle_id, by_hand) VALUES (gen_uuid_v7(), :league, :team, :night, :puzzle, false)', [
            'league' => $this->season->leagueId,
            'team' => $this->season->teams['Amber Owls'],
            'night' => $this->season->rounds['Monday'][1],
            'puzzle' => self::PUZZLE,
        ]);
    }

    public function testConfirmingMakesTheLinkTheOrganisersAndTheTeamSeesItsPuzzle(): void
    {
        $this->pick('Amber Owls Two', self::PLAYER);
        $notifications = $this->database->fetchOne('SELECT COUNT(*) FROM notification');
        self::assertFalse($this->seesThePuzzle(self::PLAYER));

        $page = $this->plan();
        self::assertStringContainsString('No team sees a puzzle right now.', $this->row($page));
        self::assertStringContainsString('Why: 1 has a player for you to confirm, 2 have nobody linked to a MySpeedPuzzling account yet. Link them in Teams', $this->row($page));
        $list = $page->filter('[data-league-names-to-confirm]');
        self::assertStringContainsString('1 team has a player who picked their own name.', $list->filter('summary')->text());
        $person = $list->filter('[data-league-name-to-confirm]')->text();

        foreach (['Amber Owls', 'On the list: Amber Owls Two', PlayerFixture::PLAYER_REGULAR_NAME, '#PLAYER1', 'picked their own name', 'Monday'] as $fact) {
            self::assertStringContainsString($fact, $person);
        }

        self::assertCount(0, $page->filter('[data-league-confirm-all]'), 'one person has the button of the row');
        $page = $this->press($page, '[data-league-confirm-player]');
        self::assertStringContainsString('1 player confirmed.', $page->filter('[data-flash="success"]')->text());
        self::assertStringContainsString('Right now 1 of 3 teams sees its puzzle.', $this->row($page));
        self::assertStringContainsString('The others: 2 have nobody linked to a MySpeedPuzzling account yet.', $this->row($page));
        self::assertCount(0, $page->filter('[data-league-names-to-confirm]'));
        self::assertSame('names-to-confirm', $page->filter('[data-organizer-landing-target-value]')->attr('data-organizer-landing-target-value'));
        self::assertCount(1, $page->filter('#names-to-confirm #plan-visibility'), 'nobody left: it lands at what the teams see now');

        self::assertSame(['player' => self::PLAYER, 'via' => 'organiser', 'at' => self::LINKED_AT], $this->link('Amber Owls Two'));
        self::assertSame([['action' => 'confirmed', 'player_id' => self::PLAYER, 'method' => 'organiser', 'by_player_id' => self::ORGANISER]], $this->log('Amber Owls Two'));
        self::assertSame($notifications, $this->database->fetchOne('SELECT COUNT(*) FROM notification'), 'nothing changed for the player');
        self::assertTrue($this->seesThePuzzle(self::PLAYER));
    }

    public function testNobodyIsListedWhileOnlyTheOrganisersSeeThePlan(): void
    {
        $this->pick('Amber Owls Two', self::PLAYER);
        self::assertCount(1, $this->plan()->filter('[data-league-names-to-confirm]'));
        $this->database->executeStatement("UPDATE league SET plan_visibility = 'organisers' WHERE id = :league", ['league' => $this->season->leagueId]);
        $page = $this->plan();
        self::assertCount(0, $page->filter('[data-league-names-to-confirm]'));
        self::assertStringNotContainsString('Why:', $this->row($page));
    }

    public function testALinkThatChangedMeanwhileIsLeftAlone(): void
    {
        $this->pick('Amber Owls Two', self::PLAYER);
        $this->pick('Birch Street One', self::PLAYER);

        foreach (['[data-league-confirm-player]', '[data-league-not-this-person]'] as $button) {
            foreach ([self::OTHER, null] as $now) {
                $this->pick('Amber Owls Two', self::PLAYER);
                $page = $this->plan();
                $this->pick('Amber Owls Two', $now);
                $page = $this->press($page, '[data-league-name-to-confirm="' . $this->participant('Amber Owls Two') . '"] ' . $button);
                self::assertCount(0, $page->filter('[data-flash="success"]'));
                self::assertStringContainsString('A link changed in the meantime', $page->filter('[data-flash="warning"]')->text());
                self::assertSame('', $page->filter('[data-organizer-landing-target-value]')->attr('data-organizer-landing-target-value'), 'the warning stands at the top of the page');
                self::assertSame(['player' => $now, 'via' => $now !== null ? 'claim' : null, 'at' => self::LINKED_AT], $this->link('Amber Owls Two'));
            }
        }

        self::assertSame([], $this->log('Amber Owls Two'));
    }

    public function testNotThisPersonUnlinksAndKeepsThemFromPickingItAgain(): void
    {
        $this->pick('Amber Owls Two', self::PLAYER);
        $page = $this->press($this->plan(), '[data-league-not-this-person]');
        self::assertStringContainsString('the account no longer belongs to that name', $page->filter('[data-flash="success"]')->text());
        self::assertStringContainsString('3 have nobody linked to a MySpeedPuzzling account yet.', $this->row($page));
        self::assertNull($this->link('Amber Owls Two')['player']);
        self::assertSame(['not_this_person'], array_column($this->log('Amber Owls Two'), 'action'));
    }

    public function testConfirmAllLeavesOutWhomTheOrganiserCannotJudgeFromTheList(): void
    {
        $this->pick('Amber Owls One', self::PLAYER);
        // From before it was recorded how
        $this->pick('Birch Street One', self::OTHER, null);
        // A profile this organiser may not see
        $this->pick('Birch Street Two', PlayerFixture::PLAYER_PRIVATE);
        // Another player asked for the same name
        $this->pick('Cedar Hill One', PlayerFixture::PLAYER_ADMIN);
        $this->database->executeStatement(
            "INSERT INTO participant_link_request (id, competition_id, participant_id, player_id, status, kind, player_name, player_code, releases_own_registration, created_at)
             VALUES (:id, :competition, :participant, :player, 'pending', 'claim', 'Somebody', 'somebody', false, " . TestClock::SQL_NOW . ')',
            ['id' => Uuid::uuid7()->toString(), 'competition' => $this->season->events['Tuesday'], 'participant' => $this->participant('Cedar Hill One'), 'player' => self::OTHER],
        );

        $page = $this->plan();
        self::assertStringContainsString('3 teams have a player who picked their own name.', $page->filter('[data-league-names-to-confirm] summary')->text());
        $row = fn (string $name): string => $page->filter('[data-league-name-to-confirm="' . $this->participant($name) . '"]')->outerHtml();
        self::assertStringContainsString('linked earlier, not known by whom', $row('Birch Street One'));
        self::assertStringContainsString('another player asked for this name too', $row('Cedar Hill One'));
        self::assertStringContainsString('You cannot see whose profile this is. Ask Birch Street Two before you confirm.', $row('Birch Street Two'));
        self::assertStringContainsString('Unlink the account from “Birch Street Two”?', $row('Birch Street Two'));
        $content = (string) $this->browser->getResponse()->getContent();
        self::assertStringContainsString(self::PLAYER, $content, 'No canary: the others are linked to their profiles.');

        foreach ([PlayerFixture::PLAYER_PRIVATE, 'Jane Smith', 'player2', 'PLAYER2'] as $hers) {
            self::assertStringNotContainsString($hers, $content);
        }

        self::assertSame('Confirm all 2', $page->filter('[data-league-confirm-all]')->text());
        $page = $this->press($page, '[data-league-confirm-all]');
        self::assertStringContainsString('2 players confirmed.', $page->filter('[data-flash="success"]')->text());
        self::assertSame('names-to-confirm', $page->filter('[data-organizer-landing-target-value]')->attr('data-organizer-landing-target-value'));
        self::assertSame(['organiser', 'organiser', 'claim', 'claim'], array_map(fn (string $name): mixed => $this->link($name)['via'], ['Amber Owls One', 'Birch Street One', 'Birch Street Two', 'Cedar Hill One']));
        self::assertSame(['Cedar Hill'], $page->filter('[data-league-name-to-confirm] strong')->extract(['_text']), 'Birch Street has a confirmed player now');

        // One by one it goes
        $this->press($page, '[data-league-confirm-player]');
        self::assertSame('organiser', $this->link('Cedar Hill One')['via']);
        self::assertSame('pending', $this->database->fetchOne('SELECT status FROM participant_link_request WHERE participant_id = :participant', ['participant' => $this->participant('Cedar Hill One')]), 'the other player\'s request stays with the organiser');
    }

    /**
     * Whose profile it is cannot be told from the page, so it says so and asks before it confirms - in the same words for a
     * private and a blocked player: it must not tell the organiser which of the two it is, nor anybody else.
     */
    public function testAPrivateAndABlockedPlayerReadTheSameAndAreAskedAboutFirst(): void
    {
        $this->database->insert('user_block', ['id' => Uuid::uuid7()->toString(), 'blocker_id' => self::ORGANISER, 'blocked_id' => self::OTHER, 'blocked_at' => self::LINKED_AT, 'source' => 'self']);
        $participant = $this->participant('Amber Owls Two');
        $pages = ['puzzle-plan' => '[data-league-name-to-confirm="' . $participant . '"]', 'teams' => '[data-league-link="' . $participant . '"]'];
        TestingLogin::asPlayer($this->browser, self::ORGANISER);

        foreach ($pages as $page => $selector) {
            $read = [];

            foreach (['private' => PlayerFixture::PLAYER_PRIVATE, 'blocked' => self::OTHER, 'seen' => self::PLAYER] as $who => $playerId) {
                $this->pick('Amber Owls Two', $playerId);
                $row = $this->browser->request('GET', '/en/manage-league/' . $this->season->leagueId . '/' . $page)->filter($selector);
                self::assertCount(1, $row, $page . ': ' . $who);
                $read[$who] = $row;
            }

            // The tokens and the key of the link differ on every row
            $html = static fn (Crawler $row): string => (string) preg_replace('/(name="(?:_token|people\[\])" value=")[^"]*/', '$1', $row->outerHtml());
            self::assertSame($html($read['private']), $html($read['blocked']), $page);
            self::assertStringContainsString('You cannot see whose profile this is. Ask Amber Owls Two before you confirm.', $read['private']->text(), $page);
            $question = static fn (Crawler $row): null|string => $row->filter('form:has([data-league-confirm-player])')->attr('data-mng-confirm');
            self::assertSame('Did Amber Owls Two tell you that this is their account?', $question($read['private']), $page);

            foreach (['private', 'block', 'Linked to'] as $word) {
                self::assertStringNotContainsStringIgnoringCase($word, $html($read['blocked']), $page);
            }

            self::assertNull($question($read['seen']), $page . ': an account the organiser can look at is confirmed at once');
            self::assertStringNotContainsString('You cannot see', $read['seen']->outerHtml(), $page);
        }
    }

    public function testAPersonOfAnotherOrganisersEventIsOnlyCounted(): void
    {
        $this->pick('Amber Owls Two', self::PLAYER);
        $this->pick('Cedar Hill One', self::OTHER);
        $this->database->executeStatement('UPDATE competition SET series_id = NULL, added_by_player_id = :other WHERE id = :event', ['other' => PlayerFixture::PLAYER_ADMIN, 'event' => $this->season->events['Tuesday']]);
        $own = $this->formValue('Amber Owls Two');
        $foreign = $this->formValue('Cedar Hill One');

        $page = $this->plan();
        $list = $page->filter('[data-league-names-to-confirm]');
        self::assertStringContainsString('2 teams have a player who picked their own name.', $list->text());
        self::assertStringContainsString('1 is of another organiser\'s event', $list->text());
        self::assertCount(1, $list->filter('[data-league-name-to-confirm]'));

        foreach (['Cedar Hill One', $this->participant('Cedar Hill One'), self::OTHER, 'Michael Johnson'] as $theirs) {
            self::assertStringNotContainsString($theirs, $list->outerHtml());
        }

        // Asked for all the same: nobody is confirmed, the organiser's own person neither
        $token = (string) $list->filter('input[name="_token"]')->attr('value');

        foreach (['confirm', 'not_this_person'] as $answer) {
            $this->browser->request('POST', $this->confirmUrl(), ['_token' => $token, 'answer' => $answer, 'people' => [$own, $foreign]]);
            self::assertResponseStatusCodeSame(403);
        }

        $this->browser->request('POST', $this->confirmUrl(), ['people' => [$own]]);
        self::assertResponseStatusCodeSame(403, 'no token');

        // The event's own organiser, who does not manage the league
        $this->database->insert('competition_maintainer', ['competition_id' => $this->season->events['Monday'], 'player_id' => self::OTHER]);
        TestingLogin::asPlayer($this->browser, self::OTHER);
        $this->browser->request('POST', $this->confirmUrl(), ['_token' => $token, 'people' => [$own]]);
        self::assertResponseStatusCodeSame(403);
        self::assertSame(['claim', 'claim'], [$this->link('Amber Owls Two')['via'], $this->link('Cedar Hill One')['via']]);

        // Nobody of one's own: a line, nothing to open
        $this->pick('Amber Owls Two', null);
        $list = $this->plan()->filter('[data-league-names-to-confirm]');
        self::assertCount(0, $list->filter('summary, form'));
        self::assertStringContainsString('1 is of another organiser\'s event', $list->text());
    }

    public function testTheTeamsPageConfirmsToo(): void
    {
        $this->pick('Amber Owls Two', self::PLAYER);
        $this->pick('Birch Street One', self::OTHER, 'organiser');
        TestingLogin::asPlayer($this->browser, self::ORGANISER);
        $page = $this->browser->request('GET', '/en/manage-league/' . $this->season->leagueId . '/teams');
        self::assertCount(1, $page->filter('[data-league-confirm-player]'));
        $link = $page->filter('[data-league-link="' . $this->participant('Amber Owls Two') . '"]');
        self::assertStringContainsString('picked their own name', $link->text());
        self::assertStringContainsString(PlayerFixture::PLAYER_REGULAR_NAME . ' #PLAYER1', $link->text());
        self::assertStringNotContainsString('picked their own name', $page->filter('[data-league-link="' . $this->participant('Birch Street One') . '"]')->text());

        $this->browser->submit($link->filter('[data-league-confirm-player]')->form());
        self::assertResponseRedirects('/en/manage-league/' . $this->season->leagueId . '/teams', 303);
        $page = $this->browser->followRedirect();
        self::assertSame('team-' . $this->season->teams['Amber Owls'], $page->filter('[data-organizer-landing-target-value]')->attr('data-organizer-landing-target-value'));
        self::assertCount(0, $page->filter('[data-league-confirm-player]'));
        self::assertSame('organiser', $this->link('Amber Owls Two')['via']);
    }

    public function testANamePickedAtTheOnlineVenueDoorIsAPickedNameToo(): void
    {
        // "Is this you?" at the online venue (venue_match): their profile name picked it, like a claim
        $this->pick('Amber Owls One', self::PLAYER, 'venue_match');
        $this->pick('Birch Street One', self::OTHER, null);
        $picked = $this->participant('Amber Owls One');
        $earlier = $this->participant('Birch Street One');

        $people = self::getContainer()->get(GetParticipantsToConfirm::class)->byIds([$picked, $earlier]);
        self::assertTrue($people[$picked]->picked);
        self::assertFalse($people[$earlier]->picked);
    }

    private function pick(string $name, null|string $playerId, null|string $via = 'claim'): void
    {
        self::assertSame(1, $this->database->executeStatement(
            'UPDATE competition_participant SET player_id = :player, connected_via = :via, connected_at = :at WHERE id = :participant',
            ['player' => $playerId, 'via' => $playerId !== null ? $via : null, 'at' => self::LINKED_AT, 'participant' => $this->participant($name)],
        ));
    }

    private function participant(string $name): string
    {
        $id = $this->database->fetchOne('SELECT id FROM competition_participant WHERE name = :name', ['name' => $name]);
        self::assertIsString($id);

        return $id;
    }

    private function formValue(string $name): string
    {
        $id = $this->participant($name);

        return self::getContainer()->get(GetParticipantsToConfirm::class)->byIds([$id])[$id]->formValue();
    }

    /**
     * @return array<string, mixed>
     */
    private function link(string $name): array
    {
        $link = $this->database->fetchAssociative('SELECT player_id AS player, connected_via AS via, connected_at AS at FROM competition_participant WHERE id = :id', ['id' => $this->participant($name)]);
        self::assertIsArray($link);

        return $link;
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function log(string $name): array
    {
        return $this->database->fetchAllAssociative('SELECT action, player_id, method, by_player_id FROM participant_link_log WHERE participant_id = :id ORDER BY at, id', ['id' => $this->participant($name)]);
    }

    private function plan(): Crawler
    {
        TestingLogin::asPlayer($this->browser, self::ORGANISER);
        $page = $this->browser->request('GET', '/en/manage-league/' . $this->season->leagueId . '/puzzle-plan');
        self::assertResponseIsSuccessful();

        return $page;
    }

    private function press(Crawler $page, string $button): Crawler
    {
        $this->browser->submit($page->filter($button)->form());
        self::assertResponseRedirects('/en/manage-league/' . $this->season->leagueId . '/puzzle-plan', 303);

        return $this->browser->followRedirect();
    }

    private function row(Crawler $page): string
    {
        return $page->filter('#plan-visibility .mng-row-main')->text();
    }

    private function confirmUrl(): string
    {
        return '/en/manage-league/' . $this->season->leagueId . '/teams/confirm-players';
    }

    private function seesThePuzzle(string $playerId): bool
    {
        TestingLogin::asPlayer($this->browser, $playerId);

        return $this->browser->request('GET', '/en/leagues/lantern-street-puzzle-league')->filter('[data-league-your-puzzle]')->count() === 1;
    }
}
