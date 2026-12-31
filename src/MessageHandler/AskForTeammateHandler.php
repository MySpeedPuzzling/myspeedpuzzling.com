<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\MessageHandler;

use Psr\Clock\ClockInterface;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Entity\CompetitionParticipant;
use SpeedPuzzling\Web\Entity\CompetitionTeamWish;
use SpeedPuzzling\Web\Exceptions\TeammateWishRefused;
use SpeedPuzzling\Web\Message\AskForTeammate;
use SpeedPuzzling\Web\Query\GetPersonsTeams;
use SpeedPuzzling\Web\Repository\CompetitionParticipantRoundRepository;
use SpeedPuzzling\Web\Repository\CompetitionTeamRepository;
use SpeedPuzzling\Web\Repository\CompetitionTeamWishRepository;
use SpeedPuzzling\Web\Repository\PlayerRepository;
use SpeedPuzzling\Web\Results\PersonsTeam;
use SpeedPuzzling\Web\Services\RegistrationOwnQuestions;
use SpeedPuzzling\Web\Services\TeammateWishAsker;
use SpeedPuzzling\Web\Value\TeammateWishRefusal;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * Runs under the event's participants lock, as every change of its pairs and teams: two people asking for the last place, or the organisers
 * filling it meanwhile, are seen here. The person asked for is told nothing.
 */
#[AsMessageHandler]
readonly final class AskForTeammateHandler
{
    public function __construct(
        private TeammateWishAsker $asker,
        private GetPersonsTeams $getPersonsTeams,
        private RegistrationOwnQuestions $ownQuestions,
        private CompetitionTeamRepository $teamRepository,
        private CompetitionParticipantRoundRepository $participantRoundRepository,
        private CompetitionTeamWishRepository $wishRepository,
        private PlayerRepository $playerRepository,
        private ClockInterface $clock,
    ) {
    }

    /**
     * @throws TeammateWishRefused
     */
    public function __invoke(AskForTeammate $message): void
    {
        [$participant, $team] = $this->teamIn($message);
        $question = $this->ownQuestions->aboutTeamIn($participant->competition, $message->roundId);

        if ($question === null || $team->isNameOpen === false || $participant->competition->takesChangedRegistrationAnswers($this->clock->now()) === false) {
            throw new TeammateWishRefused(TeammateWishRefusal::Closed);
        }

        $person = $this->ownQuestions->readTeammate($participant->competition, $question, $message->name, $message->pickedPlayerId, $message->playerId);

        if ($person instanceof TeammateWishRefusal) {
            throw new TeammateWishRefused($person);
        }

        // Who was sent decides the answer, not whether the account may be kept: a block, a private profile or "This is not me" is never told
        // (nobody is picked by a personal link)
        $picked = $message->playerId === null || $message->pickedPlayerId === null ? null : strtolower($message->pickedPlayerId);
        $entity = $this->teamRepository->get($team->id);
        $members = [];

        foreach ($this->participantRoundRepository->findByTeam($entity) as $entry) {
            if ($entry->participant->isDeleted() === false) {
                $members[$entry->participant->id->toString()] = $entry->participant->player?->id->toString();
            }
        }

        if ($picked !== null && in_array($picked, $members, true)) {
            throw new TeammateWishRefused(TeammateWishRefusal::AlreadyIn);
        }

        $waiting = [];
        $asked = null;

        foreach ($this->wishRepository->ofTeam($entity) as $wish) {
            // Only their own: what the others of the pair or team asked for is a place asked for, and no answer may tell whom
            $isOwn = $wish->askedBy->id->equals($participant->id);
            $isAbout = $isOwn && $picked !== null && $wish->player?->id->toString() === $picked;

            if ($wish->declinedAt !== null) {
                if ($isAbout) {
                    throw new TeammateWishRefused(TeammateWishRefusal::Declined);
                }

                continue;
            }

            if ($wish->isOver($members)) {
                continue;
            }

            // The same name is the same person, unless two different accounts were picked
            $isSameName = mb_strtolower($wish->name) === mb_strtolower($person->name) && ($picked === null || $wish->player === null);

            if ($isAbout || ($isOwn && $isSameName && $asked === null)) {
                $asked = $wish;
            }

            $waiting[] = $wish;
        }

        if ($asked !== null) {
            // First only typed, now picked from the suggestions
            if ($person->playerId !== null) {
                $asked->isThem($this->playerRepository->get($person->playerId));
            }

            return;
        }

        $free = $team->partners - count($team->mates);

        if ($free <= count($waiting)) {
            throw new TeammateWishRefused($free <= 0 ? TeammateWishRefusal::Taken : TeammateWishRefusal::AllAskedFor);
        }

        $this->wishRepository->save(new CompetitionTeamWish(
            Uuid::uuid7(),
            $entity,
            $person->name,
            $person->playerId !== null ? $this->playerRepository->get($person->playerId) : null,
            $participant,
            $this->clock->now(),
        ));
    }

    /**
     * @return array{CompetitionParticipant, PersonsTeam}
     */
    private function teamIn(AskForTeammate $message): array
    {
        foreach ($this->asker->rows($message->competitionId, $message->playerId, $message->guestRegistrationId) as $participant) {
            $team = $this->getPersonsTeams->ofParticipant($message->competitionId, $participant->id->toString())[$message->roundId] ?? null;

            if ($team !== null) {
                return [$participant, $team];
            }
        }

        throw new TeammateWishRefused(TeammateWishRefusal::NotInTeam);
    }
}
