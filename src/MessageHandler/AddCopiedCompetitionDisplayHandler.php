<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\MessageHandler;

use Psr\Clock\ClockInterface;
use SpeedPuzzling\Web\Entity\CompetitionDisplay;
use SpeedPuzzling\Web\Exceptions\CompetitionDisplayLimitReached;
use SpeedPuzzling\Web\Exceptions\CompetitionDisplayNotFound;
use SpeedPuzzling\Web\Message\AddCopiedCompetitionDisplay;
use SpeedPuzzling\Web\Repository\CompetitionDisplayRepository;
use SpeedPuzzling\Web\Repository\CompetitionRepository;
use SpeedPuzzling\Web\Repository\PlayerRepository;
use SpeedPuzzling\Web\Services\CompetitionToolkit\DisplayDesignSanitizer;
use SpeedPuzzling\Web\Value\OnlineToken;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

#[AsMessageHandler]
readonly final class AddCopiedCompetitionDisplayHandler
{
    public function __construct(
        private CompetitionRepository $competitionRepository,
        private CompetitionDisplayRepository $displayRepository,
        private PlayerRepository $playerRepository,
        private ClockInterface $clock,
    ) {
    }

    /**
     * @return bool false = a display of this id is in the event already (the form was sent twice)
     * @throws CompetitionDisplayNotFound the id is another event's
     * @throws CompetitionDisplayLimitReached
     */
    public function __invoke(AddCopiedCompetitionDisplay $message): bool
    {
        $competition = $this->competitionRepository->get($message->competitionId);
        $existing = $this->displayRepository->find($message->displayId->toString());

        if ($existing !== null) {
            return $existing->competition->id->equals($competition->id) ? false : throw new CompetitionDisplayNotFound();
        }

        $displays = $this->displayRepository->ofCompetition($competition);

        if (count($displays) >= CompetitionDisplay::MAX_PER_COMPETITION) {
            throw new CompetitionDisplayLimitReached();
        }

        $nameTaken = array_any($displays, static fn (CompetitionDisplay $display): bool => $display->name === $message->name);
        $now = $this->clock->now();

        $this->displayRepository->save(new CompetitionDisplay(
            id: $message->displayId,
            competition: $competition,
            kind: $message->kind,
            name: CompetitionDisplay::cleanName($nameTaken ? $message->nameWhenTaken : $message->name),
            token: OnlineToken::generate(),
            locale: CompetitionDisplay::checkLocale($message->locale),
            design: $message->design,
            createdAt: $now,
            createdBy: $message->actorPlayerId !== null ? $this->playerRepository->get($message->actorPlayerId) : null,
            updatedAt: $now,
            usesLiveResults: DisplayDesignSanitizer::usesLiveResults($message->design),
            usesResults: DisplayDesignSanitizer::usesResults($message->design),
        ));

        return true;
    }
}
