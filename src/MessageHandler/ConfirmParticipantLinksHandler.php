<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\MessageHandler;

use Psr\Clock\ClockInterface;
use SpeedPuzzling\Web\Exceptions\CompetitionParticipantNotFound;
use SpeedPuzzling\Web\Exceptions\PlayerNotFound;
use SpeedPuzzling\Web\Message\ConfirmParticipantLinks;
use SpeedPuzzling\Web\Repository\CompetitionParticipantRepository;
use SpeedPuzzling\Web\Repository\PlayerRepository;
use SpeedPuzzling\Web\Services\ParticipantLinking\ParticipantLinks;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

#[AsMessageHandler]
readonly final class ConfirmParticipantLinksHandler
{
    public function __construct(
        private CompetitionParticipantRepository $participantRepository,
        private PlayerRepository $playerRepository,
        private ParticipantLinks $participantLinks,
        private ClockInterface $clock,
    ) {
    }

    /**
     * @return list<string> the participants whose link is the organiser's now; the others asked for were linked to
     *                      somebody else, unlinked or removed meanwhile
     *
     * @throws PlayerNotFound
     */
    public function __invoke(ConfirmParticipantLinks $message): array
    {
        $by = $this->playerRepository->get($message->actingPlayerId);
        $now = $this->clock->now();
        $confirmed = [];

        foreach ($message->people as $person) {
            try {
                $participant = $this->participantRepository->getActiveOfCompetition($message->competitionId, $person['participantId']);
                $player = $this->playerRepository->get($person['playerId']);
            } catch (CompetitionParticipantNotFound | PlayerNotFound) {
                continue;
            }

            if ($this->participantLinks->confirm($participant, $player, $by, $now)) {
                $confirmed[] = $participant->id->toString();
            }
        }

        return $confirmed;
    }
}
