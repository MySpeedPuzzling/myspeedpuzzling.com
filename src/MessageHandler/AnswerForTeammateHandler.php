<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\MessageHandler;

use Psr\Clock\ClockInterface;
use SpeedPuzzling\Web\Exceptions\RegistrationAnswersClosed;
use SpeedPuzzling\Web\Exceptions\RegistrationAnswersMissing;
use SpeedPuzzling\Web\Exceptions\WholeTeamRefused;
use SpeedPuzzling\Web\Message\AnswerForTeammate;
use SpeedPuzzling\Web\Services\RegistrationOwnQuestions;
use SpeedPuzzling\Web\Services\WholeTeams;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * The captain often knows the sizes. From the moment somebody takes their place their answers are theirs, and the captain neither
 * sees nor changes them.
 */
#[AsMessageHandler]
readonly final class AnswerForTeammateHandler
{
    public function __construct(
        private WholeTeams $wholeTeams,
        private RegistrationOwnQuestions $ownQuestions,
        private ClockInterface $clock,
    ) {
    }

    /**
     * @throws RegistrationAnswersClosed
     * @throws RegistrationAnswersMissing
     * @throws WholeTeamRefused
     */
    public function __invoke(AnswerForTeammate $message): void
    {
        [$registration] = $this->wholeTeams->ledBy($message->actor);
        [$place] = $this->wholeTeams->writtenDown($registration, $message->participantId);

        $this->ownQuestions->change($place->participant, $message->answers, $message->shownAnswers, $this->clock->now(), $message->actor->playerId);
    }
}
