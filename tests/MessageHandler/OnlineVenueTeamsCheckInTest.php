<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\MessageHandler;

use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Exceptions\VenueAnswerRefused;
use SpeedPuzzling\Web\Exceptions\VenueCheckInRefused;
use SpeedPuzzling\Web\Message\AnswerVenueCheckInRequest;
use SpeedPuzzling\Web\Message\CheckInToVenue;
use SpeedPuzzling\Web\Message\DisableOnlineJoin;
use SpeedPuzzling\Web\Message\TakeBackVenueCheckIn;
use SpeedPuzzling\Web\Results\VenueCheckInAnswer;
use SpeedPuzzling\Web\Results\VenueCheckInOutcome;
use SpeedPuzzling\Web\Services\OnlineVenue\VenueTeamPlanner;
use SpeedPuzzling\Web\Tests\DataFixtures\OnlineRoundsFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\OnlineVenue\OnlineVenueScene;
use SpeedPuzzling\Web\Tests\TestDouble\NullMercureHub;
use SpeedPuzzling\Web\Value\OnlineJoinMember;
use SpeedPuzzling\Web\Value\OnlineToken;
use SpeedPuzzling\Web\Value\VenueAnswerRefusal;
use SpeedPuzzling\Web\Value\VenueCheckInRefusal;
use SpeedPuzzling\Web\Value\VenueTeam;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Messenger\Exception\HandlerFailedException;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\HandledStamp;

/**
 * Pairs and teams at check-in (docs/features/online-competitions/venue-parts.md §9): every row of its table of cases,
 * the partner who comes on their own device later, two who name each other, a host's one answer for all of them, and what
 * a take-back undoes. People of the scene: Arthur (a free name on the list), Olivia (linked to an account), Nora (free).
 */
final class OnlineVenueTeamsCheckInTest extends KernelTestCase
{
    private const string ARTHUR = OnlineRoundsFixture::PARTICIPANT_ANONYMOUS;
    private const string OLIVIA = OnlineRoundsFixture::PARTICIPANT_CONNECTED;
    private const string NORA = OnlineRoundsFixture::PARTICIPANT_WITHOUT_TOKEN;

    private MessageBusInterface $messageBus;
    private Connection $database;
    private string $venueId;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->messageBus = self::getContainer()->get(MessageBusInterface::class);
        $this->database = self::getContainer()->get(Connection::class);
        $this->venueId = OnlineVenueScene::build($this->database, $this->messageBus);
    }

    public function testWhoIsInAPairAlreadyIsInWithItWhateverTheyType(): void
    {
        $pairs = $this->pairRound();
        $pair = OnlineVenueScene::enter($this->database, $pairs, [self::ARTHUR, self::NORA], together: true);

        $outcome = $this->checkIn('Arthur Anonymous', [$pairs => ['Somebody Else']]);

        self::assertTrue($outcome->isIn());
        self::assertSame([self::ARTHUR, self::NORA], $this->membersOf((string) $pair));
        self::assertSame(0, $this->people('Somebody Else'));
        self::assertSame([], $this->cameWith($outcome->checkInId));
    }

    public function testAPartnerWithAFreePlaceIsJoined(): void
    {
        $pairs = $this->pairRound();
        $alone = OnlineVenueScene::enter($this->database, $pairs, [self::NORA], together: true);
        OnlineVenueScene::enter($this->database, $pairs, [self::ARTHUR]);

        $outcome = $this->checkIn('Arthur Anonymous', [$pairs => ['notoken NORA']], teamName: 'The Corner Pieces');

        self::assertTrue($outcome->isIn());
        self::assertSame([self::ARTHUR, self::NORA], $this->membersOf((string) $alone));
        self::assertSame('The Corner Pieces', $this->database->fetchOne('SELECT name FROM competition_team WHERE id = :id', ['id' => $alone]));
        self::assertSame(self::ARTHUR, $this->captainOf((string) $alone));

        // The place is taken now: the next one needs a host
        OnlineVenueScene::addParticipant($this->database, 'Rosa Third');
        self::assertFalse($this->checkIn('Rosa Third', [$pairs => ['Nora Notoken']])->isIn());
        self::assertSame([self::ARTHUR, self::NORA], $this->membersOf((string) $alone));
    }

    public function testTwoPeopleOfTheListBecomeAPairAndThePartnerComesOnTheirOwnDevice(): void
    {
        // The join link is off: an entry on the organiser's list is enough
        $pairs = $this->pairRound(joinLink: false);
        OnlineVenueScene::enter($this->database, $pairs, [self::ARTHUR, self::NORA]);
        $norasLink = $this->participant(self::NORA)['online_token'];
        $this->resetHub();

        $outcome = $this->checkIn('Arthur Anonymous', [$pairs => ['nora  NOTOKEN']], teamName: '  Quick   Corners ');

        self::assertTrue($outcome->isIn());
        $team = $this->teamOf(self::ARTHUR, $pairs);
        self::assertSame([self::ARTHUR, self::NORA], $this->membersOf($team));
        self::assertSame('Quick Corners', $this->database->fetchOne('SELECT name FROM competition_team WHERE id = :id', ['id' => $team]));
        self::assertSame(self::ARTHUR, $this->captainOf($team), 'The first device is the captain');
        self::assertContains('online.people', $this->signals());
        self::assertContains('online.board', $this->signals());
        self::assertContains(OnlineRoundsFixture::TOKEN_ANONYMOUS, $outcome->changedTokens);

        // Nora is not here - her own check-in lets her in at once, into the pair she is in
        self::assertNull($this->participant(self::NORA)['checked_in_at']);
        self::assertSame($norasLink, $this->participant(self::NORA)['online_token']);

        $partner = $this->checkIn('Nora Notoken', [$pairs => ['Arthur Anonymous']]);

        self::assertTrue($partner->isIn());
        self::assertNotNull($partner->onlineToken);
        self::assertSame($team, $this->teamOf(self::NORA, $pairs), 'Both named each other: the second finds the pair made');
        self::assertSame(self::ARTHUR, $this->captainOf($team));
        self::assertSame(1, $this->number('SELECT COUNT(*) FROM competition_team WHERE round_id = :round', ['round' => $pairs]));
    }

    public function testAPartnerWithAnAccountNeedsAHost(): void
    {
        $pairs = $this->pairRound();

        $outcome = $this->checkIn('Arthur Anonymous', [$pairs => ['Olivia Online']]);

        self::assertFalse($outcome->isIn());
        self::assertNull($this->participant(self::ARTHUR)['checked_in_at'], 'The whole check-in waits');
        self::assertSame(0, $this->number('SELECT COUNT(*) FROM competition_team WHERE round_id = :round', ['round' => $pairs]));

        // The host knows them: the one clear answer needs no word
        $answer = $this->answer($outcome->checkInId, self::ARTHUR);

        self::assertSame([['round' => 'Pairs', 'names' => ['Olivia Online']]], $answer->partners);
        self::assertSame([self::OLIVIA, self::ARTHUR], $this->membersOf($this->teamOf(self::ARTHUR, $pairs)));
        self::assertContains(OnlineRoundsFixture::TOKEN_CONNECTED, $answer->changedTokens);
    }

    public function testAPartnerPickedFromTheCoPuzzlersIsAskedAndPlaysMeanwhileAsAName(): void
    {
        $pairs = $this->pairRound();
        OnlineVenueScene::coPuzzlers($this->database, PlayerFixture::PLAYER_WITH_STRIPE, PlayerFixture::PLAYER_WITH_FAVORITES);

        $outcome = $this->send(new VenueTeam($pairs, [new OnlineJoinMember('whatever', PlayerFixture::PLAYER_WITH_FAVORITES)]), playerId: PlayerFixture::PLAYER_WITH_STRIPE);

        self::assertTrue($outcome->isIn());
        $partner = $this->database->fetchAssociative(
            'SELECT cp.name, cp.player_id, cp.claim_token, i.invited_player_id FROM competition_join_invite i INNER JOIN competition_participant_round cpr ON cpr.id = i.participant_round_id INNER JOIN competition_participant cp ON cp.id = cpr.participant_id WHERE cpr.round_id = :round',
            ['round' => $pairs],
        );
        self::assertSame(['name' => 'Michael Johnson', 'player_id' => null, 'claim_token' => null, 'invited_player_id' => PlayerFixture::PLAYER_WITH_FAVORITES], $partner);

        // Not somebody they puzzled with: only a name, and nobody is asked
        $other = $this->send(new VenueTeam($pairs, [new OnlineJoinMember('Wren Newcomer', PlayerFixture::PLAYER_REGULAR)]), playerId: PlayerFixture::PLAYER_ADMIN);
        self::assertTrue($other->isIn());
        self::assertSame(1, $this->people('Wren Newcomer'));
        self::assertSame(1, $this->number('SELECT COUNT(*) FROM competition_join_invite'));
    }

    public function testNobodyOfThatNameIsANewPersonForEveryRoundTheyAreNamedFor(): void
    {
        $pairs = $this->pairRound();
        $teams = OnlineVenueScene::addTeamRound($this->database, $this->messageBus, 'Teams', 4, 300);

        // Somebody new with a new partner, in a pair and in a team of four with one place left open
        $outcome = $this->checkIn('Quinn Newcomer', [$pairs => ['Wren Newcomer'], $teams => ['Wren  newcomer', 'Nora Notoken']]);

        self::assertTrue($outcome->isIn());
        self::assertSame(1, $this->people('Quinn Newcomer'));
        self::assertSame(1, $this->people('Wren Newcomer'), 'One person, though named twice');
        $wren = $this->idOf('Wren Newcomer');
        self::assertSame(['join_link', null], [$this->participant($wren)['source'], $this->participant($wren)['online_token']]);
        self::assertSame(['Quinn Newcomer', 'Wren Newcomer'], $this->namesOf($this->teamOf($wren, $pairs)));
        self::assertSame(['Nora Notoken', 'Quinn Newcomer', 'Wren Newcomer'], $this->namesOf($this->teamOf($wren, $teams)));
        self::assertSame((string) $outcome->participantId, $this->captainOf($this->teamOf($wren, $teams)));
    }

    public function testATeamOfFourStartsWithTwoNamesAndTheFourthTakesTheFreePlace(): void
    {
        $this->pairRound();
        $teams = OnlineVenueScene::addTeamRound($this->database, $this->messageBus, 'Teams', 4, 300);

        self::assertTrue($this->checkIn('Arthur Anonymous', [$teams => ['Nora Notoken', '', 'Wren Newcomer']])->isIn());
        $team = $this->teamOf(self::ARTHUR, $teams);
        self::assertSame(['Arthur Anonymous', 'Nora Notoken', 'Wren Newcomer'], $this->namesOf($team));

        // The fourth names two of them, both in the same team
        OnlineVenueScene::addParticipant($this->database, 'Fern Fourth');
        self::assertTrue($this->checkIn('Fern Fourth', [$teams => ['Wren Newcomer', 'Arthur Anonymous']])->isIn());
        self::assertSame(['Arthur Anonymous', 'Fern Fourth', 'Nora Notoken', 'Wren Newcomer'], $this->namesOf($team));
        self::assertSame(self::ARTHUR, $this->captainOf($team));
    }

    public function testAnEventOfPairsOnlyTakesANewPersonTogetherWithAPartner(): void
    {
        $pairs = $this->pairRound();
        $this->database->executeStatement("UPDATE competition_round SET category = 'duo' WHERE id = :id", ['id' => OnlineVenueScene::SOLO]);
        self::getContainer()->get(EntityManagerInterface::class)->clear();

        self::assertFalse($this->checkIn('Quinn Newcomer')->isIn(), 'No round to enter alone');
        self::assertSame(0, $this->people('Quinn Newcomer'));

        self::assertTrue($this->checkIn('Rowan Newcomer', [$pairs => ['Wren Newcomer']])->isIn());
        self::assertSame(['Rowan Newcomer', 'Wren Newcomer'], $this->namesOf($this->teamOf($this->idOf('Wren Newcomer'), $pairs)));

        // Signed in: their own row, as the join link makes it
        $player = $this->send(new VenueTeam($pairs, [new OnlineJoinMember('Zelda Fields')]), playerId: PlayerFixture::PLAYER_ADMIN);
        self::assertTrue($player->isIn());
        self::assertSame(PlayerFixture::PLAYER_ADMIN, $this->participant((string) $player->participantId)['player_id']);
    }

    /**
     * Every doubt is a host's, and every one looks the same to the person at the door: a request, nothing written, no word
     * of the reason
     */
    public function testEveryDoubtIsOneRequestToTheHostWithAllNames(): void
    {
        $pairs = $this->pairRound();
        $running = OnlineVenueScene::addTeamRound($this->database, $this->messageBus, 'Running pairs', startsInMinutes: 200);
        OnlineVenueScene::start($this->database, $running);
        OnlineVenueScene::addParticipant($this->database, 'Sam Double');
        OnlineVenueScene::addParticipant($this->database, 'Sam Double');
        $waitlisted = OnlineVenueScene::addParticipant($this->database, 'Willa Waiting');
        $this->database->executeStatement("UPDATE competition_participant SET registration_status = 'waitlisted' WHERE id = :id", ['id' => $waitlisted]);
        $busy = OnlineVenueScene::addParticipant($this->database, 'Bea Busy');
        OnlineVenueScene::enter($this->database, $pairs, [$busy, OnlineVenueScene::addParticipant($this->database, 'Cleo Company')], together: true);
        $accountInIt = OnlineVenueScene::addParticipant($this->database, 'Tess Teamed');
        $teams = OnlineVenueScene::addTeamRound($this->database, $this->messageBus, 'Teams', 4, 300);
        OnlineVenueScene::enter($this->database, $teams, [$accountInIt, self::OLIVIA], together: true);
        // A host took this one's check-in back, and somebody plays instead of that one
        $takenBack = OnlineVenueScene::addParticipant($this->database, 'Tara Taken');
        self::assertTrue($this->checkIn('Tara Taken')->isIn());
        $this->takeBack($takenBack);
        $replaced = OnlineVenueScene::addParticipant($this->database, 'Rita Replaced');
        $this->answer($this->send([], name: 'Kai Stand-in', insteadOf: 'Rita Replaced')->checkInId, $replaced, rounds: [OnlineVenueScene::SOLO]);
        $before = $this->snapshot();

        $doubts = [
            'a similar name' => [$pairs, ['Nora']],
            'two of one name' => [$pairs, ['Sam Double']],
            'somebody on the waitlist' => [$pairs, ['Willa Waiting']],
            'somebody whose check-in was taken back' => [$pairs, ['Tara Taken']],
            'somebody who was replaced' => [$pairs, ['Rita Replaced']],
            'an account' => [$pairs, ['Olivia Online']],
            'another pair' => [$pairs, ['Bea Busy']],
            'a team with an account in it' => [$teams, ['Tess Teamed']],
            'more than the pair has places' => [$pairs, ['Nora Notoken', 'Wren Newcomer']],
            'a round that began' => [$running, ['Wren Newcomer']],
        ];

        foreach ($doubts as $doubt => [$round, $names]) {
            $outcome = $this->checkIn('Arthur Anonymous', [$round => $names]);

            self::assertFalse($outcome->isIn(), $doubt);
            self::assertSame([null, null, []], [$outcome->participantId, $outcome->onlineToken, $outcome->changedTokens], $doubt);
            self::assertSame($before, $this->snapshot(), $doubt . ': nothing written');
            self::assertSame($names, $this->storedNames($outcome->checkInId), $doubt . ': the host gets every name');
        }

        // Joining closed: nobody new comes in by a name
        $this->messageBus->dispatch(new DisableOnlineJoin(OnlineVenueScene::COMPETITION));
        self::assertFalse($this->checkIn('Arthur Anonymous', [$pairs => ['Wren Newcomer']])->isIn());
        self::assertSame($before, $this->snapshot());
    }

    public function testWithoutAPartnerTheyAreInAsBefore(): void
    {
        $pairs = $this->pairRound();

        $outcome = $this->checkIn('Arthur Anonymous', [$pairs => ['', '  ']]);

        self::assertTrue($outcome->isIn());
        self::assertSame([], $outcome->changedTokens);
        self::assertSame(0, $this->number('SELECT COUNT(*) FROM competition_team WHERE round_id = :round', ['round' => $pairs]));
    }

    public function testWhatWasTypedIsCheckedByItselfAndSaysNothingAboutTheList(): void
    {
        $pairs = $this->pairRound();
        $teams = OnlineVenueScene::addTeamRound($this->database, $this->messageBus, 'Teams', 4, 300);

        self::assertSame(VenueCheckInRefusal::PartnerIsYou, $this->refusal('Arthur Anonymous', [$pairs => ['anonymous arthur']])?->refusal);
        $twice = $this->refusal('Arthur Anonymous', [$teams => ['Wren Newcomer', '', 'WREN newcomer']]);
        self::assertSame([VenueCheckInRefusal::PartnerTwice, $teams, 2], [$twice?->refusal, $twice?->roundId, $twice?->partner]);
        self::assertSame(VenueCheckInRefusal::PartnerNameTooLong, $this->refusal('Arthur Anonymous', [$pairs => [str_repeat('a', 256)]])?->refusal);
        self::assertSame(VenueCheckInRefusal::TeamNameTooLong, $this->refusal('Arthur Anonymous', [$pairs => ['Wren Newcomer']], teamName: str_repeat('a', 256))?->refusal);
    }

    public function testTheSameFormTwiceIsOnePairAndAnotherPartnerIsACheckInOfItsOwn(): void
    {
        $pairs = $this->pairRound();
        $key = OnlineToken::generate();

        $first = $this->checkIn('Quinn Newcomer', [$pairs => ['Wren Newcomer']], formKey: $key);
        $second = $this->checkIn('Quinn Newcomer', [$pairs => [' Wren  Newcomer']], formKey: $key);

        self::assertSame($first->checkInId, $second->checkInId);
        self::assertSame(1, $this->people('Wren Newcomer'));
        self::assertNotSame($first->checkInId, $this->checkIn('Quinn Newcomer', [$pairs => ['Robin Newcomer']], formKey: $key)->checkInId);
    }

    public function testAHostAnswersForThePersonAlone(): void
    {
        $pairs = $this->pairRound();
        $outcome = $this->checkIn('Arthur Anonymous', [$pairs => ['Nora']]);

        $answer = $this->answer($outcome->checkInId, self::ARTHUR, withoutPartners: true);

        self::assertSame([[], []], [$answer->partners, $answer->startedRounds]);
        self::assertNotNull($this->participant(self::ARTHUR)['checked_in_at']);
        self::assertSame(0, $this->number('SELECT COUNT(*) FROM competition_team WHERE round_id = :round', ['round' => $pairs]));
    }

    public function testAHostSaysWhoThePartnersAre(): void
    {
        $pairs = $this->pairRound();
        $teams = OnlineVenueScene::addTeamRound($this->database, $this->messageBus, 'Teams', 4, 300);
        $busy = OnlineVenueScene::addParticipant($this->database, 'Bea Busy');
        OnlineVenueScene::enter($this->database, $pairs, [$busy, OnlineVenueScene::addParticipant($this->database, 'Cleo Company')], together: true);
        $outcome = $this->checkIn('Arthur Anonymous', [$pairs => ['Nora'], $teams => ['Nora', 'Wren Newcomer', 'Bea Busy']]);
        self::assertFalse($outcome->isIn());
        $before = $this->snapshot();

        // Only similar: somebody has to say it. Nobody leaves the pair they are in, and two people never share a name
        self::assertSame(VenueAnswerRefusal::PartnerNotChosen, $this->answerRefusal($outcome->checkInId, self::ARTHUR));
        self::assertSame(VenueAnswerRefusal::PartnerInATeam, $this->answerRefusal($outcome->checkInId, self::ARTHUR, [$pairs => [$busy], $teams => [self::NORA]]));
        self::assertSame(VenueAnswerRefusal::SamePerson, $this->answerRefusal($outcome->checkInId, self::ARTHUR, [$pairs => [self::ARTHUR], $teams => [self::NORA]]));
        self::assertSame(VenueAnswerRefusal::NameTaken, $this->answerRefusal($outcome->checkInId, self::ARTHUR, [$pairs => [VenueTeamPlanner::NEW_PERSON], $teams => [self::NORA]], [$pairs => ['Nora Notoken']]));
        self::assertSame($before, $this->snapshot(), 'A refused answer changes nothing');

        $answer = $this->answer(
            $outcome->checkInId,
            self::ARTHUR,
            partners: [$pairs => [self::NORA], $teams => [self::NORA, VenueTeamPlanner::NEW_PERSON, VenueTeamPlanner::NOBODY]],
        );

        self::assertSame([
            ['round' => 'Pairs', 'names' => ['Nora Notoken']],
            ['round' => 'Teams', 'names' => ['Nora Notoken', 'Wren Newcomer']],
        ], $answer->partners);
        self::assertSame([self::ARTHUR, self::NORA], $this->membersOf($this->teamOf(self::ARTHUR, $pairs)));
        self::assertSame(['Arthur Anonymous', 'Nora Notoken', 'Wren Newcomer'], $this->namesOf($this->teamOf(self::ARTHUR, $teams)));
    }

    public function testARoundThatBeganWhileTheHostWasDecidingStaysAsItIs(): void
    {
        $pairs = $this->pairRound();
        $outcome = $this->checkIn('Arthur Anonymous', [$pairs => ['Nora']]);
        OnlineVenueScene::start($this->database, $pairs);

        $answer = $this->answer($outcome->checkInId, self::ARTHUR, partners: [$pairs => [self::NORA]]);

        self::assertSame(['Pairs'], $answer->startedRounds);
        self::assertNotNull($this->participant(self::ARTHUR)['checked_in_at']);
        self::assertSame(0, $this->number('SELECT COUNT(*) FROM competition_team WHERE round_id = :round', ['round' => $pairs]));
    }

    public function testASubstituteTakesThePlaceInThePairWhateverPartnerTheyNamed(): void
    {
        $pairs = $this->pairRound();
        $pair = OnlineVenueScene::enter($this->database, $pairs, [self::ARTHUR, self::NORA], together: true);
        $outcome = $this->send(new VenueTeam($pairs, [new OnlineJoinMember('Nora Notoken')]), name: 'Sky Substitute', insteadOf: 'Arthur Anonymous');
        self::assertFalse($outcome->isIn());

        $answer = $this->answer($outcome->checkInId, self::ARTHUR, rounds: [$pairs]);

        self::assertSame(['Nora Notoken', 'Sky Substitute'], $this->namesOf((string) $pair));
        self::assertSame([['round' => 'Pairs', 'names' => ['Nora Notoken']]], $answer->partners);
    }

    public function testATakenBackCheckInDissolvesThePairItMade(): void
    {
        $pairs = $this->pairRound();
        OnlineVenueScene::enter($this->database, $pairs, [self::NORA]);
        $teams = OnlineVenueScene::addTeamRound($this->database, $this->messageBus, 'Teams', 4, 300);
        $outcome = $this->checkIn('Arthur Anonymous', [$pairs => ['Nora Notoken'], $teams => ['Wren Newcomer']]);
        self::assertTrue($outcome->isIn());
        $wren = $this->idOf('Wren Newcomer');

        $this->takeBack(self::ARTHUR);

        self::assertSame(0, $this->number('SELECT COUNT(*) FROM competition_team WHERE round_id IN (:pairs, :teams)', ['pairs' => $pairs, 'teams' => $teams]));
        // Nora's entry was the organiser's and stays; Arthur's and Wren's were the check-in's own
        self::assertSame([self::NORA], $this->database->fetchFirstColumn('SELECT participant_id FROM competition_participant_round WHERE round_id IN (:pairs, :teams)', ['pairs' => $pairs, 'teams' => $teams]));
        self::assertNotNull($this->participant($wren)['deleted_at'], 'Nobody came of that name');
    }

    public function testATakeBackLeavesWhatOthersHoldAndARoundThatBegan(): void
    {
        $pairs = $this->pairRound();
        $teams = OnlineVenueScene::addTeamRound($this->database, $this->messageBus, 'Teams', 4, 300);
        $later = OnlineVenueScene::addTeamRound($this->database, $this->messageBus, 'Late teams', 4, 400);
        self::assertTrue($this->checkIn('Arthur Anonymous', [$pairs => ['Wren Newcomer'], $teams => ['Wren Newcomer'], $later => ['Wren Newcomer']])->isIn());
        $wren = $this->idOf('Wren Newcomer');
        // Wren came herself, Nora joined the team since, and the pairs have begun
        self::assertTrue($this->checkIn('Wren Newcomer')->isIn());
        self::assertTrue($this->checkIn('Nora Notoken', [$teams => ['Wren Newcomer']])->isIn());
        $team = $this->teamOf($wren, $teams);
        OnlineVenueScene::start($this->database, $pairs);

        $this->takeBack(self::ARTHUR);

        self::assertSame(['Arthur Anonymous', 'Wren Newcomer'], $this->namesOf($this->teamOf($wren, $pairs)), 'A running round never changes');
        self::assertSame(['Nora Notoken', 'Wren Newcomer'], $this->namesOf($team));
        self::assertNull($this->database->fetchOne('SELECT team_id FROM competition_participant_round WHERE participant_id = :p AND round_id = :round', ['p' => $wren, 'round' => $later]), 'Wren keeps her entry, the pair is gone');
        self::assertNull($this->participant($wren)['deleted_at']);
    }

    private function pairRound(bool $joinLink = true): string
    {
        return OnlineVenueScene::addTeamRound($this->database, $this->messageBus, joinLink: $joinLink);
    }

    /**
     * @param array<string, list<string>> $partners round id => names
     */
    private function checkIn(string $name, array $partners = [], null|string $teamName = null, null|string $formKey = null): VenueCheckInOutcome
    {
        return $this->send(self::teams($partners, $teamName), name: $name, formKey: $formKey);
    }

    /**
     * @param VenueTeam|list<VenueTeam> $teams
     */
    private function send(array|VenueTeam $teams, null|string $name = null, null|string $playerId = null, null|string $insteadOf = null, null|string $formKey = null): VenueCheckInOutcome
    {
        $outcome = $this->messageBus->dispatch(new CheckInToVenue(
            checkInId: Uuid::uuid7()->toString(),
            venueId: $this->venueId,
            competitionId: OnlineVenueScene::COMPETITION,
            passcode: OnlineVenueScene::PASSCODE,
            playerId: $playerId,
            typedName: $name,
            insteadOfName: $insteadOf,
            waitToken: $formKey ?? OnlineToken::generate(),
            teams: $teams instanceof VenueTeam ? [$teams] : $teams,
        ))->last(HandledStamp::class)?->getResult();
        self::assertInstanceOf(VenueCheckInOutcome::class, $outcome);

        return $outcome;
    }

    /**
     * @param array<string, list<string>> $partners
     *
     * @return list<VenueTeam>
     */
    private static function teams(array $partners, null|string $teamName): array
    {
        $teams = [];

        foreach ($partners as $roundId => $names) {
            $teams[] = new VenueTeam($roundId, array_map(static fn (string $name): OnlineJoinMember => new OnlineJoinMember($name), $names), $teamName);
        }

        return $teams;
    }

    /**
     * @param array<string, list<string>> $partners
     */
    private function refusal(string $name, array $partners, null|string $teamName = null): null|VenueCheckInRefused
    {
        try {
            $this->checkIn($name, $partners, $teamName);
        } catch (HandlerFailedException $failed) {
            $previous = $failed->getPrevious();

            return $previous instanceof VenueCheckInRefused ? $previous : null;
        }

        return null;
    }

    /**
     * @param array<string, list<string>> $partners
     * @param array<string, list<string>> $partnerNames
     * @param list<string> $rounds
     */
    private function answer(string $requestId, null|string $participantId, array $partners = [], array $partnerNames = [], bool $withoutPartners = false, array $rounds = []): VenueCheckInAnswer
    {
        $answer = $this->messageBus->dispatch(new AnswerVenueCheckInRequest(
            OnlineVenueScene::COMPETITION,
            $requestId,
            PlayerFixture::PLAYER_WITH_STRIPE,
            true,
            $participantId,
            roundIds: $rounds,
            withoutPartners: $withoutPartners,
            partners: $partners,
            partnerNames: $partnerNames,
        ))->last(HandledStamp::class)?->getResult();
        self::assertInstanceOf(VenueCheckInAnswer::class, $answer);

        return $answer;
    }

    /**
     * @param array<string, list<string>> $partners
     * @param array<string, list<string>> $partnerNames
     */
    private function answerRefusal(string $requestId, null|string $participantId, array $partners = [], array $partnerNames = []): null|VenueAnswerRefusal
    {
        try {
            $this->answer($requestId, $participantId, $partners, $partnerNames);
        } catch (HandlerFailedException $failed) {
            $previous = $failed->getPrevious();

            return $previous instanceof VenueAnswerRefused ? $previous->refusal : null;
        }

        return null;
    }

    private function takeBack(string $participantId): void
    {
        $this->messageBus->dispatch(new TakeBackVenueCheckIn(OnlineVenueScene::COMPETITION, $participantId, PlayerFixture::PLAYER_WITH_STRIPE));
    }

    /**
     * Everything a check-in may write besides its own record
     *
     * @return list<mixed>
     */
    private function snapshot(): array
    {
        return [
            $this->database->fetchAllAssociative('SELECT id, name, player_id, checked_in_at, online_token, claim_token, deleted_at FROM competition_participant WHERE competition_id = :id ORDER BY id', ['id' => OnlineVenueScene::COMPETITION]),
            $this->database->fetchAllAssociative('SELECT cpr.id, cpr.participant_id, cpr.team_id FROM competition_participant_round cpr INNER JOIN competition_round cr ON cr.id = cpr.round_id WHERE cr.competition_id = :id ORDER BY cpr.id', ['id' => OnlineVenueScene::COMPETITION]),
            $this->database->fetchAllAssociative('SELECT ct.id, ct.name FROM competition_team ct INNER JOIN competition_round cr ON cr.id = ct.round_id WHERE cr.competition_id = :id ORDER BY ct.id', ['id' => OnlineVenueScene::COMPETITION]),
        ];
    }

    /**
     * @return list<mixed> participant ids, in the order of their ids
     */
    private function membersOf(string $teamId): array
    {
        return $this->database->fetchFirstColumn('SELECT participant_id FROM competition_participant_round WHERE team_id = :id ORDER BY participant_id', ['id' => $teamId]);
    }

    /**
     * @return list<mixed>
     */
    private function namesOf(string $teamId): array
    {
        return $this->database->fetchFirstColumn('SELECT cp.name FROM competition_participant_round cpr INNER JOIN competition_participant cp ON cp.id = cpr.participant_id WHERE cpr.team_id = :id ORDER BY cp.name', ['id' => $teamId]);
    }

    private function teamOf(string $participantId, string $roundId): string
    {
        $team = $this->database->fetchOne('SELECT team_id FROM competition_participant_round WHERE participant_id = :participant AND round_id = :round', ['participant' => $participantId, 'round' => $roundId]);
        self::assertIsString($team);

        return $team;
    }

    private function captainOf(string $teamId): mixed
    {
        return $this->database->fetchOne('SELECT cpr.participant_id FROM competition_team ct INNER JOIN competition_participant_round cpr ON cpr.id = ct.online_captain_round_id WHERE ct.id = :id', ['id' => $teamId]);
    }

    private function people(string $name): int
    {
        return $this->number('SELECT COUNT(*) FROM competition_participant WHERE name = :name', ['name' => $name]);
    }

    private function idOf(string $name): string
    {
        $id = $this->database->fetchOne('SELECT id FROM competition_participant WHERE name = :name', ['name' => $name]);
        self::assertIsString($id);

        return $id;
    }

    /**
     * @param array<string, mixed> $parameters
     */
    private function number(string $sql, array $parameters = []): int
    {
        $value = $this->database->fetchOne($sql, $parameters);
        self::assertTrue(is_int($value) || is_string($value));

        return (int) $value;
    }

    /**
     * @return array<string, mixed>
     */
    private function participant(string $id): array
    {
        $row = $this->database->fetchAssociative('SELECT * FROM competition_participant WHERE id = :id', ['id' => $id]);
        self::assertIsArray($row);

        return $row;
    }

    private function cameWith(string $checkInId): mixed
    {
        return json_decode($this->column('came_with', $checkInId), true);
    }

    /**
     * @return list<mixed>
     */
    private function storedNames(string $checkInId): array
    {
        $teams = json_decode($this->column('teams', $checkInId), true);
        self::assertIsArray($teams);
        self::assertIsArray($teams[0] ?? null);
        self::assertIsArray($teams[0]['members'] ?? null);

        return array_column($teams[0]['members'], 'name');
    }

    private function column(string $column, string $checkInId): string
    {
        $value = $this->database->fetchOne("SELECT {$column} FROM online_check_in_request WHERE id = :id", ['id' => $checkInId]);
        self::assertIsString($value);

        return $value;
    }

    /**
     * @return list<mixed> the types of the live signals published since the hub's last reset
     */
    private function signals(): array
    {
        return array_values(array_map(static function (\Symfony\Component\Mercure\Update $update): mixed {
            $data = json_decode($update->getData(), true);

            return is_array($data) ? ($data['type'] ?? null) : null;
        }, $this->hub()->getPublishedUpdates()));
    }

    private function resetHub(): void
    {
        $this->hub()->reset();
    }

    private function hub(): NullMercureHub
    {
        $hub = self::getContainer()->get(NullMercureHub::class); // @phpstan-ignore symfonyContainer.serviceNotFound
        self::assertInstanceOf(NullMercureHub::class, $hub);

        return $hub;
    }
}
