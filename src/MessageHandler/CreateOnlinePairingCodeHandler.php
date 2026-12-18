<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\MessageHandler;

use Psr\Clock\ClockInterface;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Entity\OnlinePairingCode;
use SpeedPuzzling\Web\Exceptions\OnlineLinkNotFound;
use SpeedPuzzling\Web\Message\CreateOnlinePairingCode;
use SpeedPuzzling\Web\Repository\CompetitionParticipantRepository;
use SpeedPuzzling\Web\Repository\OnlinePairingCodeRepository;
use SpeedPuzzling\Web\Results\OnlinePairingCodeIssued;
use SpeedPuzzling\Web\Value\OnlinePairingCodeText;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * A new pairing code (docs/features/online-competitions/venue.md §4): random, its hash stored with the hash of the
 * personal link it is for, valid for OnlinePairingCodeText::VALID_SECONDS. A code already stored (one in 887 million) is
 * drawn again.
 */
#[AsMessageHandler]
readonly final class CreateOnlinePairingCodeHandler
{
    public function __construct(
        private CompetitionParticipantRepository $competitionParticipantRepository,
        private OnlinePairingCodeRepository $onlinePairingCodeRepository,
        private ClockInterface $clock,
    ) {
    }

    /**
     * @throws OnlineLinkNotFound the participant has no personal link (any more)
     */
    public function __invoke(CreateOnlinePairingCode $message): OnlinePairingCodeIssued
    {
        $participant = $this->competitionParticipantRepository->get($message->participantId);

        if ($participant->onlineToken === null || $participant->isDeleted()) {
            throw new OnlineLinkNotFound();
        }

        do {
            $code = OnlinePairingCodeText::generate();
        } while ($this->onlinePairingCodeRepository->existsWithHash(OnlinePairingCodeText::hash($code)));

        $now = $this->clock->now();
        $expiresAt = $now->modify(sprintf('+%d seconds', OnlinePairingCodeText::VALID_SECONDS));

        $this->onlinePairingCodeRepository->save(new OnlinePairingCode(
            id: Uuid::uuid7(),
            participant: $participant,
            codeHash: OnlinePairingCodeText::hash($code),
            tokenHash: hash('sha256', $participant->onlineToken),
            deviceId: $message->deviceId,
            createdAt: $now,
            expiresAt: $expiresAt,
        ));

        return new OnlinePairingCodeIssued($code, $expiresAt);
    }
}
