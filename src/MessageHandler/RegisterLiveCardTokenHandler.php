<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\MessageHandler;

use Psr\Clock\ClockInterface;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Entity\LiveCardToken;
use SpeedPuzzling\Web\Exceptions\PlayerNotFound;
use SpeedPuzzling\Web\Message\RegisterLiveCardToken;
use SpeedPuzzling\Web\Repository\LiveCardTokenRepository;
use SpeedPuzzling\Web\Repository\PlayerRepository;
use SpeedPuzzling\Web\Services\LiveCard\RoundCards;
use SpeedPuzzling\Web\Services\LiveCard\StopwatchCardAccess;
use SpeedPuzzling\Web\Value\RoundCardId;
use SpeedPuzzling\Web\Value\StopwatchCardId;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * One row per installation and card. A card its player may not open, or one that is over, is not kept; what somebody else left
 * on the phone goes. Every registration takes a few old rows along, so no job of its own prunes them.
 */
#[AsMessageHandler]
readonly final class RegisterLiveCardTokenHandler
{
    private const int PRUNED_AT_ONCE = 20;

    public function __construct(
        private PlayerRepository $playerRepository,
        private LiveCardTokenRepository $liveCardTokenRepository,
        private StopwatchCardAccess $stopwatchCardAccess,
        private RoundCards $roundCards,
        private ClockInterface $clock,
    ) {
    }

    /**
     * @throws PlayerNotFound
     */
    public function __invoke(RegisterLiveCardToken $message): void
    {
        $player = $this->playerRepository->get($message->playerId);
        $now = $this->clock->now();
        $cardId = $message->cardId ?? LiveCardToken::STARTS_CARDS;

        if ($message->cardId !== null && $this->mayHave($message->cardId, $message->playerId) === false) {
            return;
        }

        foreach ($this->liveCardTokenRepository->findAllOfInstallation($message->installationId) as $token) {
            if ($token->cardId !== $cardId && $token->player->id->equals($player->id) === false) {
                $this->liveCardTokenRepository->delete($token);
            }
        }

        $known = $this->liveCardTokenRepository->findOfCard($message->installationId, $cardId);

        if ($known !== null) {
            $known->refresh($player, $message->token, $message->environment, $message->secretHash, $now);
        } else {
            $this->liveCardTokenRepository->save(new LiveCardToken(
                id: Uuid::uuid7(),
                player: $player,
                installationId: $message->installationId,
                cardId: $cardId,
                token: $message->token,
                environment: $message->environment,
                secretHash: $message->secretHash,
                lastSeenAt: $now,
            ));
        }

        foreach ($this->liveCardTokenRepository->findOutdated($now, self::PRUNED_AT_ONCE) as $token) {
            if ($token !== $known) {
                $this->liveCardTokenRepository->delete($token);
            }
        }
    }

    private function mayHave(string $cardId, string $playerId): bool
    {
        $stopwatchId = StopwatchCardId::stopwatchIdOf($cardId);
        $roundId = RoundCardId::roundIdOf($cardId);

        if ($roundId !== null) {
            return $this->roundCards->mayHave($roundId, $playerId);
        }

        return $stopwatchId !== null && $this->stopwatchCardAccess->openStopwatch($stopwatchId, $playerId) !== null;
    }
}
