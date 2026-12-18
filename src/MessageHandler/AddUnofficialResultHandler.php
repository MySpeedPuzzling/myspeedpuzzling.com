<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\MessageHandler;

use Psr\Clock\ClockInterface;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Entity\RoundUnofficialResult;
use SpeedPuzzling\Web\Exceptions\UnofficialResultRefused;
use SpeedPuzzling\Web\Message\AddUnofficialResult;
use SpeedPuzzling\Web\Repository\CompetitionParticipantRepository;
use SpeedPuzzling\Web\Repository\CompetitionRoundRepository;
use SpeedPuzzling\Web\Repository\PlayerRepository;
use SpeedPuzzling\Web\Repository\RoundUnofficialResultRepository;
use SpeedPuzzling\Web\Services\UnofficialResults\UnofficialResultRules;
use SpeedPuzzling\Web\Value\UnofficialResultRefusal;
use SpeedPuzzling\Web\Value\UnofficialResultSource;
use SpeedPuzzling\Web\Value\UnofficialResultStatus;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * A host adds an unofficial result (docs/features/online-competitions/venue-parts.md §5) - accepted at once. Somebody
 * picked from the event's list brings their name (the organiser's) and their account; typed names are taken as typed.
 * The rules of UnofficialResultRules hold for a host too: one per person and round, and nobody who has an official
 * result or a finish in it - a host who wants that person ranked enters an official result on the desk instead. Every
 * check before the first write.
 */
#[AsMessageHandler]
readonly final class AddUnofficialResultHandler
{
    public function __construct(
        private CompetitionRoundRepository $roundRepository,
        private CompetitionParticipantRepository $participantRepository,
        private PlayerRepository $playerRepository,
        private RoundUnofficialResultRepository $repository,
        private UnofficialResultRules $rules,
        private ClockInterface $clock,
    ) {
    }

    /**
     * @throws UnofficialResultRefused
     */
    public function __invoke(AddUnofficialResult $message): void
    {
        $round = $this->roundRepository->get($message->roundId);
        $competitionId = $round->competition->id->toString();

        if ($competitionId !== strtolower($message->competitionId)) {
            throw new UnofficialResultRefused(UnofficialResultRefusal::Closed);
        }

        $participant = null;
        $names = $message->names;

        if ($message->participantId !== null) {
            $participant = $this->participantRepository->get($message->participantId);

            if ($participant->competition->id->toString() !== $competitionId || $participant->deletedAt !== null) {
                throw new UnofficialResultRefused(UnofficialResultRefusal::NameMissing);
            }

            // The participant's name first, a pair's / team's other names after
            $names = [$participant->name, ...$names];
        }

        $names = UnofficialResultRules::names($names, $round);
        UnofficialResultRules::checkResult($message->seconds, $message->piecesPlaced, $round);

        if (UnofficialResultRules::nameIsTaken($names, $this->repository->ofRound($round->id->toString()))) {
            throw new UnofficialResultRefused(UnofficialResultRefusal::AlreadySent);
        }

        $listed = $participant !== null ? [$participant->id->toString()] : [];

        foreach ($names as $name) {
            $listed = [...$listed, ...$this->rules->exactParticipants($competitionId, $name)];
        }

        if ($this->rules->anyTookPart($round->id->toString(), array_values(array_unique($listed)))) {
            throw new UnofficialResultRefused(UnofficialResultRefusal::HasResult);
        }

        if ($participant === null) {
            $exact = $this->rules->exactParticipants($competitionId, $names[0]);
            $participant = count($exact) === 1 ? $this->participantRepository->get($exact[0]) : null;
            $onTheList = $exact !== [];
            // A typed name never links the row to an account
            $player = null;
        } else {
            $onTheList = true;
            $player = $participant->player;
        }

        $now = $this->clock->now();
        $note = $message->note !== null ? trim($message->note) : '';

        $result = new RoundUnofficialResult(
            id: Uuid::fromString($message->resultId),
            competition: $round->competition,
            round: $round,
            participant: $participant,
            player: $player,
            names: $names,
            seconds: $message->seconds,
            piecesPlaced: $message->piecesPlaced,
            missingPieces: $message->seconds !== null && $message->missingPieces !== null && $message->missingPieces > 0 ? $message->missingPieces : null,
            note: $note !== '' ? mb_substr($note, 0, RoundUnofficialResult::MAX_NOTE_LENGTH) : null,
            photoPath: null,
            source: UnofficialResultSource::Host,
            status: UnofficialResultStatus::Waiting,
            onTheList: $onTheList,
            senderKeyHash: null,
            createdAt: $now,
            updatedAt: $now,
        );
        $result->accept($this->playerRepository->get($message->hostPlayerId), $now);
        $this->repository->save($result);
    }
}
