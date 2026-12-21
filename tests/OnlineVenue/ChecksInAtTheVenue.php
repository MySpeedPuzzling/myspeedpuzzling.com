<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\OnlineVenue;

use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Exceptions\VenueAnswerRefused;
use SpeedPuzzling\Web\Exceptions\VenueTogetherNotConfirmed;
use SpeedPuzzling\Web\Exceptions\VenueCheckInRefused;
use SpeedPuzzling\Web\Message\AnswerVenueCheckInRequest;
use SpeedPuzzling\Web\Message\CheckInToVenue;
use SpeedPuzzling\Web\Message\ConfirmVenuePartners;
use SpeedPuzzling\Web\Message\TakeBackVenueCheckIn;
use SpeedPuzzling\Web\Results\VenueTogetherQuestion;
use SpeedPuzzling\Web\Results\VenueCheckInAnswer;
use SpeedPuzzling\Web\Results\VenueCheckInOutcome;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\TestDouble\NullMercureHub;
use SpeedPuzzling\Web\Value\OnlineJoinMember;
use SpeedPuzzling\Web\Value\OnlineToken;
use SpeedPuzzling\Web\Value\VenueAnswerRefusal;
use SpeedPuzzling\Web\Value\VenueTeam;
use Symfony\Component\Messenger\Exception\HandlerFailedException;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\HandledStamp;

/**
 * A venue with a pair round, people who check in at it, a host who answers, and what came of it - for the test classes of
 * pairs and teams at check-in (docs/features/online-competitions/venue-parts.md §9)
 */
trait ChecksInAtTheVenue
{
    private MessageBusInterface $messageBus;
    private Connection $database;
    private string $venueId;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->messageBus = self::getContainer()->get(MessageBusInterface::class);
        $this->database = self::getContainer()->get(Connection::class);
        $this->venueId = OnlineVenueScene::build($this->database, $this->messageBus);
        // These classes are about partners who come by name and pairs a form makes, so new people too: the door that
        // takes them (the venue's door before its settings). What the Balanced and Most secure doors do with the same
        // forms: OnlineVenueDoorTest.
        // Checked 2026-12-21: under Balanced 39 of their 72 tests fail - by design, partners by name make no people there
        OnlineVenueScene::door($this->messageBus, OnlineVenueScene::anyoneWithThePasscode());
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
        OnlineVenueScene::plays($this->database, $participantId, $roundId);
    }

    private function makeCaptain(string $participantId, string $teamId): void
    {
        $this->database->executeStatement('UPDATE competition_team SET online_captain_round_id = (SELECT id FROM competition_participant_round WHERE team_id = :id AND participant_id = :participant) WHERE id = :id', ['id' => $teamId, 'participant' => $participantId]);
        self::getContainer()->get(EntityManagerInterface::class)->clear();
    }

    /**
     * The host accepted what their phone recorded before the event; the pair plays on their row
     */
    private function solvedInAdvance(string $participantId, string $teamId): void
    {
        $roundId = $this->database->fetchOne('SELECT round_id FROM competition_team WHERE id = :id', ['id' => $teamId]);
        self::assertIsString($roundId);
        OnlineVenueScene::solvedInAdvance($this->database, $participantId, $roundId, $teamId);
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
        $id = $this->database->fetchOne('SELECT id FROM competition_participant WHERE name = :name AND competition_id = :competition AND deleted_at IS NULL', ['name' => $name, 'competition' => OnlineVenueScene::COMPETITION]);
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
