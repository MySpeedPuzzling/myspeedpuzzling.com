<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\OnlineRounds;

use SpeedPuzzling\Web\Exceptions\CompetitionParticipantNotFound;
use SpeedPuzzling\Web\Message\DeleteOnlineMediaOfParticipant;
use SpeedPuzzling\Web\Message\WithdrawOnlineMediaConsent;
use SpeedPuzzling\Web\Query\GetParticipantOnlineMedia;
use SpeedPuzzling\Web\Results\DeletedParticipantOnlineMedia;
use SpeedPuzzling\Web\Results\ParticipantOnlineMedia;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\HandledStamp;

/**
 * A withdrawal of the consent to the online competition's evidence photos
 * (docs/features/online-competitions/media-consent-withdrawal.md) - for one competition entry or every entry of a
 * player with an online entry: first recorded (WithdrawOnlineMediaConsent - no new photo is taken), then the photos
 * deleted (DeleteOnlineMediaOfParticipant). The internal API's two endpoints share it.
 */
readonly final class OnlineMediaConsentWithdrawal
{
    public function __construct(
        private GetParticipantOnlineMedia $getParticipantOnlineMedia,
        private MessageBusInterface $messageBus,
    ) {
    }

    /**
     * The entries of a player that hold online-competition evidence or had an online entry (removed ones too)
     *
     * @return list<ParticipantOnlineMedia>
     */
    public function entriesOfPlayer(string $playerId): array
    {
        $entries = [];

        foreach ($this->getParticipantOnlineMedia->participantIdsOfPlayer($playerId) as $participantId) {
            $summary = $this->getParticipantOnlineMedia->summary($participantId);

            if ($summary->rounds !== [] || $summary->consentWithdrawnAt !== null) {
                $entries[] = $summary;
            }
        }

        return $entries;
    }

    /**
     * @throws CompetitionParticipantNotFound
     */
    public function withdraw(string $participantId): DeletedParticipantOnlineMedia
    {
        $summary = $this->getParticipantOnlineMedia->summary($participantId);

        $this->messageBus->dispatch(new WithdrawOnlineMediaConsent($summary->competitionId, $summary->participantId));
        $result = $this->messageBus->dispatch(new DeleteOnlineMediaOfParticipant($summary->participantId))
            ->last(HandledStamp::class)
            ?->getResult();
        assert($result instanceof DeletedParticipantOnlineMedia);

        return $result;
    }
}
