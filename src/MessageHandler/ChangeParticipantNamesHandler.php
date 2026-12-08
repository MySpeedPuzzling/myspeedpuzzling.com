<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\MessageHandler;

use SpeedPuzzling\Web\Exceptions\CompetitionNotFound;
use SpeedPuzzling\Web\Exceptions\ParticipantNamesNeedEventDate;
use SpeedPuzzling\Web\Message\ChangeParticipantNames;
use SpeedPuzzling\Web\Repository\CompetitionRepository;
use SpeedPuzzling\Web\Value\ParticipantNamesShown;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

#[AsMessageHandler]
readonly final class ChangeParticipantNamesHandler
{
    public function __construct(
        private CompetitionRepository $competitionRepository,
    ) {
    }

    /**
     * @throws CompetitionNotFound
     * @throws ParticipantNamesNeedEventDate
     */
    public function __invoke(ChangeParticipantNames $message): void
    {
        $competition = $this->competitionRepository->get($message->competitionId);

        // An event without a date never ends - "after the event" would never shorten anything
        if ($message->shown === ParticipantNamesShown::ShortenedAfterEvent && $competition->endsAt() === null) {
            throw new ParticipantNamesNeedEventDate();
        }

        $competition->changeParticipantNames($message->shown, $message->order);
    }
}
