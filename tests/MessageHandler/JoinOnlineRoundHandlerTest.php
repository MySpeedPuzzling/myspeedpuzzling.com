<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\MessageHandler;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\ParameterType;
use Doctrine\ORM\EntityManagerInterface;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Exceptions\CompetitionJoinInviteNotAvailable;
use SpeedPuzzling\Web\Exceptions\OnlineJoinRefused;
use SpeedPuzzling\Web\MessageHandler\SendCompetitionJoinInviteEmailHandler;
use SpeedPuzzling\Web\MessageHandler\SendOnlineJoinLinkEmailHandler;
use SpeedPuzzling\Web\Message\AnswerCompetitionJoinInvite;
use SpeedPuzzling\Web\Message\ChangeCompetitionRegistrationSettings;
use SpeedPuzzling\Web\Message\ChangeOnlineRoundJoining;
use SpeedPuzzling\Web\Message\ChooseRegistrationRounds;
use SpeedPuzzling\Web\Message\DisableOnlineJoin;
use SpeedPuzzling\Web\Message\EnableOnlineJoin;
use SpeedPuzzling\Web\Message\EnableOnlineRound;
use SpeedPuzzling\Web\Message\GenerateOnlineTokens;
use SpeedPuzzling\Web\Message\JoinOnlineRound;
use SpeedPuzzling\Web\Message\RegenerateOnlineJoinLink;
use SpeedPuzzling\Web\Message\SendCompetitionJoinInviteEmail;
use SpeedPuzzling\Web\Message\SendOnlineJoinLinkEmail;
use SpeedPuzzling\Web\Query\CountCompetitionRegistrations;
use SpeedPuzzling\Web\Query\CountOnlineJoiners;
use SpeedPuzzling\Web\Query\GetOnlineLinks;
use SpeedPuzzling\Web\Query\GetOnlineTeamMembers;
use SpeedPuzzling\Web\Repository\OnlineRoundRepository;
use SpeedPuzzling\Web\Results\OnlineJoinOutcome;
use SpeedPuzzling\Web\Results\OnlineLinkRow;
use SpeedPuzzling\Web\Services\OnlineRounds\OnlineJoinCoPuzzlers;
use SpeedPuzzling\Web\Tests\DataFixtures\OnlineRoundsFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\TestClock;
use SpeedPuzzling\Web\Value\OnlineJoinCloses;
use SpeedPuzzling\Web\Value\OnlineJoinMember;
use SpeedPuzzling\Web\Value\OnlineJoinRefusal;
use SpeedPuzzling\Web\Value\RoundChoiceSettings;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Messenger\Exception\HandlerFailedException;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\HandledStamp;
use Symfony\Component\Messenger\Transport\InMemory\InMemoryTransport;

/**
 * Joining an online event through its join link (docs/features/online-competitions/join-link.md §3.4, D5-D7): the
 * organiser's switches, a guest and a signed-in player alone, a pair with a typed partner, a team with a picked
 * co-puzzler (a request, accepted or declined), the same browser in a second round, the waitlist, joining closed at
 * the start or after the round's end, a regenerated or switched-off link, and every refusal of the form.
 */
final class JoinOnlineRoundHandlerTest extends KernelTestCase
{
    private const string COMPETITION = OnlineRoundsFixture::COMPETITION_ONLINE_TEST_CUP;
    private const string SOLO = OnlineRoundsFixture::ROUND_ONLINE_SOLO;
    private const string PAIRS = '018d0050-0000-0000-0000-0000000c0001';
    private const string TEAMS = '018d0050-0000-0000-0000-0000000c0002';
    private const string OPEN_TEAMS = '018d0050-0000-0000-0000-0000000c0003';

    private MessageBusInterface $messageBus;
    private Connection $database;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->messageBus = self::getContainer()->get(MessageBusInterface::class);
        $this->database = self::getContainer()->get(Connection::class);
    }

    public function testEnablingGivesALinkAndOpensTheOnlineRoundsOnce(): void
    {
        $token = $this->enableJoin();

        self::assertSame(22, strlen($token));
        self::assertTrue($this->joinOpen(self::SOLO));

        // Idempotent: the same link
        $this->messageBus->dispatch(new EnableOnlineJoin(self::COMPETITION));
        self::assertSame($token, $this->token());

        // The organiser's own choice per round stays once one is open
        $this->messageBus->dispatch(new ChangeOnlineRoundJoining(self::COMPETITION, self::SOLO, false, OnlineJoinCloses::AtStart));
        $this->messageBus->dispatch(new EnableOnlineJoin(self::COMPETITION));
        self::assertFalse($this->joinOpen(self::SOLO));
    }

    public function testAGuestJoinsAloneAndGetsTheirLinkAndTheEmail(): void
    {
        $token = $this->enableJoin();

        $outcome = $this->join(new JoinOnlineRound(
            competitionId: self::COMPETITION,
            roundId: self::SOLO,
            joinToken: $token,
            playerId: null,
            joinerName: '  Anna Guest ',
            country: 'CZ',
            members: [],
            teamName: null,
            email: 'anna@example.com',
            knownParticipantToken: null,
        ));

        self::assertFalse($outcome->waitlisted);
        self::assertNotNull($outcome->onlineToken);
        $row = $this->participantRow($outcome->participantId);
        self::assertSame('Anna Guest', $row['name']);
        self::assertSame('join_link', $row['source']);
        self::assertNull($row['player_id']);
        self::assertSame('cz', $row['country']);
        self::assertSame('anna@example.com', $row['email']);
        self::assertSame($outcome->onlineToken, $row['online_token']);
        self::assertSame(1, $this->entries($outcome->participantId, self::SOLO));
        self::assertSame(1, self::getContainer()->get(CountOnlineJoiners::class)->of(self::COMPETITION));

        $mails = array_values(array_filter($this->asyncMessages(), static fn (object $message): bool => $message instanceof SendOnlineJoinLinkEmail));
        self::assertCount(1, $mails);

        // The e-mail itself: the personal link, the address given, transactional
        self::getContainer()->get(SendOnlineJoinLinkEmailHandler::class)($mails[0]);
        self::assertQueuedEmailCount(1);
        $email = self::getMailerMessage();
        self::assertNotNull($email);
        self::assertEmailAddressContains($email, 'To', 'anna@example.com');
        self::assertEmailHtmlBodyContains($email, '/compete/' . $outcome->onlineToken);
        self::assertEmailHeaderSame($email, 'X-Transport', 'transactional');
    }

    /**
     * A newcomer moves the live board of every online round of the event and its people (venue-parts.md §2): both are told
     * after the commit - the board's counts and rows, the names its rows are drawn with
     */
    public function testAJoinTellsTheLiveBoardsAndThePeopleOfTheEvent(): void
    {
        $token = $this->enableJoin();
        // Pages are open for a round around now
        $this->database->executeStatement("UPDATE competition_round SET starts_at = '2026-10-14 13:00:00' WHERE id = :id", ['id' => self::SOLO]);
        $this->resetHub();

        $this->join(new JoinOnlineRound(
            competitionId: self::COMPETITION,
            roundId: self::SOLO,
            joinToken: $token,
            playerId: null,
            joinerName: 'Nina Newcomer',
            country: null,
            members: [],
            teamName: null,
            email: null,
            knownParticipantToken: null,
        ));

        self::assertContains(['type' => 'online.board', 'roundId' => self::SOLO], $this->liveSignals('online.board'));
        // Solving now when the round runs: the lounge reads it again too - told once
        self::assertSame([['type' => 'online.venue', 'roundId' => self::SOLO]], $this->liveSignals('online.venue'));
    }

    public function testASignedInPlayerJoinsAsThemselves(): void
    {
        $token = $this->enableJoin();

        $outcome = $this->join($this->soloAs(PlayerFixture::PLAYER_WITH_FAVORITES, $token));

        $row = $this->participantRow($outcome->participantId);
        self::assertSame(PlayerFixture::PLAYER_WITH_FAVORITES, $row['player_id']);
        self::assertSame('self_joined', $row['source']);
        self::assertSame('join_link', $row['connected_via']);
        self::assertNotNull($row['online_token']);
        self::assertSame(1, self::getContainer()->get(CountOnlineJoiners::class)->of(self::COMPETITION));

        // Already in: refused, nothing more
        self::assertSame(OnlineJoinRefusal::AlreadyJoined, $this->refusalOf($this->soloAs(PlayerFixture::PLAYER_WITH_FAVORITES, $token)));
    }

    public function testThePlayerAlreadyOnTheListIsAlreadyIn(): void
    {
        $token = $this->enableJoin();

        // PLAYER_REGULAR is the fixture's connected participant, entered in the solo round
        self::assertSame(OnlineJoinRefusal::AlreadyJoined, $this->refusalOf($this->soloAs(PlayerFixture::PLAYER_REGULAR, $token)));
    }

    public function testAPairWithATypedPartnerGetsAClaimLinkForThem(): void
    {
        $this->addRound(self::PAIRS, 'duo', null);
        $token = $this->enableJoin();

        $outcome = $this->join($this->guestJoin($token, self::PAIRS, [new OnlineJoinMember('Bob Partner')], teamName: 'The Bs'));

        $team = $this->teamOf($outcome->participantId, self::PAIRS);
        self::assertSame('The Bs', $team['name']);
        // The joiner is the pair's online captain from the start (Stream B's captain rule)
        self::assertSame(
            $this->database->fetchOne('SELECT id FROM competition_participant_round WHERE participant_id = :participant AND round_id = :round', ['participant' => $outcome->participantId, 'round' => self::PAIRS]),
            $this->database->fetchOne('SELECT online_captain_round_id FROM competition_team WHERE id = :id', ['id' => $team['id']]),
        );
        $members = $this->membersOf($team['id']);
        self::assertCount(2, $members);
        $partners = array_values(array_filter($members, static fn (array $member): bool => $member['id'] !== $outcome->participantId));
        self::assertCount(1, $partners);
        $partner = $partners[0];
        self::assertSame('Bob Partner', $partner['name']);
        self::assertSame('join_link', $partner['source']);
        self::assertNotNull($partner['claim_token']);
        self::assertNull($partner['online_token']);

        // The compete page says only the captain's link opens it (not "any of you can open your own link")
        self::assertSame(
            [['name' => 'Anna Guest', 'hasLink' => true], ['name' => 'Bob Partner', 'hasLink' => false]],
            self::getContainer()->get(GetOnlineTeamMembers::class)->members($team['id']),
        );

        // Nothing that gives the missing links gives the partner one - not "Create the missing links", not turning on
        // online timing of another round: the pair keeps competing on the captain's link, its text stays
        $partnerId = $partner['id'];
        self::assertIsString($partnerId);
        $this->messageBus->dispatch(new GenerateOnlineTokens(self::COMPETITION));
        $this->messageBus->dispatch(new EnableOnlineRound(self::COMPETITION, self::SOLO, PlayerFixture::PLAYER_ADMIN));
        self::assertNull($this->participantRow($partnerId)['online_token']);
        self::assertSame(
            [['name' => 'Anna Guest', 'hasLink' => true], ['name' => 'Bob Partner', 'hasLink' => false]],
            self::getContainer()->get(GetOnlineTeamMembers::class)->members($team['id']),
        );

        // The links page shows the partner on the captain's link, missing nothing
        $rows = self::getContainer()->get(GetOnlineLinks::class)->ofCompetition(self::COMPETITION, null);
        $partnerRow = array_values(array_filter($rows, static fn (OnlineLinkRow $row): bool => $row->participantId === $partnerId))[0] ?? null;
        self::assertNotNull($partnerRow);
        self::assertTrue($partnerRow->joinLinkPartner);
        self::assertFalse($partnerRow->lacksLink());
        $captainRow = array_values(array_filter($rows, static fn (OnlineLinkRow $row): bool => $row->participantId === $outcome->participantId))[0] ?? null;
        self::assertNotNull($captainRow);
        self::assertFalse($captainRow->joinLinkPartner);
    }

    public function testAPairNeedsItsPartner(): void
    {
        $this->addRound(self::PAIRS, 'duo', null);
        $token = $this->enableJoin();

        self::assertSame(OnlineJoinRefusal::TooFewMembers, $this->refusalOf($this->guestJoin($token, self::PAIRS, [])));
        self::assertSame(OnlineJoinRefusal::TooManyMembers, $this->refusalOf($this->guestJoin($token, self::PAIRS, [new OnlineJoinMember('A'), new OnlineJoinMember('B')])));
    }

    public function testATeamOfFourWithAPickedCoPuzzlerSendsARequestThatCanBeAccepted(): void
    {
        $this->addRound(self::TEAMS, 'team', 4);
        $this->seedCoPuzzlers(PlayerFixture::PLAYER_WITH_FAVORITES, PlayerFixture::PLAYER_WITH_STRIPE);
        $token = $this->enableJoin();

        $outcome = $this->join(new JoinOnlineRound(
            competitionId: self::COMPETITION,
            roundId: self::TEAMS,
            joinToken: $token,
            playerId: PlayerFixture::PLAYER_WITH_FAVORITES,
            joinerName: null,
            country: null,
            members: [
                new OnlineJoinMember('Sarah', PlayerFixture::PLAYER_WITH_STRIPE),
                new OnlineJoinMember('Typed Teammate'),
                new OnlineJoinMember('Third Teammate'),
            ],
            teamName: null,
            email: null,
            knownParticipantToken: null,
        ));

        $team = $this->teamOf($outcome->participantId, self::TEAMS);
        self::assertCount(4, $this->membersOf($team['id']));

        $invite = $this->database->fetchAssociative(
            'SELECT invite.id, entry.participant_id FROM competition_join_invite invite INNER JOIN competition_participant_round entry ON entry.id = invite.participant_round_id WHERE invite.invited_player_id = :player',
            ['player' => PlayerFixture::PLAYER_WITH_STRIPE],
        );
        self::assertIsArray($invite);
        // Nothing linked before the answer
        self::assertNull($this->participantRow(self::toStr($invite['participant_id']))['player_id']);
        self::assertSame(1, self::toInt($this->database->fetchOne(
            "SELECT COUNT(*) FROM notification WHERE player_id = :player AND type = 'CompetitionJoinInvited' AND actor_player_id = :actor",
            ['player' => PlayerFixture::PLAYER_WITH_STRIPE, 'actor' => PlayerFixture::PLAYER_WITH_FAVORITES],
        )));
        $inviteMails = array_values(array_filter($this->asyncMessages(), static fn (object $message): bool => $message instanceof SendCompetitionJoinInviteEmail));
        self::assertCount(1, $inviteMails);
        self::getContainer()->get(SendCompetitionJoinInviteEmailHandler::class)($inviteMails[0]);
        self::assertQueuedEmailCount(1);
        $email = self::getMailerMessage();
        self::assertNotNull($email);
        self::assertEmailHtmlBodyContains($email, '/team-invite/' . self::toStr($invite['participant_id']));
        self::assertEmailHeaderSame($email, 'X-Transport', 'notifications');

        $this->messageBus->dispatch(new AnswerCompetitionJoinInvite(self::COMPETITION, self::toStr($invite['id']), PlayerFixture::PLAYER_WITH_STRIPE, true));

        $member = $this->participantRow(self::toStr($invite['participant_id']));
        self::assertSame(PlayerFixture::PLAYER_WITH_STRIPE, $member['player_id']);
        self::assertSame('join_invite', $member['connected_via']);

        // Answered: no second answer
        try {
            $this->messageBus->dispatch(new AnswerCompetitionJoinInvite(self::COMPETITION, self::toStr($invite['id']), PlayerFixture::PLAYER_WITH_STRIPE, false));
            self::fail('An answered request must not be answered again.');
        } catch (HandlerFailedException $failed) {
            self::assertInstanceOf(CompetitionJoinInviteNotAvailable::class, $failed->getPrevious());
        }
    }

    public function testADeclinedRequestLeavesTheName(): void
    {
        $this->addRound(self::PAIRS, 'duo', null);
        $this->seedCoPuzzlers(PlayerFixture::PLAYER_WITH_FAVORITES, PlayerFixture::PLAYER_WITH_STRIPE);
        $token = $this->enableJoin();

        $this->join($this->pickAs(PlayerFixture::PLAYER_WITH_FAVORITES, $token, self::PAIRS, PlayerFixture::PLAYER_WITH_STRIPE));
        $inviteId = self::toStr($this->database->fetchOne('SELECT id FROM competition_join_invite WHERE invited_player_id = :player', ['player' => PlayerFixture::PLAYER_WITH_STRIPE]));

        $this->messageBus->dispatch(new AnswerCompetitionJoinInvite(self::COMPETITION, $inviteId, PlayerFixture::PLAYER_WITH_STRIPE, false));

        self::assertSame('declined', $this->database->fetchOne('SELECT answer FROM competition_join_invite WHERE id = :id', ['id' => $inviteId]));
        self::assertSame(0, self::toInt($this->database->fetchOne(
            "SELECT COUNT(*) FROM competition_participant WHERE competition_id = :competition AND player_id = :player",
            ['competition' => self::COMPETITION, 'player' => PlayerFixture::PLAYER_WITH_STRIPE],
        )));
    }

    /**
     * Security review: a pick already entered in the round is never asked - accepting could only double-enter them or
     * take them out of their own entry
     */
    public function testAPickAlreadyEnteredInTheRoundIsRefused(): void
    {
        $this->addRound(self::PAIRS, 'duo', null);
        $this->seedCoPuzzlers(PlayerFixture::PLAYER_WITH_FAVORITES, PlayerFixture::PLAYER_WITH_STRIPE);
        $token = $this->enableJoin();
        $this->join(new JoinOnlineRound(self::COMPETITION, self::PAIRS, $token, PlayerFixture::PLAYER_WITH_STRIPE, null, null, [new OnlineJoinMember('Carl')], null, null, null));

        self::assertSame(OnlineJoinRefusal::PickAlreadyIn, $this->refusalOf($this->pickAs(PlayerFixture::PLAYER_WITH_FAVORITES, $token, self::PAIRS, PlayerFixture::PLAYER_WITH_STRIPE)));
        self::assertSame(0, self::toInt($this->database->fetchOne('SELECT COUNT(*) FROM competition_join_invite WHERE invited_player_id = :player', ['player' => PlayerFixture::PLAYER_WITH_STRIPE])));
    }

    /**
     * Security review: picked first, then joined the same round as a captain themselves - accepting is refused
     * ("already in this round") and their own row, entry, team and link stay as they were
     */
    public function testAcceptingIsRefusedWhileThePlayerIsInTheRoundAndTheirTeamStays(): void
    {
        $this->addRound(self::PAIRS, 'duo', null);
        $this->seedCoPuzzlers(PlayerFixture::PLAYER_WITH_FAVORITES, PlayerFixture::PLAYER_WITH_STRIPE);
        $token = $this->enableJoin();
        $this->join($this->pickAs(PlayerFixture::PLAYER_WITH_FAVORITES, $token, self::PAIRS, PlayerFixture::PLAYER_WITH_STRIPE));
        $inviteId = self::toStr($this->database->fetchOne('SELECT id FROM competition_join_invite WHERE invited_player_id = :player', ['player' => PlayerFixture::PLAYER_WITH_STRIPE]));
        $own = $this->join(new JoinOnlineRound(self::COMPETITION, self::PAIRS, $token, PlayerFixture::PLAYER_WITH_STRIPE, null, null, [new OnlineJoinMember('Carl')], null, null, null));
        $team = $this->teamOf($own->participantId, self::PAIRS);

        try {
            $this->messageBus->dispatch(new AnswerCompetitionJoinInvite(self::COMPETITION, $inviteId, PlayerFixture::PLAYER_WITH_STRIPE, true));
            self::fail('Accepting was expected to be refused.');
        } catch (HandlerFailedException $failed) {
            $refused = $failed->getPrevious();
            self::assertInstanceOf(CompetitionJoinInviteNotAvailable::class, $refused);
            self::assertTrue($refused->alreadyInRound);
        }

        self::getContainer()->get(EntityManagerInterface::class)->clear();
        $row = $this->participantRow($own->participantId);
        self::assertNull($row['deleted_at']);
        self::assertSame(PlayerFixture::PLAYER_WITH_STRIPE, $row['player_id']);
        self::assertSame($own->onlineToken, $row['online_token']);
        self::assertSame(1, $this->entries($own->participantId, self::PAIRS));
        self::assertSame(
            $this->database->fetchOne('SELECT id FROM competition_participant_round WHERE participant_id = :participant AND round_id = :round', ['participant' => $own->participantId, 'round' => self::PAIRS]),
            $this->database->fetchOne('SELECT online_captain_round_id FROM competition_team WHERE id = :id', ['id' => $team['id']]),
        );
        self::assertNull($this->database->fetchOne('SELECT answer FROM competition_join_invite WHERE id = :id', ['id' => $inviteId]));
    }

    /**
     * Security review: accepting releases the player's other rows at the event, but a row entered in another round and
     * holding a personal link is only unlinked - never removed with its entry and link
     */
    public function testAcceptingNeverRemovesARowEnteredInAnotherRound(): void
    {
        $this->addRound(self::PAIRS, 'duo', null);
        $this->seedCoPuzzlers(PlayerFixture::PLAYER_WITH_FAVORITES, PlayerFixture::PLAYER_WITH_STRIPE);
        $token = $this->enableJoin();
        $solo = $this->join($this->soloAs(PlayerFixture::PLAYER_WITH_STRIPE, $token));
        self::assertSame('self_joined', $this->participantRow($solo->participantId)['source']);
        $this->join($this->pickAs(PlayerFixture::PLAYER_WITH_FAVORITES, $token, self::PAIRS, PlayerFixture::PLAYER_WITH_STRIPE));
        $inviteId = self::toStr($this->database->fetchOne('SELECT id FROM competition_join_invite WHERE invited_player_id = :player', ['player' => PlayerFixture::PLAYER_WITH_STRIPE]));

        $this->messageBus->dispatch(new AnswerCompetitionJoinInvite(self::COMPETITION, $inviteId, PlayerFixture::PLAYER_WITH_STRIPE, true));

        self::assertSame('accepted', $this->database->fetchOne('SELECT answer FROM competition_join_invite WHERE id = :id', ['id' => $inviteId]));
        $row = $this->participantRow($solo->participantId);
        self::assertNull($row['deleted_at'], 'A row entered in a round was removed.');
        self::assertNotNull($row['online_token']);
        self::assertSame(1, $this->entries($solo->participantId, self::SOLO));
    }

    /**
     * Security review: the browser's token of a row linked to a player never joins as them - a guest is a new row
     */
    public function testAGuestNeverJoinsAsThePlayerWhoseLinkTheBrowserHolds(): void
    {
        $this->addRound(self::PAIRS, 'duo', null);
        $token = $this->enableJoin();
        $player = $this->join($this->soloAs(PlayerFixture::PLAYER_WITH_FAVORITES, $token));
        self::assertNotNull($player->onlineToken);

        $guest = $this->join(new JoinOnlineRound(self::COMPETITION, self::PAIRS, $token, null, 'Somebody Else', null, [new OnlineJoinMember('Partner')], null, null, $player->onlineToken));

        self::assertNotSame($player->participantId, $guest->participantId);
        self::assertSame(0, $this->entries($player->participantId, self::PAIRS));
    }

    public function testAPlayerWhoWasNotOfferedCannotBePicked(): void
    {
        $this->addRound(self::PAIRS, 'duo', null);
        $token = $this->enableJoin();

        // No pair/team history between the two
        self::assertSame(OnlineJoinRefusal::PickNotOffered, $this->refusalOf($this->pickAs(PlayerFixture::PLAYER_WITH_FAVORITES, $token, self::PAIRS, PlayerFixture::PLAYER_WITH_STRIPE)));
    }

    public function testAPlayerWhoBlocksTheJoinerIsNeitherOfferedNorAsked(): void
    {
        $this->addRound(self::PAIRS, 'duo', null);
        $this->seedCoPuzzlers(PlayerFixture::PLAYER_WITH_FAVORITES, PlayerFixture::PLAYER_WITH_STRIPE);
        $this->database->executeStatement(
            "INSERT INTO user_block (id, blocker_id, blocked_id, blocked_at, source) VALUES (:id, :blocker, :blocked, " . TestClock::SQL_NOW . ", 'self')",
            ['id' => Uuid::uuid7()->toString(), 'blocker' => PlayerFixture::PLAYER_WITH_STRIPE, 'blocked' => PlayerFixture::PLAYER_WITH_FAVORITES],
        );
        $token = $this->enableJoin();

        // The picker never offers them (blocked either way) - a forged pick is refused like any pick not offered
        self::assertArrayNotHasKey(PlayerFixture::PLAYER_WITH_STRIPE, self::getContainer()->get(OnlineJoinCoPuzzlers::class)->offeredTo(PlayerFixture::PLAYER_WITH_FAVORITES));
        self::assertSame(OnlineJoinRefusal::PickNotOffered, $this->refusalOf($this->pickAs(PlayerFixture::PLAYER_WITH_FAVORITES, $token, self::PAIRS, PlayerFixture::PLAYER_WITH_STRIPE)));

        self::assertSame(0, self::toInt($this->database->fetchOne('SELECT COUNT(*) FROM competition_join_invite WHERE invited_player_id = :player', ['player' => PlayerFixture::PLAYER_WITH_STRIPE])));
        self::assertSame(0, self::toInt($this->database->fetchOne("SELECT COUNT(*) FROM notification WHERE player_id = :player AND type = 'CompetitionJoinInvited'", ['player' => PlayerFixture::PLAYER_WITH_STRIPE])));
    }

    public function testATeamWithoutASetSizeTakesUpToTwentyPeople(): void
    {
        $this->addRound(self::OPEN_TEAMS, 'team', null);
        $token = $this->enableJoin();

        $nineteen = array_map(static fn (int $i): OnlineJoinMember => new OnlineJoinMember('Teammate ' . $i), range(1, 19));
        $outcome = $this->join($this->guestJoin($token, self::OPEN_TEAMS, $nineteen));
        self::assertCount(20, $this->membersOf($this->teamOf($outcome->participantId, self::OPEN_TEAMS)['id']));

        $twenty = [...$nineteen, new OnlineJoinMember('One too many')];
        self::assertSame(OnlineJoinRefusal::TooManyMembers, $this->refusalOf($this->guestJoin($token, self::OPEN_TEAMS, $twenty, name: 'Other Guest')));
    }

    public function testTheSameBrowserJoinsASecondRoundAsTheSameParticipant(): void
    {
        $this->addRound(self::PAIRS, 'duo', null);
        $token = $this->enableJoin();

        $first = $this->join($this->guestJoin($token, self::SOLO, []));
        $second = $this->join(new JoinOnlineRound(
            competitionId: self::COMPETITION,
            roundId: self::PAIRS,
            joinToken: $token,
            playerId: null,
            joinerName: 'Anna Guest',
            country: null,
            members: [new OnlineJoinMember('Bob')],
            teamName: null,
            email: null,
            knownParticipantToken: $first->onlineToken,
        ));

        self::assertSame($first->participantId, $second->participantId);
        self::assertSame($first->onlineToken, $second->onlineToken);

        // The same browser in the same round again
        $again = new JoinOnlineRound(self::COMPETITION, self::SOLO, $token, null, 'Anna Guest', null, [], null, null, $first->onlineToken);
        self::assertSame(OnlineJoinRefusal::AlreadyJoined, $this->refusalOf($again));
    }

    public function testAFullEventPutsTheJoinerOnTheWaitlistWithoutALink(): void
    {
        $token = $this->enableJoin();
        $taken = self::getContainer()->get(CountCompetitionRegistrations::class)->of(self::COMPETITION)->spotsTaken;
        $this->database->executeStatement(
            'UPDATE competition SET registration_managed = true, capacity = :capacity WHERE id = :id',
            ['capacity' => $taken + 1, 'id' => self::COMPETITION],
            ['capacity' => ParameterType::INTEGER],
        );
        // The event as the database has it now (the switch-on loaded it)
        self::getContainer()->get(EntityManagerInterface::class)->clear();

        $going = $this->join($this->guestJoin($token, self::SOLO, [], name: 'First'));
        $waiting = $this->join($this->guestJoin($token, self::SOLO, [], name: 'Second'));

        self::assertFalse($going->waitlisted);
        self::assertNotNull($going->onlineToken);
        self::assertTrue($waiting->waitlisted);
        self::assertNull($waiting->onlineToken);
        self::assertNull($this->participantRow($waiting->participantId)['online_token']);
    }

    /**
     * People choose their rounds (registration.md "Per round"): the link is no way around the event's limit or its waitlist
     */
    public function testWhoeverWaitsForAFullEventGetsNoPlaceByTheLink(): void
    {
        $token = $this->enableJoin();
        $taken = self::getContainer()->get(CountCompetitionRegistrations::class)->of(self::COMPETITION)->spotsTaken;
        $this->database->executeStatement('UPDATE competition SET is_draft = false, approved_at = ' . TestClock::SQL_NOW . ' WHERE id = :id', ['id' => self::COMPETITION]);
        self::getContainer()->get(EntityManagerInterface::class)->clear();
        $this->limitByRounds($taken);
        $this->messageBus->dispatch(new ChooseRegistrationRounds(self::COMPETITION, PlayerFixture::PLAYER_WITH_FAVORITES, [self::SOLO]));

        self::assertSame(OnlineJoinRefusal::RoundFull, $this->refusalOf($this->soloAs(PlayerFixture::PLAYER_WITH_FAVORITES, $token)));

        // A spot got free: it is not for somebody new, but the one who waits may take it
        $this->limitByRounds($taken + 1);
        self::assertSame(OnlineJoinRefusal::RoundFull, $this->refusalOf($this->guestJoin($token, self::SOLO, [])));
        self::assertFalse($this->join($this->soloAs(PlayerFixture::PLAYER_WITH_FAVORITES, $token))->waitlisted);
    }

    private function limitByRounds(int $capacity): void
    {
        $this->messageBus->dispatch(new ChangeCompetitionRegistrationSettings(
            competitionId: self::COMPETITION,
            registrationManaged: true,
            capacity: $capacity,
            registrationOpensAt: null,
            registrationClosesAt: null,
            timezone: 'Europe/Prague',
            entryFeeText: null,
            paymentInstructions: null,
            roundChoice: new RoundChoiceSettings(true),
        ));
    }

    public function testJoiningClosesAtTheStart(): void
    {
        $token = $this->enableJoin();
        $this->startSoloRound();

        self::assertSame(OnlineJoinRefusal::JoiningClosed, $this->refusalOf($this->guestJoin($token, self::SOLO, [])));
    }

    public function testRoundEndKeepsJoiningOpenWhileTheRoundRuns(): void
    {
        $token = $this->enableJoin();
        $this->messageBus->dispatch(new ChangeOnlineRoundJoining(self::COMPETITION, self::SOLO, true, OnlineJoinCloses::RoundEnd));
        $this->startSoloRound();

        $outcome = $this->join($this->guestJoin($token, self::SOLO, []));
        self::assertNotNull($outcome->onlineToken);
    }

    public function testAClosedRoundIsNotOffered(): void
    {
        $token = $this->enableJoin();
        $this->messageBus->dispatch(new ChangeOnlineRoundJoining(self::COMPETITION, self::SOLO, false, OnlineJoinCloses::AtStart));

        self::assertSame(OnlineJoinRefusal::RoundNotOpen, $this->refusalOf($this->guestJoin($token, self::SOLO, [])));
    }

    public function testARegeneratedOrSwitchedOffLinkStopsWorking(): void
    {
        $old = $this->enableJoin();
        $this->messageBus->dispatch(new RegenerateOnlineJoinLink(self::COMPETITION));
        $new = $this->token();

        self::assertNotSame($old, $new);
        self::assertSame(OnlineJoinRefusal::LinkOff, $this->refusalOf($this->guestJoin($old, self::SOLO, [])));
        $this->join($this->guestJoin($new, self::SOLO, []));

        $this->messageBus->dispatch(new DisableOnlineJoin(self::COMPETITION));
        self::assertSame('', $this->token());
        self::assertSame(OnlineJoinRefusal::LinkOff, $this->refusalOf($this->guestJoin($new, self::SOLO, [], name: 'Late')));
    }

    public function testTheFormsMistakes(): void
    {
        $token = $this->enableJoin();

        self::assertSame(OnlineJoinRefusal::NameMissing, $this->refusalOf($this->guestJoin($token, self::SOLO, [], name: '   ')));
        self::assertSame(OnlineJoinRefusal::NameTooLong, $this->refusalOf($this->guestJoin($token, self::SOLO, [], name: str_repeat('a', 256))));
        self::assertSame(OnlineJoinRefusal::EmailInvalid, $this->refusalOf(new JoinOnlineRound(self::COMPETITION, self::SOLO, $token, null, 'Anna', null, [], null, 'not an address', null)));
    }

    private function enableJoin(): string
    {
        $this->messageBus->dispatch(new EnableOnlineJoin(self::COMPETITION));

        return $this->token();
    }

    private function token(): string
    {
        $token = $this->database->fetchOne('SELECT online_join_token FROM competition WHERE id = :id', ['id' => self::COMPETITION]);

        return is_string($token) ? $token : '';
    }

    private function joinOpen(string $roundId): bool
    {
        return (bool) $this->database->fetchOne('SELECT join_open FROM online_round WHERE round_id = :round', ['round' => $roundId]);
    }

    private function addRound(string $roundId, string $category, null|int $teamSize): void
    {
        $this->database->executeStatement(
            "INSERT INTO competition_round (id, competition_id, name, minutes_limit, starts_at, slug, category, team_size)
             VALUES (:id, :competition, :name, 60, " . TestClock::SQL_NOW . " + INTERVAL '30 days', :slug, :category, :teamSize)",
            ['id' => $roundId, 'competition' => self::COMPETITION, 'name' => ucfirst($category) . ' round', 'slug' => $category . '-' . substr($roundId, -4), 'category' => $category, 'teamSize' => $teamSize],
            ['teamSize' => $teamSize === null ? ParameterType::NULL : ParameterType::INTEGER],
        );
        $this->messageBus->dispatch(new EnableOnlineRound(self::COMPETITION, $roundId, PlayerFixture::PLAYER_ADMIN));
    }

    private function seedCoPuzzlers(string $playerA, string $playerB): void
    {
        $teamId = Uuid::uuid7()->toString();
        $this->database->executeStatement(
            'INSERT INTO puzzling_team (id, composition_key, size, created_at, name) VALUES (:id, :key, 2, ' . TestClock::SQL_NOW . ", 'Old pair')",
            ['id' => $teamId, 'key' => sha1($teamId)],
        );

        foreach ([$playerA, $playerB] as $position => $playerId) {
            $this->database->executeStatement(
                'INSERT INTO puzzling_team_member (id, team_id, member_key, player_id, guest_name, position) VALUES (:id, :team, :key, :player, NULL, :position)',
                ['id' => Uuid::uuid7()->toString(), 'team' => $teamId, 'key' => $playerId, 'player' => $playerId, 'position' => $position],
                ['position' => ParameterType::INTEGER],
            );
        }
    }

    private function startSoloRound(): void
    {
        $onlineRound = self::getContainer()->get(OnlineRoundRepository::class)->get(OnlineRoundsFixture::ONLINE_ROUND_SOLO);
        $onlineRound->round->startStopwatch(TestClock::now()->modify('-1 minute'), true);
        self::getContainer()->get(EntityManagerInterface::class)->flush();
    }

    /**
     * @param list<OnlineJoinMember> $members
     */
    private function guestJoin(string $token, string $roundId, array $members, string $name = 'Anna Guest', null|string $teamName = null): JoinOnlineRound
    {
        return new JoinOnlineRound(self::COMPETITION, $roundId, $token, null, $name, null, $members, $teamName, null, null);
    }

    private function soloAs(string $playerId, string $token): JoinOnlineRound
    {
        return new JoinOnlineRound(self::COMPETITION, self::SOLO, $token, $playerId, null, null, [], null, null, null);
    }

    private function pickAs(string $playerId, string $token, string $roundId, string $pickedId): JoinOnlineRound
    {
        return new JoinOnlineRound(self::COMPETITION, $roundId, $token, $playerId, null, null, [new OnlineJoinMember('Picked', $pickedId)], null, null, null);
    }

    private function join(JoinOnlineRound $message): OnlineJoinOutcome
    {
        $outcome = $this->messageBus->dispatch($message)->last(HandledStamp::class)?->getResult();
        self::assertInstanceOf(OnlineJoinOutcome::class, $outcome);

        return $outcome;
    }

    private function refusalOf(JoinOnlineRound $message): OnlineJoinRefusal
    {
        try {
            $this->messageBus->dispatch($message);
        } catch (HandlerFailedException $failed) {
            $refused = $failed->getPrevious();
            self::assertInstanceOf(OnlineJoinRefused::class, $refused);

            return $refused->refusal;
        }

        self::fail('The join was expected to be refused.');
    }

    /**
     * @return array<string, mixed>
     */
    private function participantRow(string $participantId): array
    {
        $row = $this->database->fetchAssociative('SELECT * FROM competition_participant WHERE id = :id', ['id' => $participantId]);
        self::assertIsArray($row);

        return $row;
    }

    private function entries(string $participantId, string $roundId): int
    {
        return self::toInt($this->database->fetchOne(
            'SELECT COUNT(*) FROM competition_participant_round WHERE participant_id = :participant AND round_id = :round',
            ['participant' => $participantId, 'round' => $roundId],
        ));
    }

    /**
     * @return array{id: string, name: null|string}
     */
    private function teamOf(string $participantId, string $roundId): array
    {
        $row = $this->database->fetchAssociative(
            'SELECT team.id, team.name FROM competition_participant_round entry INNER JOIN competition_team team ON team.id = entry.team_id WHERE entry.participant_id = :participant AND entry.round_id = :round',
            ['participant' => $participantId, 'round' => $roundId],
        );
        self::assertIsArray($row);

        return ['id' => self::toStr($row['id']), 'name' => is_string($row['name']) ? $row['name'] : null];
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function membersOf(string $teamId): array
    {
        return $this->database->fetchAllAssociative(
            'SELECT cp.* FROM competition_participant_round entry INNER JOIN competition_participant cp ON cp.id = entry.participant_id WHERE entry.team_id = :team',
            ['team' => $teamId],
        );
    }

    /**
     * @return list<object>
     */
    private function asyncMessages(): array
    {
        $transport = self::getContainer()->get('messenger.transport.async');
        self::assertInstanceOf(InMemoryTransport::class, $transport);

        return array_values(array_map(static fn ($envelope): object => $envelope->getMessage(), $transport->getSent()));
    }

    private static function toInt(mixed $value): int
    {
        self::assertTrue(is_int($value) || (is_string($value) && is_numeric($value)));

        return (int) $value;
    }

    private static function toStr(mixed $value): string
    {
        self::assertIsString($value);

        return $value;
    }

    /**
     * The data of the `online.board` / `online.people` signals published since the hub's last reset
     *
     * @return list<array<string, mixed>>
     */
    private function liveSignals(string $type): array
    {
        $hub = self::getContainer()->get(\SpeedPuzzling\Web\Tests\TestDouble\NullMercureHub::class); // @phpstan-ignore symfonyContainer.serviceNotFound
        self::assertInstanceOf(\SpeedPuzzling\Web\Tests\TestDouble\NullMercureHub::class, $hub);
        $signals = [];

        foreach ($hub->getPublishedUpdates() as $update) {
            $data = json_decode($update->getData(), true);

            if (is_array($data) && ($data['type'] ?? null) === $type) {
                /** @var array<string, mixed> $data */
                $signals[] = $data;
            }
        }

        return $signals;
    }

    private function resetHub(): void
    {
        $hub = self::getContainer()->get(\SpeedPuzzling\Web\Tests\TestDouble\NullMercureHub::class); // @phpstan-ignore symfonyContainer.serviceNotFound
        self::assertInstanceOf(\SpeedPuzzling\Web\Tests\TestDouble\NullMercureHub::class, $hub);
        $hub->reset();
    }
}
