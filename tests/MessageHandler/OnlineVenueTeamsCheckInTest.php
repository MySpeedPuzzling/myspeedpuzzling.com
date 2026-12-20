<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\MessageHandler;

use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Entity\ParticipantLinkRequest;
use SpeedPuzzling\Web\Exceptions\CompetitionJoinInviteNotAvailable;
use SpeedPuzzling\Web\Exceptions\VenueAnswerRefused;
use SpeedPuzzling\Web\Exceptions\VenueTogetherNotConfirmed;
use SpeedPuzzling\Web\Exceptions\VenueCheckInRefused;
use SpeedPuzzling\Web\Message\AnswerCompetitionJoinInvite;
use SpeedPuzzling\Web\Message\AnswerVenueCheckInRequest;
use SpeedPuzzling\Web\Message\CheckInToVenue;
use SpeedPuzzling\Web\Message\ClaimOnlineTeamCaptain;
use SpeedPuzzling\Web\Message\ConfirmVenuePartners;
use SpeedPuzzling\Web\Message\DisableOnlineJoin;
use SpeedPuzzling\Web\Message\TakeBackVenueCheckIn;
use SpeedPuzzling\Web\Query\GetVenueAttendance;
use SpeedPuzzling\Web\Query\GetVenueNameCandidates;
use SpeedPuzzling\Web\Results\VenueAttendanceRow;
use SpeedPuzzling\Web\Results\VenueTogetherQuestion;
use SpeedPuzzling\Web\Results\VenueWaitingCheckIn;
use SpeedPuzzling\Web\Repository\CompetitionParticipantRepository;
use SpeedPuzzling\Web\Results\VenueCheckInAnswer;
use SpeedPuzzling\Web\Results\VenueCheckInOutcome;
use SpeedPuzzling\Web\Services\OnlineRounds\OnlineAccess;
use SpeedPuzzling\Web\Services\OnlineRounds\OnlineEntryResolver;
use SpeedPuzzling\Web\Services\OnlineVenue\VenueTeamPlanner;
use SpeedPuzzling\Web\Services\ParticipantLinking\ParticipantLinks;
use SpeedPuzzling\Web\Tests\DataFixtures\OnlineRoundsFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\OnlineVenue\OnlineVenueScene;
use SpeedPuzzling\Web\Tests\TestClock;
use SpeedPuzzling\Web\Tests\TestDouble\NullMercureHub;
use SpeedPuzzling\Web\Value\LinkRequestStatus;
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
        // The place is taken now: the next one needs a host for the pair
        OnlineVenueScene::addParticipant($this->database, 'Rosa Third');
        $third = $this->checkIn('Rosa Third', [$pairs => ['Nora Notoken']]);
        self::assertTrue($third->isIn());
        self::assertSame([$pairs], $this->toConfirm($third->checkInId));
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

        self::assertTrue($outcome->isIn());
        self::assertSame([$pairs], $this->toConfirm($outcome->checkInId));
        self::assertSame(0, $this->number('SELECT COUNT(*) FROM competition_team WHERE round_id = :round', ['round' => $pairs]));

        // Only a host who says so
        self::assertSame(VenueAnswerRefusal::PartnerNotChosen, $this->confirmRefusal($outcome->checkInId));
        self::assertSame([$pairs], $this->toConfirm($outcome->checkInId), 'A refused answer leaves the question');
        $this->resetHub();

        $answer = $this->confirm($outcome->checkInId, [$pairs => [self::OLIVIA]]);

        self::assertSame([['round' => 'Pairs', 'names' => ['Olivia Online']]], $answer->partners);
        self::assertSame([self::OLIVIA, self::ARTHUR], $this->membersOf($this->teamOf(self::ARTHUR, $pairs)));
        self::assertContains(OnlineRoundsFixture::TOKEN_CONNECTED, $answer->changedTokens);
        self::assertContains(OnlineRoundsFixture::TOKEN_ANONYMOUS, $answer->changedTokens);
        self::assertContains('online.people', $this->signals());
        self::assertSame([], $this->toConfirm($outcome->checkInId));
        self::assertSame(VenueAnswerRefusal::NotPending, $this->confirmRefusal($outcome->checkInId, [$pairs => [self::OLIVIA]]), 'Another host was first');

        // Part of the check-in now: a take-back undoes it
        $this->takeBack(self::ARTHUR);
        self::assertSame(0, $this->number('SELECT COUNT(*) FROM competition_team WHERE round_id = :round', ['round' => $pairs]));
    }

    /**
     * The person is in and has nobody: the page and the host's list say so, whatever came of the question
     */
    public function testANoOrARoundThatIsOverClosesTheQuestionAndChangesNobody(): void
    {
        $pairs = $this->pairRound();
        $teams = OnlineVenueScene::addTeamRound($this->database, $this->messageBus, 'Teams', 4, 300);
        $arthur = $this->checkIn('Arthur Anonymous', [$pairs => ['Olivia Online'], $teams => ['Wren Newcomer']]);
        self::assertSame([$pairs], $this->toConfirm($arthur->checkInId), 'The clear team is made, only the pair waits');
        self::assertSame(['Arthur Anonymous', 'Wren Newcomer'], $this->namesOf($this->teamOf(self::ARTHUR, $teams)));
        $before = $this->snapshot();
        $this->resetHub();

        $no = $this->confirm($arthur->checkInId, accept: false);

        self::assertSame([[], []], [$no->partners, $no->endedRounds]);
        self::assertSame([OnlineRoundsFixture::TOKEN_ANONYMOUS], $no->changedTokens, 'Their page stops saying "will confirm"');
        self::assertContains('online.people', $this->signals());
        self::assertSame($before, $this->snapshot());
        self::assertSame([[], [$pairs]], [$this->toConfirm($arthur->checkInId), $this->withNobodyYet($arthur->checkInId)]);
        self::assertSame(['Olivia Online'], $this->storedNames($arthur->checkInId), 'What they typed stays: the same form again is the same check-in');

        // A yes after the round's end: nothing changes, and the host is told
        $nora = $this->checkIn('Nora Notoken', [$pairs => ['Olivia Online']]);
        OnlineVenueScene::start($this->database, $pairs, '61 minutes');
        $before = $this->snapshot();
        self::assertSame(['Pairs'], $this->confirm($nora->checkInId, [$pairs => [self::OLIVIA]])->endedRounds);
        self::assertSame([], $this->toConfirm($nora->checkInId));
        self::assertSame($before, $this->snapshot());

        // Taken back: nothing is left to confirm
        $rosa = OnlineVenueScene::addParticipant($this->database, 'Rosa Third');
        $again = $this->checkIn('Rosa Third', [$teams => ['Olivia Online']]);
        self::assertSame([$teams], $this->toConfirm($again->checkInId));
        $this->takeBack($rosa);
        self::assertSame(VenueAnswerRefusal::NotPending, $this->confirmRefusal($again->checkInId, [$teams => [self::OLIVIA]]));
    }

    /**
     * Nobody confirmed the pair before GO: the host's word still makes it while the round runs - only theirs: no name, not even
     * of somebody who is free, gets anybody into a running round. The other rounds of the same check-in wait on
     */
    public function testAHostConfirmsAPairOfARunningRoundAndTheLaterOneWaitsOn(): void
    {
        $pairs = $this->pairRound();
        $teams = OnlineVenueScene::addTeamRound($this->database, $this->messageBus, 'Teams', 4, 300);
        $arthur = $this->checkIn('Arthur Anonymous', [$pairs => ['Olivia Online'], $teams => ['Olivia Online']]);
        OnlineVenueScene::start($this->database, $pairs, '10 minutes');
        self::assertSame([$pairs], $this->toConfirm($this->checkIn('Nora Notoken', [$pairs => ['Wren Newcomer']])->checkInId), 'A name opens nothing after GO');

        $answer = $this->confirm($arthur->checkInId, [$pairs => [self::OLIVIA]], rounds: [$pairs]);

        self::assertSame([['round' => 'Pairs', 'names' => ['Olivia Online']]], $answer->partners);
        self::assertSame([], $answer->endedRounds);
        self::assertSame([self::OLIVIA, self::ARTHUR], $this->membersOf($this->teamOf(self::ARTHUR, $pairs)));
        self::assertSame([$teams], $this->toConfirm($arthur->checkInId), 'Nobody was asked about that one');
        self::assertSame(0, $this->number('SELECT COUNT(*) FROM competition_team WHERE round_id = :round', ['round' => $teams]));

        // A round the question of which is closed already, or that they never named
        self::assertSame(VenueAnswerRefusal::NotPending, $this->confirmRefusal($arthur->checkInId, [$pairs => [self::NORA]], rounds: [$pairs]));

        // Every guard stays: a partner who plays in the round already is no second entry, a pair with a result takes nobody
        $nora = $this->requestOf('Nora Notoken');
        $ivo = OnlineVenueScene::addParticipant($this->database, 'Ivo Quarry');
        OnlineVenueScene::enter($this->database, $pairs, [$ivo]);
        $this->onlineEntry($ivo, $pairs);
        self::assertSame(VenueAnswerRefusal::PartnerIsPlaying, $this->confirmRefusal($nora, [$pairs => [$ivo]], rounds: [$pairs]));
        $gus = OnlineVenueScene::addParticipant($this->database, 'Gus Harbour');
        $team = OnlineVenueScene::enter($this->database, $pairs, [$gus], together: true);
        $this->database->executeStatement('UPDATE competition_team SET result_seconds = 1800 WHERE id = :id', ['id' => $team]);
        self::assertSame(VenueAnswerRefusal::PartnerInATeam, $this->confirmRefusal($nora, [$pairs => [$gus]], rounds: [$pairs]));
        self::assertSame([$pairs], $this->toConfirm($nora));
    }

    public function testATeamThatCameTogetherInPartStillGetsTheRestFromTheHost(): void
    {
        $this->pairRound();
        $teams = OnlineVenueScene::addTeamRound($this->database, $this->messageBus, 'Teams', 4, 300);
        $arthur = $this->checkIn('Arthur Anonymous', [$teams => ['Nora Notoken', 'Olivia Online']]);
        self::assertSame([$teams], $this->toConfirm($arthur->checkInId));

        // Nora names him too: the two are a team, the third name is still the host's
        self::assertTrue($this->checkIn('Nora Notoken', [$teams => ['Arthur Anonymous']])->isIn());
        $team = $this->teamOf(self::ARTHUR, $teams);
        self::assertSame([$teams], $this->toConfirm($arthur->checkInId));

        $this->confirm($arthur->checkInId, [$teams => [self::NORA, self::OLIVIA]]);

        self::assertSame(['Arthur Anonymous', 'Nora Notoken', 'Olivia Online'], $this->namesOf($team));
        self::assertSame([], $this->toConfirm($arthur->checkInId));
    }

    /**
     * Twelve new names on one form: so many people never come out of nothing
     */
    public function testOneFormMakesOnlySoManyNewPeople(): void
    {
        $this->pairRound();
        $small = OnlineVenueScene::addTeamRound($this->database, $this->messageBus, 'Teams', 4, 300);
        $big = OnlineVenueScene::addTeamRound($this->database, $this->messageBus, 'Big teams', 10, 400);

        $outcome = $this->checkIn('Arthur Anonymous', [
            $small => ['New Aa', 'New Bb', 'New Cc'],
            $big => ['New Dd', 'New Ee', 'New Ff', 'New Gg', 'New Hh', 'New Ii', 'New Jj', 'New Kk'],
        ]);

        self::assertTrue($outcome->isIn());
        self::assertSame(3, $this->number("SELECT COUNT(*) FROM competition_participant WHERE name LIKE 'New %'"));
        self::assertSame([$big], $this->toConfirm($outcome->checkInId));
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

        // The fourth names two of them, both in the same team - Arthur has come, so a host says yes
        OnlineVenueScene::addParticipant($this->database, 'Fern Fourth');
        $fern = $this->checkIn('Fern Fourth', [$teams => ['Wren Newcomer', 'Arthur Anonymous']]);
        self::assertTrue($fern->isIn());
        self::assertSame(['Arthur Anonymous', 'Nora Notoken', 'Wren Newcomer'], $this->namesOf($team));
        $this->confirm($fern->checkInId, [$teams => [$this->idOf('Wren Newcomer'), self::ARTHUR]]);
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
     * Every doubt is a host's, and every one looks the same to the person at the door: they are in, nobody is their partner
     * yet, no word of the reason
     */
    public function testEveryDoubtIsOneQuestionToTheHostWithAllNames(): void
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

        $people = ['Gus Harbour', 'Hilda Meadow', 'Ivo Quarry', 'Jana Orchard', 'Karl Lantern', 'Lena Whistle', 'Milo Tundra', 'Nils Cobbler', 'Orla Fjord', 'Pavel Zephyr'];
        $answers = [];

        foreach ($doubts as $doubt => [$round, $names]) {
            $name = array_shift($people);
            self::assertIsString($name);
            $person = OnlineVenueScene::addParticipant($this->database, $name);
            $outcome = $this->checkIn($name, [$round => $names]);

            self::assertTrue($outcome->isIn(), $doubt);
            self::assertSame($person, $outcome->participantId, $doubt);
            self::assertSame([OnlineVenueScene::SOLO], $this->database->fetchFirstColumn('SELECT round_id FROM competition_participant_round WHERE participant_id = :id', ['id' => $person]), $doubt . ': no entry, no pair');
            self::assertSame([$round], $this->toConfirm($outcome->checkInId), $doubt);
            self::assertSame($names, $this->storedNames($outcome->checkInId), $doubt . ': the host gets every name');
            $answers[] = [$outcome->onlineToken !== null, count($outcome->changedTokens), $outcome->guestRow];
        }

        self::assertCount(1, array_unique($answers, SORT_REGULAR), 'Every doubt is answered alike');
        self::assertSame(0, $this->people('Wren Newcomer'));

        // Joining closed: nobody new comes in by a name
        $this->messageBus->dispatch(new DisableOnlineJoin(OnlineVenueScene::COMPETITION));
        self::assertSame([$pairs], $this->toConfirm($this->checkIn('Arthur Anonymous', [$pairs => ['Wren Newcomer']])->checkInId));
        self::assertSame(0, $this->people('Wren Newcomer'));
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
        $outcome = $this->checkIn('Arthur', [$pairs => ['Nora']]);

        $answer = $this->answer($outcome->checkInId, self::ARTHUR, withoutPartners: true);

        self::assertSame([[], []], [$answer->partners, $answer->endedRounds]);
        self::assertNotNull($this->participant(self::ARTHUR)['checked_in_at']);
        self::assertSame(0, $this->number('SELECT COUNT(*) FROM competition_team WHERE round_id = :round', ['round' => $pairs]));
    }

    public function testAHostSaysWhoThePartnersAre(): void
    {
        $pairs = $this->pairRound();
        $teams = OnlineVenueScene::addTeamRound($this->database, $this->messageBus, 'Teams', 4, 300);
        $busy = OnlineVenueScene::addParticipant($this->database, 'Bea Busy');
        OnlineVenueScene::enter($this->database, $pairs, [$busy, OnlineVenueScene::addParticipant($this->database, 'Cleo Company')], together: true);
        $outcome = $this->checkIn('Arthur', [$pairs => ['Nora'], $teams => ['Nora', 'Wren Newcomer', 'Bea Busy']]);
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

    public function testARunningRoundTakesThoseTheHostLetsInAndOneThatIsOverDoesNot(): void
    {
        $pairs = $this->pairRound();
        $later = OnlineVenueScene::addTeamRound($this->database, $this->messageBus, 'More pairs', startsInMinutes: 400);
        $late = $this->checkIn('Olivia', [$later => ['Wren Newcomer']]);
        $outcome = $this->checkIn('Arthur', [$pairs => ['Nora']]);
        OnlineVenueScene::start($this->database, $later);
        OnlineVenueScene::start($this->database, $pairs, '61 minutes');

        // At the door while the round ran: in, and playing
        $own = OnlineVenueScene::addParticipant($this->database, 'Ivo Quarry');
        self::assertSame([['round' => 'More pairs', 'names' => ['Wren Newcomer']]], $this->answer($late->checkInId, $own, partners: [$later => [VenueTeamPlanner::NEW_PERSON]])->partners);

        $answer = $this->answer($outcome->checkInId, self::ARTHUR, partners: [$pairs => [self::NORA]]);

        self::assertSame(['Pairs'], $answer->endedRounds);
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
        // Wren came herself, a host let Nora join the team since, and the pairs have begun
        self::assertTrue($this->checkIn('Wren Newcomer')->isIn());
        $this->confirm($this->checkIn('Nora Notoken', [$teams => ['Wren Newcomer']])->checkInId, [$teams => [$wren]]);
        $team = $this->teamOf($wren, $teams);
        OnlineVenueScene::start($this->database, $pairs);

        $this->takeBack(self::ARTHUR);

        self::assertSame(['Arthur Anonymous', 'Wren Newcomer'], $this->namesOf($this->teamOf($wren, $pairs)), 'A running round never changes');
        self::assertSame(['Nora Notoken', 'Wren Newcomer'], $this->namesOf($team));
        self::assertNull($this->database->fetchOne('SELECT team_id FROM competition_participant_round WHERE participant_id = :p AND round_id = :round', ['p' => $wren, 'round' => $later]), 'Wren keeps her entry, the pair is gone');
        self::assertNull($this->participant($wren)['deleted_at']);
    }

    /**
     * Ben has come and plays: a stranger who knows his name never gets him into a pair - whatever it is that shows he came
     * (or that a host had a word with him before)
     */
    public function testAPartnerWhoHasComeIsNeverTakenByAName(): void
    {
        $pairs = $this->pairRound();
        $people = [];

        foreach (['Ben Checkedin', 'Ida Confirmed', 'Otto Entry', 'Tara Taken', 'Dora Declined', 'Rita Replaced'] as $name) {
            $people[$name] = OnlineVenueScene::addParticipant($this->database, $name);
        }

        self::assertTrue($this->checkIn('Ben Checkedin')->isIn());
        $this->database->executeStatement('UPDATE competition_participant SET online_link_confirmed_at = ' . TestClock::SQL_NOW . ' WHERE id = :id', ['id' => $people['Ida Confirmed']]);
        $this->onlineEntry($people['Otto Entry'], OnlineVenueScene::SOLO);
        self::assertTrue($this->checkIn('Tara Taken')->isIn());
        $this->takeBack($people['Tara Taken']);
        $this->checkIn('Kai Stranger');
        $this->database->executeStatement("UPDATE online_check_in_request SET participant_id = :id, status = 'declined' WHERE typed_name = 'Kai Stranger'", ['id' => $people['Dora Declined']]);
        $this->answer($this->send([], name: 'Sky Substitute', insteadOf: 'Rita Replaced')->checkInId, $people['Rita Replaced'], rounds: [OnlineVenueScene::SOLO]);

        $strangers = ['Zed Unknown', 'Yves Nobody', 'Xenia Passing', 'Walt Outsider', 'Vera Elsewhere', 'Ugo Anyone'];

        foreach (array_keys($people) as $index => $name) {
            $outcome = $this->checkIn($strangers[$index], [$pairs => [$name]]);

            self::assertSame(0, $this->number('SELECT COUNT(*) FROM competition_team WHERE round_id = :round', ['round' => $pairs]), $name);
            self::assertSame(0, $this->number('SELECT COUNT(*) FROM competition_participant_round WHERE participant_id = :id AND round_id = :round', ['id' => $people[$name], 'round' => $pairs]), $name);
            self::assertTrue($outcome->isIn(), $name . ': their own place is clear');
        }
    }

    public function testATeamSomebodyPlaysInAlreadyIsNotJoinedByNamingAnotherMember(): void
    {
        $this->pairRound();
        $teams = OnlineVenueScene::addTeamRound($this->database, $this->messageBus, 'Teams', 4, 300);
        self::assertTrue($this->checkIn('Arthur Anonymous', [$teams => ['Wren Newcomer']])->isIn());
        $team = $this->teamOf(self::ARTHUR, $teams);

        // Wren has not come yet, Arthur has - and he knows nothing about this one
        $this->checkIn('Zed Unknown', [$teams => ['Wren Newcomer']]);

        self::assertSame(['Arthur Anonymous', 'Wren Newcomer'], $this->namesOf($team));
    }

    /**
     * Both gave their word: each typed the other one's name at their own check-in
     */
    public function testTwoWhoHaveComeAndNameEachOtherAreAPairWithoutAHost(): void
    {
        $pairs = $this->pairRound();

        // Olivia has an account: Arthur's word alone is not enough
        $arthur = $this->checkIn('Arthur Anonymous', [$pairs => ['Olivia Online']]);
        self::assertTrue($arthur->isIn());
        self::assertSame(0, $this->number('SELECT COUNT(*) FROM competition_team WHERE round_id = :round', ['round' => $pairs]));

        $olivia = $this->send(self::teams([$pairs => ['anonymous ARTHUR']], null), playerId: $this->playerOf(self::OLIVIA));

        self::assertSame(self::OLIVIA, $olivia->participantId);
        self::assertSame([self::OLIVIA, self::ARTHUR], $this->membersOf($this->teamOf(self::ARTHUR, $pairs)));
    }

    /**
     * Who picked an account meant that account: a name anybody can type, or call their own profile, is not their word
     */
    #[DataProvider('peopleCalledLikeThePickedPlayer')]
    public function testAPickedPartnerIsThatAccountNeverSomebodyOfTheSameName(null|string $name, null|string $playerId): void
    {
        $pairs = $this->pairRound();
        OnlineVenueScene::coPuzzlers($this->database, PlayerFixture::PLAYER_WITH_STRIPE, PlayerFixture::PLAYER_WITH_FAVORITES);
        $this->database->executeStatement("UPDATE player SET name = 'Michael Johnson' WHERE id = :id", ['id' => PlayerFixture::PLAYER_REGULAR]);
        // Michael has his place in the round, under the name the organiser knows him by: a host has to say it is him
        $michael = OnlineVenueScene::addParticipant($this->database, 'Pieces Wizard');
        $this->database->executeStatement("UPDATE competition_participant SET player_id = :player, source = 'self_joined', connected_via = 'join_link', connected_at = " . TestClock::SQL_NOW . ' WHERE id = :id', ['player' => PlayerFixture::PLAYER_WITH_FAVORITES, 'id' => $michael]);
        OnlineVenueScene::enter($this->database, $pairs, [$michael]);
        self::getContainer()->get(EntityManagerInterface::class)->clear();
        $picking = $this->send(new VenueTeam($pairs, [new OnlineJoinMember('whatever', PlayerFixture::PLAYER_WITH_FAVORITES)]), playerId: PlayerFixture::PLAYER_WITH_STRIPE);
        self::assertTrue($picking->isIn());
        self::assertSame([$pairs], $this->toConfirm($picking->checkInId));
        $bob = $this->participant((string) $picking->participantId)['name'];
        self::assertIsString($bob);

        $stranger = $this->send(self::teams([$pairs => [$bob]], null), name: $name, playerId: $playerId);

        self::assertTrue($stranger->isIn(), 'Their own name is clear');
        self::assertSame([$pairs], $this->toConfirm($stranger->checkInId), 'A host says who plays with whom');
        self::assertSame(0, $this->number('SELECT COUNT(*) FROM competition_team WHERE round_id = :round', ['round' => $pairs]));

        // The account he picked: both gave their word
        $this->send(self::teams([$pairs => [$bob]], null), playerId: PlayerFixture::PLAYER_WITH_FAVORITES);
        self::assertEqualsCanonicalizing([$michael, $picking->participantId], $this->membersOf($this->teamOf($michael, $pairs)));
    }

    /**
     * The picked account plays meanwhile as a name - and until it answered, nobody who types that name walks into the place
     * kept for it: not at the door, not as somebody's partner
     */
    public function testThePlaceKeptForAPickedAccountIsNotOpenedByItsName(): void
    {
        $pairs = $this->pairRound();
        $more = OnlineVenueScene::addTeamRound($this->database, $this->messageBus, 'More pairs', startsInMinutes: 300);
        OnlineVenueScene::coPuzzlers($this->database, PlayerFixture::PLAYER_WITH_STRIPE, PlayerFixture::PLAYER_WITH_FAVORITES);
        $picking = $this->send(new VenueTeam($pairs, [new OnlineJoinMember('whatever', PlayerFixture::PLAYER_WITH_FAVORITES)]), playerId: PlayerFixture::PLAYER_WITH_STRIPE);
        self::assertTrue($picking->isIn());
        $michael = $this->database->fetchOne('SELECT place.participant_id FROM competition_join_invite invite INNER JOIN competition_participant_round place ON place.id = invite.participant_round_id WHERE place.round_id = :round', ['round' => $pairs]);
        self::assertIsString($michael);
        $before = $this->snapshot();

        $stranger = $this->checkIn('Michael Johnson', [$pairs => ['Sarah Williams']]);

        self::assertFalse($stranger->isIn(), 'A host decides, as for every name of an account');
        self::assertSame($before, $this->snapshot());
        self::assertNull($this->participant($michael)['checked_in_at']);
        $candidates = array_column(self::getContainer()->get(GetVenueNameCandidates::class)->ofCompetition(OnlineVenueScene::COMPETITION), null, 'id');
        self::assertTrue($candidates[$michael]['invited'] ?? false, 'and reads why');
        $asked = array_find(self::getContainer()->get(GetVenueAttendance::class)->ofCompetition(OnlineVenueScene::COMPETITION)['waiting'], static fn (VenueWaitingCheckIn $waiting): bool => $waiting->id === $stranger->checkInId);
        self::assertNotNull($asked);
        self::assertSame([$michael], array_column($asked->candidates, 'participantId'));
        self::assertNull($asked->suggested, 'Nothing is chosen for the host');
        $nora = $this->checkIn('Nora Notoken', [$more => ['Michael Johnson']]);
        self::assertSame([$more], $this->toConfirm($nora->checkInId));

        // The account itself at the door, its invitation not answered: nobody made twice, a host says it is him
        $before = $this->snapshot();
        $himself = $this->send([], playerId: PlayerFixture::PLAYER_WITH_FAVORITES);
        self::assertFalse($himself->isIn());
        self::assertSame($before, $this->snapshot());

        // The host knows him
        self::assertSame($michael, $this->answer($stranger->checkInId, $michael)->participantId);

        // The account said no: what is left is a name like any other
        $this->takeBack($michael);
        $this->database->executeStatement('DELETE FROM online_check_in_request WHERE participant_id = :id', ['id' => $michael]);
        $invite = $this->database->fetchOne('SELECT id FROM competition_join_invite');
        self::assertIsString($invite);
        $this->messageBus->dispatch(new AnswerCompetitionJoinInvite(OnlineVenueScene::COMPETITION, $invite, PlayerFixture::PLAYER_WITH_FAVORITES, accept: false));
        self::assertTrue($this->checkIn('Michael Johnson')->isIn());
    }

    /**
     * A host let somebody in as the place kept for a picked account; the account's yes must not make two people one - their
     * result would be the account's. The organiser sorts it out, and the guest's link goes on working
     */
    public function testAnAccountsYesDoesNotLinkAPlaceSomebodyElseCameTo(): void
    {
        $pairs = $this->pairRound();
        OnlineVenueScene::coPuzzlers($this->database, PlayerFixture::PLAYER_WITH_STRIPE, PlayerFixture::PLAYER_WITH_FAVORITES);
        $this->send(new VenueTeam($pairs, [new OnlineJoinMember('whatever', PlayerFixture::PLAYER_WITH_FAVORITES)]), playerId: PlayerFixture::PLAYER_WITH_STRIPE);
        $place = $this->database->fetchAssociative('SELECT invite.id, place.participant_id FROM competition_join_invite invite INNER JOIN competition_participant_round place ON place.id = invite.participant_round_id');
        self::assertTrue(is_array($place) && is_string($place['id']) && is_string($place['participant_id']));
        $michael = $place['participant_id'];
        $guest = $this->checkIn('Michael Johnson', []);
        $this->answer($guest->checkInId, $michael);
        $token = $this->participant($michael)['online_token'];
        $accept = new AnswerCompetitionJoinInvite(OnlineVenueScene::COMPETITION, $place['id'], PlayerFixture::PLAYER_WITH_FAVORITES, accept: true);
        $asked = fn (): array => $this->database->fetchFirstColumn('SELECT status FROM participant_link_request WHERE participant_id = :id ORDER BY created_at, id', ['id' => $michael]);

        // Twice: one question for the organiser
        $this->messageBus->dispatch($accept);
        $this->messageBus->dispatch($accept);

        self::assertNull($this->participant($michael)['player_id']);
        self::assertSame($token, $this->participant($michael)['online_token']);
        self::assertSame(['pending'], $asked());
        self::assertNull($this->database->fetchOne('SELECT answer FROM competition_join_invite'));
        $row = array_find(self::getContainer()->get(GetVenueAttendance::class)->ofCompetition(OnlineVenueScene::COMPETITION)['people'], static fn (VenueAttendanceRow $row): bool => $row->participantId === $michael);
        self::assertTrue($row?->accountAsks, 'The host sees it at the name');

        // The organiser's no: asked once and for all, never in a circle
        $links = self::getContainer()->get(ParticipantLinks::class);
        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $request = $entityManager->getRepository(ParticipantLinkRequest::class)->findOneBy(['status' => LinkRequestStatus::Pending]);
        self::assertNotNull($request);
        $links->decline($request, null, TestClock::now());
        $entityManager->flush();

        try {
            $this->messageBus->dispatch($accept);
            self::fail('Declined by the organiser');
        } catch (HandlerFailedException $failed) {
            self::assertInstanceOf(CompetitionJoinInviteNotAvailable::class, $failed->getPrevious());
        }

        self::assertSame(['declined'], $asked());
        self::assertNull($this->participant($michael)['player_id']);
    }

    /**
     * The account thinks again: its no takes the claim back too - nobody can approve an account that declined
     */
    public function testAnAccountsNoAfterItsYesTakesTheClaimBack(): void
    {
        $pairs = $this->pairRound();
        OnlineVenueScene::coPuzzlers($this->database, PlayerFixture::PLAYER_WITH_STRIPE, PlayerFixture::PLAYER_WITH_FAVORITES);
        $this->send(new VenueTeam($pairs, [new OnlineJoinMember('whatever', PlayerFixture::PLAYER_WITH_FAVORITES)]), playerId: PlayerFixture::PLAYER_WITH_STRIPE);
        $place = $this->database->fetchAssociative('SELECT invite.id, place.participant_id FROM competition_join_invite invite INNER JOIN competition_participant_round place ON place.id = invite.participant_round_id');
        self::assertTrue(is_array($place) && is_string($place['id']) && is_string($place['participant_id']));
        $this->answer($this->checkIn('Michael Johnson', [])->checkInId, $place['participant_id']);

        foreach ([true, false] as $accept) {
            $this->messageBus->dispatch(new AnswerCompetitionJoinInvite(OnlineVenueScene::COMPETITION, $place['id'], PlayerFixture::PLAYER_WITH_FAVORITES, accept: $accept));
        }

        self::assertSame(['withdrawn'], $this->database->fetchFirstColumn('SELECT status FROM participant_link_request'));
        self::assertSame('declined', $this->database->fetchOne('SELECT answer FROM competition_join_invite'));
        self::assertNull($this->participant($place['participant_id'])['player_id']);
    }

    /**
     * Nobody else is there any more (a host took the check-in back), or nobody ever came: a yes links as always
     */
    public function testAnAccountsYesLinksAPlaceNobodyIsIn(): void
    {
        $pairs = $this->pairRound();
        OnlineVenueScene::coPuzzlers($this->database, PlayerFixture::PLAYER_WITH_STRIPE, PlayerFixture::PLAYER_WITH_FAVORITES);
        $this->send(new VenueTeam($pairs, [new OnlineJoinMember('whatever', PlayerFixture::PLAYER_WITH_FAVORITES)]), playerId: PlayerFixture::PLAYER_WITH_STRIPE);
        $place = $this->database->fetchAssociative('SELECT invite.id, place.participant_id FROM competition_join_invite invite INNER JOIN competition_participant_round place ON place.id = invite.participant_round_id');
        self::assertTrue(is_array($place) && is_string($place['id']) && is_string($place['participant_id']));
        $this->answer($this->checkIn('Michael Johnson', [])->checkInId, $place['participant_id']);
        $this->takeBack($place['participant_id']);

        $this->messageBus->dispatch(new AnswerCompetitionJoinInvite(OnlineVenueScene::COMPETITION, $place['id'], PlayerFixture::PLAYER_WITH_FAVORITES, accept: true));

        self::assertSame(PlayerFixture::PLAYER_WITH_FAVORITES, $this->participant($place['participant_id'])['player_id']);
        self::assertSame(0, $this->number('SELECT COUNT(*) FROM participant_link_request WHERE participant_id = :id', ['id' => $place['participant_id']]));
    }

    /**
     * @return iterable<string, array{null|string, null|string}>
     */
    public static function peopleCalledLikeThePickedPlayer(): iterable
    {
        yield 'a guest who types the name' => ['Michael Johnson', null];
        yield 'another account of that name' => [null, PlayerFixture::PLAYER_REGULAR];
    }

    /**
     * The team's online entry lives on its captain's row: never two entries in one team
     */
    public function testAPartnerWhosePhonePlaysInTheRoundAlreadyIsRefusedToTheHostToo(): void
    {
        $pairs = $this->pairRound();
        OnlineVenueScene::enter($this->database, $pairs, [self::NORA]);
        $this->onlineEntry(self::NORA, $pairs);
        // Only a similar name of their own: the whole check-in is the host's
        $outcome = $this->checkIn('Arthur', [$pairs => ['Nora Notoken']]);
        self::assertFalse($outcome->isIn());

        self::assertNotNull($this->answerRefusal($outcome->checkInId, self::ARTHUR, [$pairs => [self::NORA]]));
        self::assertSame(0, $this->number('SELECT COUNT(*) FROM competition_team WHERE round_id = :round', ['round' => $pairs]));
    }

    /**
     * A solve recorded in advance counts for the whole pair (venue-parts.md §7), so nobody gets into such a pair - or with such a
     * solve into another one - without a host's word. Until then the person reads what everybody reads whose partner a host
     * has to confirm, and nothing of the recording (§9)
     */
    #[DataProvider('waysIntoAPairWithARecording')]
    public function testAPairWithASolveInAdvanceTakesANewMemberOnlyByAHost(string $way): void
    {
        $pairs = $this->pairRound();
        $alone = (string) OnlineVenueScene::enter($this->database, $pairs, [self::NORA], together: true);
        // His page is about the pair's round
        $this->database->executeStatement('DELETE FROM competition_participant_round WHERE participant_id = :id', ['id' => self::ARTHUR]);

        if ($way === 'the person has the recording') {
            $his = (string) OnlineVenueScene::enter($this->database, $pairs, [self::ARTHUR], together: true);
            $this->solvedInAdvance(self::ARTHUR, $his);
            $this->database->executeStatement('UPDATE competition_participant_round SET team_id = NULL WHERE participant_id = :id', ['id' => self::ARTHUR]);
        } elseif ($way !== 'the partner is alone in it') {
            $this->solvedInAdvance(self::NORA, $alone);
            $this->database->executeStatement('UPDATE competition_participant_round SET team_id = NULL WHERE participant_id = :id', ['id' => self::NORA]);
        } else {
            $this->solvedInAdvance(self::NORA, $alone);
        }

        self::getContainer()->get(EntityManagerInterface::class)->clear();
        $teamOf = fn (string $id): mixed => $this->database->fetchOne('SELECT team_id FROM competition_participant_round WHERE participant_id = :id AND round_id = :round', ['id' => $id, 'round' => $pairs]);
        $before = [$teamOf(self::ARTHUR), $teamOf(self::NORA)];

        $outcome = $this->checkIn('Arthur Anonymous', [$pairs => ['Nora Notoken']]);

        self::assertTrue($outcome->isIn(), 'Their own name is clear');
        self::assertSame([$pairs], $this->toConfirm($outcome->checkInId));
        self::assertSame($before, [$teamOf(self::ARTHUR), $teamOf(self::NORA)]);

        if ($way === 'the partner is alone in it') {
            $context = self::getContainer()->get(OnlineAccess::class)->forToken(OnlineRoundsFixture::TOKEN_ANONYMOUS);
            self::assertSame([$pairs, 'to_confirm', false], [$context->round?->id->toString(), $context->awaits, $context->solvedInAdvance]);

            // The host's word makes it: the recording is both's now
            $this->confirm($outcome->checkInId, [$pairs => [self::NORA]]);
            self::assertSame([self::ARTHUR, self::NORA], $this->membersOf($alone));
            self::assertTrue(self::getContainer()->get(OnlineAccess::class)->forToken(OnlineRoundsFixture::TOKEN_ANONYMOUS)->solvedInAdvance);
        }
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function waysIntoAPairWithARecording(): iterable
    {
        yield 'the partner is alone in it' => ['the partner is alone in it'];
        yield 'the person has the recording, the pair has none' => ['the person has the recording'];
        yield 'the partner has one of a pair they left' => ['the partner has one of a pair they left'];
    }

    /**
     * Not even when both gave their word: whoever solved it says nothing of the recording to the other one
     */
    public function testNamingEachOtherDoesNotShareASolveInAdvanceEither(): void
    {
        $pairs = $this->pairRound();
        $left = (string) OnlineVenueScene::enter($this->database, $pairs, [self::NORA], together: true);
        $this->solvedInAdvance(self::NORA, $left);
        $this->database->executeStatement('UPDATE competition_participant_round SET team_id = NULL WHERE participant_id = :id', ['id' => self::NORA]);
        self::assertSame([$pairs], $this->toConfirm($this->checkIn('Nora Notoken', [$pairs => ['Olivia Online']])->checkInId));

        $olivia = $this->send(self::teams([$pairs => ['Nora Notoken']], null), playerId: $this->playerOf(self::OLIVIA));

        self::assertSame([$pairs], $this->toConfirm($olivia->checkInId));
    }

    /**
     * Given up by the hosts: the pair solves the live round, and is joined like any other
     */
    public function testADroppedSolveInAdvanceAsksNobody(): void
    {
        $pairs = $this->pairRound();
        $alone = (string) OnlineVenueScene::enter($this->database, $pairs, [self::NORA], together: true);
        $this->solvedInAdvance(self::NORA, $alone);
        $this->database->executeStatement("UPDATE online_advance_run SET status = 'dropped'");

        self::assertSame([], $this->toConfirm($this->checkIn('Arthur Anonymous', [$pairs => ['Nora Notoken']])->checkInId));
        self::assertSame([self::ARTHUR, self::NORA], $this->membersOf($alone));
    }

    /**
     * Everything else is as without a recording: it makes nobody "used", they come in themselves, a host may choose them
     */
    #[DataProvider('withAndWithoutARecording')]
    public function testASolveRecordedInAdvanceChangesNothingElse(bool $recorded): void
    {
        $pairs = $this->pairRound();
        $ben = OnlineVenueScene::addParticipant($this->database, 'Ben Harbor');
        $bens = (string) OnlineVenueScene::enter($this->database, $pairs, [$ben], together: true);
        $ida = OnlineVenueScene::addParticipant($this->database, 'Ida Undecided');
        $idas = (string) OnlineVenueScene::enter($this->database, $pairs, [$ida], together: true);

        if ($recorded) {
            $this->solvedInAdvance($ben, $bens);
            $this->solvedInAdvance($ida, $idas);
        }

        $used = array_column(array_filter(
            self::getContainer()->get(GetVenueNameCandidates::class)->ofCompetition(OnlineVenueScene::COMPETITION),
            static fn (array $person): bool => $person['used'],
        ), 'name');
        self::assertSame([], array_intersect(['Ben Harbor', 'Ida Undecided'], $used));

        // They come themselves
        self::assertTrue($this->checkIn('Ben Harbor')->isIn());

        // A host chooses one, though the round runs
        $unclear = $this->checkIn('Walter New', [$pairs => ['Ida']]);
        self::assertSame([$pairs], $this->toConfirm($unclear->checkInId));
        OnlineVenueScene::start($this->database, $pairs);
        $this->confirm($unclear->checkInId, [$pairs => [$ida]]);
        self::assertSame($idas, $this->teamOf($this->idOf('Walter New'), $pairs));
    }

    /**
     * The host's word while the round runs, into a pair that plays or has finished already - or for somebody who plays alone, and
     * whose time becomes the pair's: allowed, they may have solved it together - but never by one tap that nobody read
     */
    public function testAPairThatPlaysOrHasFinishedGetsAMemberOnlyByAHostWhoReadIt(): void
    {
        $pairs = $this->pairRound();
        $alone = (string) OnlineVenueScene::enter($this->database, $pairs, [self::NORA], together: true);
        OnlineVenueScene::enter($this->database, $pairs, [self::ARTHUR]);
        $arthur = $this->checkIn('Arthur Anonymous', [$pairs => ['Nora']])->checkInId;
        $rosa = OnlineVenueScene::addParticipant($this->database, 'Rosa Third');
        $free = OnlineVenueScene::addParticipant($this->database, 'Gus Harbour');
        $rosas = $this->checkIn('Rosa Third', [$pairs => ['Gus']])->checkInId;
        self::assertSame([[$pairs], [$pairs]], [$this->toConfirm($arthur), $this->toConfirm($rosas)]);
        $this->onlineEntry(self::NORA, $pairs);
        $this->makeCaptain(self::NORA, $alone);
        OnlineVenueScene::start($this->database, $pairs, '20 minutes');

        // She plays: nothing is made, and the host gets what to read
        $before = $this->snapshot();
        $playing = $this->together($arthur, [$pairs => [self::NORA]]);
        self::assertCount(1, $playing);
        self::assertSame([null, ['Nora Notoken'], ['Arthur Anonymous']], [$playing[0]->seconds, $playing[0]->playing, $playing[0]->joining]);
        self::assertSame(TestClock::now()->modify('-20 minutes')->getTimestamp(), $playing[0]->startedAt->getTimestamp());
        self::assertSame([$before, [$pairs]], [$this->snapshot(), $this->toConfirm($arthur)]);

        // ... while they read it she finishes: that is another question
        $this->finished(self::NORA, $pairs, 1102);
        $finished = $this->together($arthur, [$pairs => [self::NORA]], [$playing[0]->key]);
        self::assertSame([1102], array_column($finished, 'seconds'));
        self::assertSame($before, $this->snapshot());

        $this->confirm($arthur, [$pairs => [self::NORA]], together: [$finished[0]->key]);
        self::assertSame([self::ARTHUR, self::NORA], $this->membersOf($alone));

        // Rosa plays alone: what she has done would be the pair's
        OnlineVenueScene::enter($this->database, $pairs, [$rosa]);
        $this->onlineEntry($rosa, $pairs);
        $this->finished($rosa, $pairs, 900);
        $hers = $this->together($rosas, [$pairs => [$free]]);
        self::assertSame([[900, ['Rosa Third'], ['Gus Harbour']]], array_map(static fn (VenueTogetherQuestion $one): array => [$one->seconds, $one->playing, $one->joining], $hers));
        $this->confirm($rosas, [$pairs => [$free]], together: [$hers[0]->key]);
        self::assertEqualsCanonicalizing([$rosa, $free], $this->membersOf($this->teamOf($rosa, $pairs)));
        self::assertSame($rosa, $this->captainOf($this->teamOf($rosa, $pairs)));

        // Somebody new at the door names one who plays: the same question to whom lets them in
        $ivo = OnlineVenueScene::addParticipant($this->database, 'Ivo Quarry');
        $ivos = (string) OnlineVenueScene::enter($this->database, $pairs, [$ivo], together: true);
        $this->onlineEntry($ivo, $pairs);
        $this->makeCaptain($ivo, $ivos);
        OnlineVenueScene::addParticipant($this->database, 'Hilda Meadow');
        $waiting = $this->checkIn('Hilda', [$pairs => ['Ivo Quarry']]);
        self::assertFalse($waiting->isIn());
        $hilda = $this->idOf('Hilda Meadow');
        $asked = $this->togetherOf(fn (): VenueCheckInAnswer => $this->answer($waiting->checkInId, $hilda, [$pairs => [$ivo]]));
        self::assertSame([[['Ivo Quarry'], ['Hilda Meadow']]], array_map(static fn (VenueTogetherQuestion $one): array => [$one->playing, $one->joining], $asked));
        self::assertNull($this->participant($hilda)['checked_in_at']);
        $this->answer($waiting->checkInId, $hilda, [$pairs => [$ivo]], together: [$asked[0]->key]);
        self::assertEqualsCanonicalizing([$hilda, $ivo], $this->membersOf($ivos));
    }

    /**
     * Nothing to read where nothing was played: before the start (a phone that waits in the lobby), or a free pair
     */
    public function testAHostIsNotAskedTwiceWhereNobodyPlays(): void
    {
        $pairs = $this->pairRound();
        $alone = (string) OnlineVenueScene::enter($this->database, $pairs, [self::NORA], together: true);
        $outcome = $this->checkIn('Arthur Anonymous', [$pairs => ['Nora']]);
        $this->onlineEntry(self::NORA, $pairs);
        $this->makeCaptain(self::NORA, $alone);

        $this->confirm($outcome->checkInId, [$pairs => [self::NORA]]);

        self::assertSame([self::ARTHUR, self::NORA], $this->membersOf($alone));
    }

    /**
     * @return iterable<string, array{bool}>
     */
    public static function withAndWithoutARecording(): iterable
    {
        yield 'with a recording' => [true];
        yield 'without one' => [false];
    }

    /**
     * Entered by a partner's check-in and solved it in advance since: the check-in is taken back, the recording stays
     */
    public function testATakeBackKeepsASolveRecordedInAdvance(): void
    {
        $pairs = $this->pairRound();
        $this->checkIn('Arthur Anonymous', [$pairs => ['Nora Notoken']]);
        $this->solvedInAdvance(self::NORA, $this->teamOf(self::NORA, $pairs));
        $this->resetHub();

        $this->takeBack(self::ARTHUR);

        self::assertSame(1, $this->number('SELECT COUNT(*) FROM online_advance_run'));
        self::assertSame(1, $this->number('SELECT COUNT(*) FROM competition_participant_round WHERE participant_id = :id AND round_id = :round AND team_id IS NULL', ['id' => self::NORA, 'round' => $pairs]));
        self::assertSame(0, $this->number('SELECT COUNT(*) FROM competition_team WHERE round_id = :round', ['round' => $pairs]));
        // ... and whose camera may be seen is asked again (AdvanceCameraOff)
        self::assertContains('online.people', $this->signals());
    }

    public function testWhoJoinsATeamIsNotItsCaptainAndTheTeamStillGetsOne(): void
    {
        $pairs = $this->pairRound();
        $alone = (string) OnlineVenueScene::enter($this->database, $pairs, [self::NORA], together: true);

        self::assertTrue($this->checkIn('Arthur Anonymous', [$pairs => ['Nora Notoken']])->isIn());
        self::assertSame([self::ARTHUR, self::NORA], $this->membersOf($alone));
        self::assertFalse($this->captainOf($alone), 'Nora was there before');

        // The first phone that plays, here Nora's
        $claimed = $this->messageBus->dispatch(new ClaimOnlineTeamCaptain(OnlineVenueScene::COMPETITION, $pairs, self::NORA))->last(HandledStamp::class)?->getResult();
        self::assertTrue($claimed);
        self::assertSame(self::NORA, $this->captainOf($alone));
        // ... and Arthur's phone writes to the team's one entry
        $participant = self::getContainer()->get(CompetitionParticipantRepository::class)->get(self::ARTHUR);
        $entry = self::getContainer()->get(OnlineEntryResolver::class)->resolve($participant, $pairs);
        self::assertSame(self::NORA, $entry->entry->participant->id->toString());
    }

    /**
     * Their own name is clear: they are in, whatever there is about the partner - only an event with no place for them
     * alone keeps a new person waiting
     */
    public function testAPartnersUnclearNameDoesNotKeepThePersonAtTheDoor(): void
    {
        $pairs = $this->pairRound();

        $listed = $this->checkIn('Arthur Anonymous', [$pairs => ['Olivia Online']]);
        self::assertTrue($listed->isIn());
        self::assertNotNull($this->participant(self::ARTHUR)['checked_in_at']);
        self::assertTrue($this->checkIn('Quinn Newcomer', [$pairs => ['Olivia Online']])->isIn(), 'The individual round takes them alone');
        self::assertSame(0, $this->number('SELECT COUNT(*) FROM competition_team WHERE round_id = :round', ['round' => $pairs]));

        // Pairs only: somebody of the list has a place, a new person has none without the partner
        $this->database->executeStatement("UPDATE competition_round SET category = 'duo' WHERE id = :id", ['id' => OnlineVenueScene::SOLO]);
        self::getContainer()->get(EntityManagerInterface::class)->clear();
        self::assertTrue($this->checkIn('Nora Notoken', [$pairs => ['Olivia Online']])->isIn());
        self::assertFalse($this->checkIn('Rowan Newcomer', [$pairs => ['Olivia Online']])->isIn());
        self::assertSame(0, $this->people('Rowan Newcomer'));
    }

    public function testAHostTakesAnAccountHolderOnlyWhenTheySaySo(): void
    {
        $pairs = $this->pairRound();
        $outcome = $this->checkIn('Arthur', [$pairs => ['Olivia Online']]);
        self::assertFalse($outcome->isIn());

        self::assertSame(VenueAnswerRefusal::PartnerNotChosen, $this->answerRefusal($outcome->checkInId, self::ARTHUR));
        self::assertSame(0, $this->number('SELECT COUNT(*) FROM competition_team WHERE round_id = :round', ['round' => $pairs]));

        $this->answer($outcome->checkInId, self::ARTHUR, partners: [$pairs => [self::OLIVIA]]);
        self::assertSame([self::OLIVIA, self::ARTHUR], $this->membersOf($this->teamOf(self::ARTHUR, $pairs)));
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
     * @param list<string> $together
     */
    private function answer(string $requestId, null|string $participantId, array $partners = [], array $partnerNames = [], bool $withoutPartners = false, array $rounds = [], array $together = []): VenueCheckInAnswer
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
            together: $together,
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

    /**
     * @param array<string, list<string>> $partners
     * @param null|list<string> $rounds
     * @param list<string> $together
     */
    private function confirm(string $requestId, array $partners = [], bool $accept = true, null|array $rounds = null, array $together = []): VenueCheckInAnswer
    {
        $answer = $this->messageBus->dispatch(new ConfirmVenuePartners(OnlineVenueScene::COMPETITION, $requestId, $accept, $partners, roundIds: $rounds, together: $together))->last(HandledStamp::class)?->getResult();
        self::assertInstanceOf(VenueCheckInAnswer::class, $answer);

        return $answer;
    }

    /**
     * @param array<string, list<string>> $partners
     * @param null|list<string> $rounds
     */
    private function confirmRefusal(string $requestId, array $partners = [], null|array $rounds = null): null|VenueAnswerRefusal
    {
        try {
            $this->confirm($requestId, $partners, rounds: $rounds);
        } catch (HandlerFailedException $failed) {
            $previous = $failed->getPrevious();

            return $previous instanceof VenueAnswerRefused ? $previous->refusal : null;
        }

        return null;
    }

    /**
     * What the host has to read and confirm first
     *
     * @param array<string, list<string>> $partners
     * @param list<string> $read
     *
     * @return list<VenueTogetherQuestion>
     */
    private function together(string $requestId, array $partners, array $read = []): array
    {
        return $this->togetherOf(fn (): VenueCheckInAnswer => $this->confirm($requestId, $partners, together: $read));
    }

    /**
     * @param callable(): VenueCheckInAnswer $answer
     *
     * @return list<VenueTogetherQuestion>
     */
    private function togetherOf(callable $answer): array
    {
        try {
            $answer();
        } catch (HandlerFailedException $failed) {
            $previous = $failed->getPrevious();
            self::assertInstanceOf(VenueTogetherNotConfirmed::class, $previous);

            return $previous->questions;
        }

        self::fail('Made without a word about who plays already');
    }

    private function requestOf(string $typedName): string
    {
        $id = $this->database->fetchOne('SELECT id FROM online_check_in_request WHERE typed_name = :name', ['name' => $typedName]);
        self::assertIsString($id);

        return $id;
    }

    private function toConfirm(string $checkInId): mixed
    {
        return json_decode($this->column('partners_to_confirm', $checkInId), true);
    }

    /**
     * @return list<string> round ids
     */
    private function withNobodyYet(string $checkInId): array
    {
        return array_values(array_map(
            static fn (VenueTeam $team): string => $team->roundId,
            array_filter(VenueTeam::listFrom(json_decode($this->column('teams', $checkInId), true)), static fn (VenueTeam $team): bool => $team->later),
        ));
    }

    /**
     * The person's phone has played in the round
     */
    private function onlineEntry(string $participantId, string $roundId): void
    {
        $this->database->executeStatement(
            'INSERT INTO online_entry (id, entry_id, first_seen_at, review_status) SELECT :id, id, ' . TestClock::SQL_NOW . ", 'pending' FROM competition_participant_round WHERE participant_id = :participant AND round_id = :round",
            ['id' => Uuid::uuid7()->toString(), 'participant' => $participantId, 'round' => $roundId],
        );
    }

    private function makeCaptain(string $participantId, string $teamId): void
    {
        $this->database->executeStatement('UPDATE competition_team SET online_captain_round_id = (SELECT id FROM competition_participant_round WHERE team_id = :id AND participant_id = :participant) WHERE id = :id', ['id' => $teamId, 'participant' => $participantId]);
        self::getContainer()->get(EntityManagerInterface::class)->clear();
    }

    /**
     * Their Finished tap, so many seconds after the round's start
     */
    private function finished(string $participantId, string $roundId, int $seconds): void
    {
        $this->database->executeStatement(
            "INSERT INTO online_entry_event (id, online_entry_id, type, device_id, client_ms, received_at_ms, payload)
             SELECT :event, entry.id, 'finish.button', 'a-phone', moment.ms, moment.ms, '{}'
             FROM online_entry entry
             INNER JOIN competition_participant_round place ON place.id = entry.entry_id
             INNER JOIN competition_round round ON round.id = place.round_id
             CROSS JOIN LATERAL (SELECT (EXTRACT(EPOCH FROM round.stopwatch_started_at) + CAST(:seconds AS integer))::bigint * 1000 AS ms) moment
             WHERE place.participant_id = :participant AND place.round_id = :round",
            ['event' => Uuid::uuid7()->toString(), 'seconds' => $seconds, 'participant' => $participantId, 'round' => $roundId],
        );
    }

    /**
     * The host accepted what their phone recorded before the event; the pair plays on their row
     */
    private function solvedInAdvance(string $participantId, string $teamId): void
    {
        $roundId = $this->database->fetchOne('SELECT round_id FROM competition_team WHERE id = :id', ['id' => $teamId]);
        self::assertIsString($roundId);
        $this->onlineEntry($participantId, $roundId);
        $this->makeCaptain($participantId, $teamId);
        $this->database->executeStatement('UPDATE online_round SET advance_ever_allowed = true WHERE round_id = (SELECT round_id FROM competition_team WHERE id = :id)', ['id' => $teamId]);
        $this->database->executeStatement(
            "INSERT INTO online_advance_run (id, online_entry_id, status, code, code_made_at, created_at, started_at_ms)
             SELECT gen_uuid_v7(), entry.id, 'accepted', 'AB12', " . TestClock::SQL_NOW . ', ' . TestClock::SQL_NOW . ', 1000 FROM online_entry entry INNER JOIN competition_participant_round place ON place.id = entry.entry_id WHERE place.team_id = :id AND place.participant_id = :participant',
            ['id' => $teamId, 'participant' => $participantId],
        );
        self::getContainer()->get(EntityManagerInterface::class)->clear();
    }

    private function playerOf(string $participantId): string
    {
        $id = $this->participant($participantId)['player_id'];
        self::assertIsString($id);

        return $id;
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
