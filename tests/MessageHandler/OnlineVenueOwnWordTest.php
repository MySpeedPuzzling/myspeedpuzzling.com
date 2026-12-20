<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\MessageHandler;

use DateTimeImmutable;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Repository\CompetitionParticipantRoundRepository;
use SpeedPuzzling\Web\Results\VenueTeamPlan;
use SpeedPuzzling\Web\Results\VenueTogetherQuestion;
use SpeedPuzzling\Web\Services\OnlineVenue\VenueTeamWriter;
use SpeedPuzzling\Web\Tests\DataFixtures\OnlineRoundsFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\OnlineVenue\ChecksInAtTheVenue;
use SpeedPuzzling\Web\Tests\OnlineVenue\OnlineVenueScene;
use SpeedPuzzling\Web\Value\OnlineJoinMember;
use SpeedPuzzling\Web\Value\VenueAnswerRefusal;
use SpeedPuzzling\Web\Value\VenueCheckInRefusal;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * What somebody says about themselves at check-in stands above what a partner's form said about them (docs/features/
 * online-competitions/venue-parts.md §9): the rounds they get, how their name is written, and whom they play with - a
 * question to a host where a guest's form was first, never dropped; only the organiser's own word stays as it is.
 */
final class OnlineVenueOwnWordTest extends KernelTestCase
{
    use ChecksInAtTheVenue;

    private const string ARTHUR = OnlineRoundsFixture::PARTICIPANT_ANONYMOUS;
    private const string OLIVIA = OnlineRoundsFixture::PARTICIPANT_CONNECTED;
    private const string NORA = OnlineRoundsFixture::PARTICIPANT_WITHOUT_TOKEN;

    /**
     * Two new people, each checks in: who pressed first does not decide who plays the individual round, nor how the other
     * one's name is written
     */
    public function testWhoChecksInFirstDoesNotDecideTheRoundsOfTheOther(): void
    {
        $pairs = $this->pairRound();

        self::assertTrue($this->checkIn('Bo Lin', [$pairs => ['ada POE']])->isIn());
        $ada = $this->idOf('ada POE');
        self::assertSame([$pairs], $this->roundsOf($ada), 'Not here yet: only what she was named for');
        $this->resetHub();

        $outcome = $this->checkIn('Ada Poe', [$pairs => ['Bo Lin']]);

        self::assertSame($ada, $outcome->participantId);
        self::assertSame($this->roundsOf($this->idOf('Bo Lin')), $this->roundsOf($ada));
        self::assertSame([OnlineVenueScene::SOLO, $pairs], $this->roundsOf($ada));
        self::assertSame('Ada Poe', $this->participant($ada)['name'], 'Her own spelling');
        self::assertContains('online.people', $this->signals());

        // Somebody of the organiser's list keeps the organiser's rounds and spelling
        $ivo = OnlineVenueScene::addParticipant($this->database, 'Ivo Quarry');
        $this->database->executeStatement('DELETE FROM competition_participant_round WHERE participant_id = :id', ['id' => $ivo]);
        $this->checkIn('Nils Cobbler', [$pairs => ['Ivo Quarry']]);
        $this->checkIn('IVO quarry');
        self::assertSame([[$pairs], 'Ivo Quarry'], [$this->roundsOf($ivo), $this->participant($ivo)['name']]);

        // The join link is off since: nobody new gets into a round by it
        $this->checkIn('Karl Lantern', [$pairs => ['Wren Newcomer']]);
        $this->database->executeStatement('UPDATE online_round SET join_open = false WHERE round_id = :id', ['id' => OnlineVenueScene::SOLO]);
        self::getContainer()->get(EntityManagerInterface::class)->clear();
        self::assertTrue($this->checkIn('Wren Newcomer')->isIn());
        self::assertSame([$pairs], $this->roundsOf($this->idOf('Wren Newcomer')));
    }

    /**
     * The same for an account a host lets in as the person a form made
     */
    public function testAHostsYesAsThePersonAFormMadeGivesTheSameRounds(): void
    {
        $pairs = $this->pairRound();
        $this->checkIn('Vito Stranger', [$pairs => ['Michael Johnson']]);
        $michael = $this->idOf('Michael Johnson');
        $waiting = $this->send([], playerId: PlayerFixture::PLAYER_WITH_FAVORITES);
        self::assertFalse($waiting->isIn());

        $this->answer($waiting->checkInId, $michael);

        self::assertSame([OnlineVenueScene::SOLO, $pairs], $this->roundsOf($michael));
        self::assertSame(['Michael Johnson', 'Vito Stranger'], $this->namesOf($this->teamOf($michael, $pairs)), 'She said nothing about the pair: it stays');
    }

    /**
     * Hilda named Gus, Gus names Jana: a question, the pair stays until a host's yes - which takes him out of it
     */
    public function testTheirOwnWordAboutAPairAGuestsFormMadeIsAQuestionAndAYesMovesThem(): void
    {
        $pairs = $this->pairRound();
        $gus = OnlineVenueScene::addParticipant($this->database, 'Gus Meadow');
        $jana = OnlineVenueScene::addParticipant($this->database, 'Jana Orchard');
        $hildas = $this->checkIn('Hilda Brook', [$pairs => ['Gus Meadow']]);
        $pair = $this->teamOf($gus, $pairs);

        $his = $this->checkIn('Gus Meadow', [$pairs => ['Jana Orchard']]);

        self::assertTrue($his->isIn());
        self::assertSame([$pairs], $this->toConfirm($his->checkInId));
        self::assertSame(['Gus Meadow', 'Hilda Brook'], $this->namesOf($pair), 'Nothing changes by a name');
        self::assertSame([], $this->cameWith($his->checkInId));

        // His phone waits in the lobby as the pair's: nothing is recorded yet
        $this->onlineEntry($gus, $pairs);
        $this->makeCaptain($gus, $pair);

        // Jana has not come, so she is clear - and names him back: still nobody is moved by names alone
        $hers = $this->checkIn('Jana Orchard', [$pairs => ['Gus Meadow']]);
        self::assertSame([$pairs], $this->toConfirm($hers->checkInId));
        self::assertSame(['Gus Meadow', 'Hilda Brook'], $this->namesOf($pair));
        $this->resetHub();

        $answer = $this->confirm($his->checkInId, [$pairs => [$jana]]);

        self::assertSame([['round' => 'Pairs', 'names' => ['Jana Orchard']]], $answer->partners);
        self::assertSame([['round' => 'Pairs', 'names' => ['Hilda Brook']]], $answer->leftAlone);
        self::assertSame(['Gus Meadow', 'Jana Orchard'], $this->namesOf($this->teamOf($gus, $pairs)));
        self::assertSame($gus, $this->captainOf($this->teamOf($gus, $pairs)));
        // Hilda is still in the round, with nobody - and her page is told
        self::assertSame(1, $this->number('SELECT COUNT(*) FROM competition_participant_round WHERE participant_id = :id AND round_id = :round AND team_id IS NULL', ['id' => $hildas->participantId, 'round' => $pairs]));
        self::assertSame(0, $this->number('SELECT COUNT(*) FROM competition_team WHERE id = :id', ['id' => $pair]));
        self::assertContains($hildas->onlineToken, $answer->changedTokens);
        self::assertContains('online.people', $this->signals());
        self::assertContains('online.board', $this->signals());

        // Hilda's check-in is taken back: his new pair has nothing to do with it
        $this->takeBack((string) $hildas->participantId);
        self::assertSame(['Gus Meadow', 'Jana Orchard'], $this->namesOf($this->teamOf($gus, $pairs)));
    }

    /**
     * "No" leaves him where he is; naming exactly whom he plays with asks nobody; and a change of his own mind is a question too
     */
    public function testANoKeepsThePairAndTheSameNameAsksNobody(): void
    {
        $pairs = $this->pairRound();
        $gus = OnlineVenueScene::addParticipant($this->database, 'Gus Meadow');
        $this->checkIn('Hilda Brook', [$pairs => ['Gus Meadow']]);
        $pair = $this->teamOf($gus, $pairs);
        $his = $this->checkIn('Gus Meadow', [$pairs => ['Wren Newcomer']]);

        $no = $this->confirm($his->checkInId, accept: false);

        self::assertSame([[], []], [$no->partners, $no->leftAlone]);
        self::assertSame([], $this->toConfirm($his->checkInId));
        self::assertSame(['Gus Meadow', 'Hilda Brook'], $this->namesOf($pair));
        self::assertSame(0, $this->people('Wren Newcomer'));

        $nora = $this->send(self::teams([$pairs => ['Nora Notoken']], null), playerId: $this->playerOf(self::OLIVIA));
        self::assertSame([], $this->toConfirm($nora->checkInId));
        $same = $this->send(self::teams([$pairs => ['notoken NORA']], null), playerId: $this->playerOf(self::OLIVIA));
        self::assertSame([], $this->toConfirm($same->checkInId));
        $another = $this->send(self::teams([$pairs => ['Arthur Anonymous']], null), playerId: $this->playerOf(self::OLIVIA));
        self::assertSame([$pairs], $this->toConfirm($another->checkInId), 'She named Nora herself, and now somebody else');
        self::assertSame([self::OLIVIA, self::NORA], $this->membersOf($this->teamOf(self::OLIVIA, $pairs)));
    }

    /**
     * A host's yes made the pair: that is the organiser's word. So is a full pair of the list
     */
    public function testAPairAHostMadeStaysLikeOneOfTheList(): void
    {
        $pairs = $this->pairRound();
        $gus = OnlineVenueScene::addParticipant($this->database, 'Gus Meadow');
        $this->confirm($this->checkIn('Hilda Brook', [$pairs => ['Gus']])->checkInId, [$pairs => [$gus]]);
        $listed = (string) OnlineVenueScene::enter($this->database, $pairs, [self::ARTHUR, self::NORA], together: true);

        $his = $this->checkIn('Gus Meadow', [$pairs => ['Jana Orchard']]);
        $arthurs = $this->checkIn('Arthur Anonymous', [$pairs => ['Jana Orchard']]);

        self::assertSame([[], []], [$this->toConfirm($his->checkInId), $this->toConfirm($arthurs->checkInId)]);
        self::assertSame(['Gus Meadow', 'Hilda Brook'], $this->namesOf($this->teamOf($gus, $pairs)));
        self::assertSame([self::ARTHUR, self::NORA], $this->membersOf($listed));
    }

    /**
     * A yes moves nobody out of a round that began, a pair whose phone took part, one with a recording or a result
     */
    #[DataProvider('whatKeepsAPairTogether')]
    public function testAYesMovesNobodyOutOfAPairThatPlayedAnything(string $what): void
    {
        $pairs = $this->pairRound();
        $gus = OnlineVenueScene::addParticipant($this->database, 'Gus Meadow');
        $jana = OnlineVenueScene::addParticipant($this->database, 'Jana Orchard');
        $hilda = (string) $this->checkIn('Hilda Brook', [$pairs => ['Gus Meadow']])->participantId;
        $pair = $this->teamOf($gus, $pairs);
        $his = $this->checkIn('Gus Meadow', [$pairs => ['Jana Orchard']]);

        match ($what) {
            'the round began' => OnlineVenueScene::start($this->database, $pairs),
            'a phone saw a start' => $this->sawAStart(OnlineVenueScene::plays($this->database, $hilda, $pairs, $pair)),
            'solved in advance' => $this->solvedInAdvance($hilda, $pair),
            'his own phone did' => $this->sawAStart(OnlineVenueScene::plays($this->database, $gus, $pairs)),
            default => $this->database->executeStatement('UPDATE competition_team SET result_seconds = 1800 WHERE id = :id', ['id' => $pair]),
        };
        self::getContainer()->get(EntityManagerInterface::class)->clear();
        $before = $this->snapshot();

        self::assertSame(VenueAnswerRefusal::PartnerInATeam, $this->confirmRefusal($his->checkInId, [$pairs => [$jana]]));
        self::assertSame($before, $this->snapshot());
        self::assertSame([$pairs], $this->toConfirm($his->checkInId));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function whatKeepsAPairTogether(): iterable
    {
        foreach (['the round began', 'a phone saw a start', 'his own phone did', 'solved in advance', 'a result'] as $what) {
            yield $what => [$what];
        }
    }

    /**
     * A team of four: he leaves it for another one, the rest of it stays together
     */
    public function testLeavingATeamLeavesTheOthersTogether(): void
    {
        $this->pairRound();
        $teams = OnlineVenueScene::addTeamRound($this->database, $this->messageBus, 'Teams', 4, 300);
        $gus = OnlineVenueScene::addParticipant($this->database, 'Gus Meadow');
        $hildas = $this->checkIn('Hilda Brook', [$teams => ['Gus Meadow', 'Wren Newcomer']]);
        $team = $this->teamOf($gus, $teams);

        // With one of them among his names it is the same team: the missing one is added to it
        $same = $this->checkIn('Wren Newcomer', [$teams => ['Hilda Brook', 'Nora Notoken']]);
        self::assertSame([$teams], $this->toConfirm($same->checkInId));
        $this->confirm($same->checkInId, [$teams => ['', self::NORA]]);
        self::assertSame(['Gus Meadow', 'Hilda Brook', 'Nora Notoken', 'Wren Newcomer'], $this->namesOf($team));

        $his = $this->checkIn('Gus Meadow', [$teams => ['Jana Orchard', 'Ivo Quarry']]);
        self::assertSame([$teams], $this->toConfirm($his->checkInId));
        $answer = $this->confirm($his->checkInId);

        self::assertSame([], $answer->leftAlone);
        self::assertSame(['Hilda Brook', 'Nora Notoken', 'Wren Newcomer'], $this->namesOf($team));
        self::assertSame(['Gus Meadow', 'Ivo Quarry', 'Jana Orchard'], $this->namesOf($this->teamOf($gus, $teams)));
        self::assertSame($hildas->participantId, $this->captainOf($team));
    }

    /**
     * A4: "Let in all" does what the card shows - out of a guest's pair; and where the organiser put them with somebody else,
     * the host reads why not
     */
    public function testLetInAllNeverKeepsAnotherPartnerInSilence(): void
    {
        $pairs = $this->pairRound();
        $gus = OnlineVenueScene::addParticipant($this->database, 'Gus Meadow');
        $rosa = OnlineVenueScene::addParticipant($this->database, 'Rosa Field');
        $this->checkIn('Nora Notoken', [$pairs => ['Gus Meadow']]);
        $door = $this->checkIn('Gus Meadov', [$pairs => ['Rosa Field']]);
        self::assertFalse($door->isIn());

        $answer = $this->answer($door->checkInId, $gus, [$pairs => [$rosa]]);

        self::assertSame([['round' => 'Pairs', 'names' => ['Rosa Field']]], $answer->partners);
        self::assertSame([['round' => 'Pairs', 'names' => ['Nora Notoken']]], $answer->leftAlone);
        self::assertSame(['Gus Meadow', 'Rosa Field'], $this->namesOf($this->teamOf($gus, $pairs)));

        // The organiser's pair: refused, nothing done - alone they may come in, and whom they play with is said
        $ben = OnlineVenueScene::addParticipant($this->database, 'Ben Harbor');
        OnlineVenueScene::enter($this->database, $pairs, [$ben, self::ARTHUR], together: true);
        $bens = $this->checkIn('Ben', [$pairs => ['Wren Newcomer']]);
        $before = $this->snapshot();
        self::assertSame(VenueAnswerRefusal::PartnerInATeam, $this->answerRefusal($bens->checkInId, $ben));
        self::assertSame($before, $this->snapshot());
        $this->answer($bens->checkInId, $ben, withoutPartners: true);
        self::assertSame([self::ARTHUR, $ben], $this->membersOf($this->teamOf($ben, $pairs)));

        // The same name as on the list: nothing to refuse
        $lena = OnlineVenueScene::addParticipant($this->database, 'Lena Whistle');
        $milo = OnlineVenueScene::addParticipant($this->database, 'Milo Tundra');
        OnlineVenueScene::enter($this->database, $pairs, [$lena, $milo], together: true);
        self::assertSame([['round' => 'Pairs', 'names' => ['Milo Tundra']]], $this->answer($this->checkIn('Lena', [$pairs => ['Milo Tundra']])->checkInId, $lena, [$pairs => [$milo]])->partners);
    }

    /**
     * An account at the door whose place a stranger's form made: what she says herself is what "Let in all" does
     */
    public function testAnAccountsOwnWordStandsAboveAStrangers(): void
    {
        $pairs = $this->pairRound();
        $this->checkIn('Vito Stranger', [$pairs => ['Michael Johnson']]);
        $michael = $this->idOf('Michael Johnson');
        $waiting = $this->send(self::teams([$pairs => ['Nora Notoken']], null), playerId: PlayerFixture::PLAYER_WITH_FAVORITES);
        self::assertFalse($waiting->isIn());

        $answer = $this->answer($waiting->checkInId, $michael);

        self::assertSame(['Michael Johnson', 'Nora Notoken'], $this->namesOf($this->teamOf($michael, $pairs)));
        self::assertSame([['round' => 'Pairs', 'names' => ['Vito Stranger']]], $answer->leftAlone);
    }

    /**
     * R1: the organiser put them in a pair of one - whom they name is a host's question, never dropped
     */
    public function testSomebodyAloneInAPairOfTheListAsksAHost(): void
    {
        $pairs = $this->pairRound();
        $rosa = OnlineVenueScene::addParticipant($this->database, 'Rosa Field');
        $alone = (string) OnlineVenueScene::enter($this->database, $pairs, [$rosa], together: true);

        $outcome = $this->checkIn('Rosa Field', [$pairs => ['Nora Notoken']]);

        self::assertSame([$pairs], $this->toConfirm($outcome->checkInId));
        self::assertSame([$rosa], $this->membersOf($alone));
        $this->confirm($outcome->checkInId, [$pairs => [self::NORA]]);
        self::assertEqualsCanonicalizing([$rosa, self::NORA], $this->membersOf($alone), 'The organiser\'s pair gets its second person');
    }

    /**
     * R2: a solve of their own recorded in advance - the pair they make would count as solved, for a partner who knows nothing
     */
    public function testWhoSolvedAheadMakesANewPairOnlyByAHost(): void
    {
        $pairs = $this->pairRound();
        OnlineVenueScene::enter($this->database, $pairs, [self::ARTHUR]);
        OnlineVenueScene::solvedInAdvance($this->database, self::ARTHUR, $pairs);

        $outcome = $this->checkIn('Arthur Anonymous', [$pairs => ['Nora Notoken']]);

        self::assertTrue($outcome->isIn());
        self::assertSame([$pairs], $this->toConfirm($outcome->checkInId));
        self::assertSame(0, $this->number('SELECT COUNT(*) FROM competition_team WHERE round_id = :round', ['round' => $pairs]));
        self::assertSame(0, $this->number('SELECT COUNT(*) FROM competition_participant_round WHERE participant_id = :id AND round_id = :round', ['id' => self::NORA, 'round' => $pairs]));
        $this->confirm($outcome->checkInId, [$pairs => [self::NORA]]);
        self::assertSame([self::ARTHUR, self::NORA], $this->membersOf($this->teamOf(self::ARTHUR, $pairs)));
    }

    /**
     * R3: what the host read is this time and these people - another finish, another start or somebody else is read again
     */
    public function testWhatAHostReadIsThisTimeAndThesePeople(): void
    {
        $teams = OnlineVenueScene::addTeamRound($this->database, $this->messageBus, 'Teams', 4, 150);
        $alone = (string) OnlineVenueScene::enter($this->database, $teams, [self::NORA], together: true);
        $ivo = OnlineVenueScene::addParticipant($this->database, 'Ivo Quarry');
        $arthur = $this->checkIn('Arthur Anonymous', [$teams => ['Nora', 'Ivo Q']])->checkInId;
        $this->onlineEntry(self::NORA, $teams);
        $this->makeCaptain(self::NORA, $alone);
        OnlineVenueScene::start($this->database, $teams, '40 minutes');
        $both = [$teams => [self::NORA, $ivo]];
        $one = [$teams => [self::NORA, 'none']];

        $playing = $this->together($arthur, $both)[0]->key;
        self::assertSame($playing, $this->together($arthur, $both)[0]->key);
        self::assertNotSame($playing, $this->together($arthur, $one, [$playing])[0]->key, 'Ivo is not among them any more');
        OnlineVenueScene::start($this->database, $teams, '30 minutes');
        self::assertCount(1, $this->together($arthur, $both, [$playing]), 'Started anew');

        OnlineVenueScene::finished($this->database, self::NORA, $teams, 1200);
        $finished = $this->together($arthur, $both)[0];
        self::assertSame(1200, $finished->seconds);
        $this->database->executeStatement('UPDATE online_entry_event SET client_ms = client_ms + 60000, received_at_ms = received_at_ms + 60000');
        self::assertSame([1260], array_map(static fn (VenueTogetherQuestion $again): null|int => $again->seconds, $this->together($arthur, $both, [$finished->key])));
    }

    /**
     * B2: the name the first of them typed is the team's, whoever's form completes it - never over a name it has
     */
    public function testTheTeamKeepsTheNameTheFirstOfThemTyped(): void
    {
        $this->pairRound();
        $teams = OnlineVenueScene::addTeamRound($this->database, $this->messageBus, 'Teams', 4, 300);
        $first = $this->checkIn('Arthur Anonymous', [$teams => ['Nora Notoken', 'Olivia Online']], teamName: 'The Corner Pieces');
        self::assertSame([$teams], $this->toConfirm($first->checkInId));

        self::assertTrue($this->checkIn('Nora Notoken', [$teams => ['Arthur Anonymous']], teamName: 'Second Thoughts')->isIn());

        self::assertSame('The Corner Pieces', $this->nameOfTeam($this->teamOf(self::ARTHUR, $teams)));

        $later = OnlineVenueScene::addTeamRound($this->database, $this->messageBus, 'Later teams', 4, 400);
        $rosa = OnlineVenueScene::addParticipant($this->database, 'Rosa Field');
        $named = (string) OnlineVenueScene::enter($this->database, $later, [$rosa], together: true, teamName: 'Of the list');
        self::assertTrue($this->checkIn('Gus Meadow', [$later => ['Rosa Field']], teamName: 'Ours')->isIn());
        self::assertSame('Of the list', $this->nameOfTeam($named));
    }

    /**
     * The first one named the partner and no team name, the partner types one: it is the first, so the pair has it - in a team
     * of the list too, as long as it has none. Never a name meant for other people, nor once the round has begun
     */
    public function testTheNameOfTheSecondOneCountsWhileNobodyNamedTheTeam(): void
    {
        $pairs = $this->pairRound();
        $this->checkIn('Uma Larch', [$pairs => ['Wim Aspen']]);
        $team = $this->teamOf($this->idOf('Uma Larch'), $pairs);
        $this->resetHub();

        $wim = $this->checkIn('Wim Aspen', [$pairs => ['uma larch']], teamName: 'Late Namers');

        self::assertSame('Late Namers', $this->nameOfTeam($team));
        self::assertContains('online.people', $this->signals());
        self::assertContains($this->participant($this->idOf('Uma Larch'))['online_token'], $wim->changedTokens);
        self::assertSame([], $this->cameWith($wim->checkInId), 'A take back of Wim takes the name of nobody');

        // Named for somebody else than the organiser put them with
        $later = OnlineVenueScene::addTeamRound($this->database, $this->messageBus, 'Later pairs', 2, 400);
        $rosa = OnlineVenueScene::addParticipant($this->database, 'Rosa Field');
        $gus = OnlineVenueScene::addParticipant($this->database, 'Gus Meadow');
        $listed = (string) OnlineVenueScene::enter($this->database, $later, [$rosa, $gus], together: true);
        $this->checkIn('Gus Meadow', [$later => ['Ivo Quarry']], teamName: 'Gus and Ivo');
        self::assertNull($this->nameOfTeam($listed));

        OnlineVenueScene::start($this->database, $later);
        self::getContainer()->get(EntityManagerInterface::class)->clear();
        $this->checkIn('Rosa Field', [$later => ['Gus Meadow']], teamName: 'Too Late');
        self::assertNull($this->nameOfTeam($listed), 'The round runs');
    }

    /**
     * A name typed for other people is nobody's here: neither of the organiser's pair, nor of one a host makes. Written a little
     * differently it is still the same person
     */
    public function testANameTypedForSomebodyElseIsNotTheTeams(): void
    {
        $pairs = $this->pairRound();
        $rosa = OnlineVenueScene::addParticipant($this->database, 'Rosa Field');
        $this->checkIn('Arthur Anonymous', [$pairs => ['Olivia Online']], teamName: 'Arthur and Olivia');
        $listed = (string) OnlineVenueScene::enter($this->database, $pairs, [self::ARTHUR, $rosa], together: true);

        $this->checkIn('Rosa Field', [$pairs => ['Arthur Anonymous']], teamName: 'Field Day');

        self::assertSame('Field Day', $this->nameOfTeam($listed));

        $later = OnlineVenueScene::addTeamRound($this->database, $this->messageBus, 'Later pairs', 2, 400);

        foreach (['Gus Meadow', 'Hilda Brook', 'Ivo Quarry', 'Jana Orchard'] as $name) {
            OnlineVenueScene::addParticipant($this->database, $name);
        }

        foreach ([['Gus Meadow', 'Olivia Online', 'Hilda Brook', 'Second Word'], ['Ivo Quarry', 'Jana Orchrd', 'Jana Orchard', 'First Word']] as [$first, $named, $second, $expected]) {
            $this->checkIn($first, [$later => [$named]], teamName: 'First Word');
            $asks = $this->checkIn($second, [$later => [$first]], teamName: 'Second Word');
            self::assertSame([$later], $this->toConfirm($asks->checkInId));

            $this->confirm($asks->checkInId, [$later => [$this->idOf($first)]]);

            self::assertSame($expected, $this->nameOfTeam($this->teamOf($this->idOf($second), $later)), $first);
        }
    }

    /**
     * The same by a host's yes to who waited at the door, also while the round runs, as everything a host confirms - never when
     * the host left out the one the name was typed for
     */
    public function testAHostsYesNamesTheTeamThatHasNoName(): void
    {
        $pairs = $this->pairRound();

        foreach (['Uma Larch' => 'Wim Aspen', 'Hilda Brook' => 'Gus Meadow'] as $first => $second) {
            $this->checkIn($first, [$pairs => [$second]]);
        }

        $wim = $this->checkIn('Wim Aspn', [$pairs => ['Uma Larch']], teamName: 'Late Namers');
        $gus = $this->checkIn('Gus Meadw', [$pairs => ['Jana Orchard']], teamName: 'Gus and Jana');
        self::assertSame([false, false], [$wim->isIn(), $gus->isIn()]);
        OnlineVenueScene::start($this->database, $pairs);
        self::getContainer()->get(EntityManagerInterface::class)->clear();

        $this->answer($wim->checkInId, $this->idOf('Wim Aspen'));
        $this->answer($gus->checkInId, $this->idOf('Gus Meadow'), [$pairs => ['none']]);

        self::assertSame('Late Namers', $this->nameOfTeam($this->teamOf($this->idOf('Uma Larch'), $pairs)));
        self::assertNull($this->nameOfTeam($this->teamOf($this->idOf('Hilda Brook'), $pairs)));
    }

    /**
     * A phone that starts to record between the plan and the write - of the one who leaves, or of the one who stays: nothing is
     * taken apart, the round stays the host's question
     */
    #[DataProvider('whoRecords')]
    public function testNobodyLeavesAPairThatBeganToRecordSinceThePlan(null|string $recording): void
    {
        $pairs = $this->pairRound();
        $this->checkIn('Hilda Brook', [$pairs => ['Gus Meadow']]);
        $this->checkIn('Gus Meadow', [$pairs => ['Jana Orchard']]);
        $gus = $this->idOf('Gus Meadow');
        $team = $this->teamOf($gus, $pairs);

        if ($recording !== null) {
            OnlineVenueScene::solvedInAdvance($this->database, $this->idOf($recording), $pairs, $team);
        }

        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $entityManager->clear();
        $ownRow = self::getContainer()->get(CompetitionParticipantRoundRepository::class)->findOfParticipantInRound($gus, $pairs);
        self::assertNotNull($ownRow);
        // As VenueTeamPlanner::byHost() decided it a moment before
        $plan = new VenueTeamPlan($ownRow->round, $ownRow, null, members: [new OnlineJoinMember('Jana Orchard')], leaving: [$ownRow]);

        $made = self::getContainer()->get(VenueTeamWriter::class)->write([$plan], $ownRow->participant, null, byHost: true, typedAt: new DateTimeImmutable('2026-01-01 10:00:00'));
        $entityManager->flush();

        self::assertSame($recording === null ? [] : [$pairs], $made->notMade);
        self::assertSame($recording === null ? [] : ['Gus Meadow', 'Hilda Brook'], $this->namesOf($team));
    }

    /**
     * @return iterable<string, array{null|string}>
     */
    public static function whoRecords(): iterable
    {
        yield 'nobody: they leave' => [null];
        yield 'the one who leaves' => ['Gus Meadow'];
        yield 'the one who stays' => ['Hilda Brook'];
    }

    /**
     * B6: what no keyboard sends
     */
    public function testControlCharactersGoFromEveryName(): void
    {
        $pairs = $this->pairRound();

        $outcome = $this->checkIn("Quinn\0 New\x07comer", [$pairs => ["Wren\x00\x1b Newcomer"]], teamName: "Cor\0ners\x7f");

        self::assertTrue($outcome->isIn());
        self::assertSame(['Quinn New comer', 'Wren Newcomer'], $this->namesOf($this->teamOf((string) $outcome->participantId, $pairs)));
        self::assertSame('Cor ners', $this->nameOfTeam($this->teamOf((string) $outcome->participantId, $pairs)));
        self::assertSame(VenueCheckInRefusal::NameMissing, $this->refusal("\0\x01", [])?->refusal);
    }

    /**
     * The organiser makes a pair round one for individuals while a host has not answered: the person is in, nobody is put
     * together there, nothing is left half-made
     */
    public function testAPairRoundThatBecameOneForIndividualsPutsNobodyTogether(): void
    {
        $pairs = $this->pairRound();
        $sam = OnlineVenueScene::addParticipant($this->database, 'Sam Double');
        OnlineVenueScene::addParticipant($this->database, 'Sam Double');
        $isIn = $this->checkIn('Arthur Anonymous', [$pairs => ['Sam Double']]);
        self::assertSame([$pairs], $this->toConfirm($isIn->checkInId));
        $atTheDoor = $this->checkIn('Nora', [$pairs => ['Wren Newcomer']]);
        self::assertFalse($atTheDoor->isIn());
        $this->database->executeStatement("UPDATE competition_round SET category = 'solo', team_size = NULL WHERE id = :id", ['id' => $pairs]);
        self::getContainer()->get(EntityManagerInterface::class)->clear();

        $this->answer($atTheDoor->checkInId, self::NORA);
        $this->confirm($isIn->checkInId, [$pairs => [$sam]]);

        self::assertSame(0, $this->number('SELECT COUNT(*) FROM competition_team WHERE round_id = :round', ['round' => $pairs]));
        self::assertSame(0, $this->number("SELECT COUNT(*) FROM competition_participant WHERE name = 'Wren Newcomer'"));
        self::assertSame(1, $this->number('SELECT COUNT(*) FROM competition_participant WHERE id = :id AND checked_in_at IS NOT NULL', ['id' => self::NORA]));
    }

    /**
     * The host takes "Petra" for a new person: the organiser's pair of the Petra on the list is untouched, and whom the host
     * picks is whom the new one plays with
     */
    public function testANewPersonAtTheDoorIsNotTheOneInTheOrganisersPair(): void
    {
        $pairs = $this->pairRound();
        $petra = OnlineVenueScene::addParticipant($this->database, 'Petra Violin');
        $team = (string) OnlineVenueScene::enter($this->database, $pairs, [$petra, self::ARTHUR], together: true);
        $before = $this->membersOf($team);

        $answer = $this->answer($this->checkIn('Petra', [$pairs => ['Nora Notoken']])->checkInId, null, [$pairs => [self::NORA]]);
        self::assertSame([['round' => 'Pairs', 'names' => ['Nora Notoken']]], $answer->partners);
        self::assertSame(['Nora Notoken', 'Petra'], $this->namesOf($this->teamOf(self::NORA, $pairs)));
        self::assertSame($before, $this->membersOf($team));
    }

    /**
     * @return list<mixed> round ids, by start
     */
    private function roundsOf(string $participantId): array
    {
        return $this->database->fetchFirstColumn('SELECT round.id FROM competition_participant_round place INNER JOIN competition_round round ON round.id = place.round_id WHERE place.participant_id = :id ORDER BY round.starts_at, round.id', ['id' => $participantId]);
    }

    private function sawAStart(string $onlineEntryId): void
    {
        $this->database->executeStatement(
            "INSERT INTO online_entry_event (id, online_entry_id, type, device_id, client_ms, received_at_ms, payload) VALUES (:id, :entry, 'start.seen', 'a-phone', 1, 1, '{}')",
            ['id' => Uuid::uuid7()->toString(), 'entry' => $onlineEntryId],
        );
    }

    private function nameOfTeam(string $teamId): mixed
    {
        return $this->database->fetchOne('SELECT name FROM competition_team WHERE id = :id', ['id' => $teamId]);
    }
}
