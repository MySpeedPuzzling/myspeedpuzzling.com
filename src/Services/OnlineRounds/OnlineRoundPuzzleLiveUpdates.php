<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\OnlineRounds;

use Psr\Log\LoggerInterface;
use SpeedPuzzling\Web\Repository\OnlineRoundRepository;
use SpeedPuzzling\Web\Services\OfficialResultsSubscription;
use Symfony\Component\Mercure\HubInterface;
use Symfony\Component\Mercure\Update;

/**
 * Tells the open participant pages of an online round that what of its puzzles is visible changed (docs/features/
 * online-competitions/join-link.md §3.5, the puzzle at GO) - the reveal push (OfficialResultsLiveUpdates::
 * puzzlesRevealed(): a stopwatch start with "Reveal the puzzles", "Reveal now", a reveal setting saved, published
 * results of an unboxed round) reaches only the organisers' results topics, while the phones follow the round's
 * stopwatch topic alone:
 * - the heartbeat's cached hashes of the round go first (OnlineAccessLight::forgetRound()) - the next beat of every
 *   phone names the hash of what is visible now;
 * - then a public Mercure update on the stopwatch topic `{type: "online.puzzle", roundId}` - no puzzle in it (the
 *   topic is public), no `asOfMs`: a phone fetches its state (spread over a second) and reads the puzzle there, through
 *   RoundPuzzlesVisibleNow. A message with a `type` is never a stopwatch state - the other pages of the topic let it pass
 *   (like `online.settings`, OnlineRoundSettingsLiveUpdates).
 *
 * Nothing for a round without online timing (one statement). Called after the commit; a Mercure failure never fails the
 * write: it is logged (warning) and the phones catch up on their next heartbeat (the hash) or state check.
 */
final readonly class OnlineRoundPuzzleLiveUpdates
{
    public const string MESSAGE_TYPE = 'online.puzzle';

    public function __construct(
        private HubInterface $hub,
        private OnlineRoundRepository $onlineRoundRepository,
        private OnlineAccessLight $onlineAccessLight,
        private LoggerInterface $logger,
    ) {
    }

    public function puzzlesChanged(string $roundId): void
    {
        try {
            $onlineRound = $this->onlineRoundRepository->ofRound($roundId);

            if ($onlineRound === null) {
                return;
            }

            $roundId = $onlineRound->round->id->toString();
            $this->onlineAccessLight->forgetRound($roundId);

            $this->hub->publish(new Update(
                OfficialResultsSubscription::stopwatchTopic($roundId),
                json_encode([
                    'type' => self::MESSAGE_TYPE,
                    'roundId' => $roundId,
                ], JSON_THROW_ON_ERROR),
                private: false,
            ));
        } catch (\Throwable $exception) {
            $this->logger->warning('Could not publish an online round puzzle update', [
                'round_id' => $roundId,
                'exception' => $exception,
            ]);
        }
    }
}
