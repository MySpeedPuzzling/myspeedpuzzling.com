<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\MessageHandler;

use SpeedPuzzling\Web\Message\TakeBackTeammateWish;
use SpeedPuzzling\Web\Repository\CompetitionTeamWishRepository;
use SpeedPuzzling\Web\Services\TeammateWishAsker;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

#[AsMessageHandler]
readonly final class TakeBackTeammateWishHandler
{
    public function __construct(
        private TeammateWishAsker $asker,
        private CompetitionTeamWishRepository $wishRepository,
    ) {
    }

    public function __invoke(TakeBackTeammateWish $message): void
    {
        $wish = $this->wishRepository->find($message->wishId);

        if (
            $wish !== null
            && $wish->declinedAt === null
            && in_array($wish->askedBy, $this->asker->rows($message->competitionId, $message->playerId, $message->guestRegistrationId), true)
        ) {
            $this->wishRepository->delete($wish);
        }
    }
}
