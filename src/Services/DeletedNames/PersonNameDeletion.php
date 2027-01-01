<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\DeletedNames;

use SpeedPuzzling\Web\Exceptions\PlacesOfNameChangedMeanwhile;
use SpeedPuzzling\Web\Message\DeletePersonName;
use SpeedPuzzling\Web\Query\GetParticipantsSheetVersion;
use SpeedPuzzling\Web\Results\DeletedNames\NamePlace;
use SpeedPuzzling\Web\Services\CompetitionToolkit\CompetitionDisplayLiveUpdates;
use SpeedPuzzling\Web\Services\Leagues\LeagueLiveUpdates;
use SpeedPuzzling\Web\Services\ParticipantsSheet\HiddenNamesLiveUpdates;
use SpeedPuzzling\Web\Services\ParticipantsSheetLiveUpdates;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\HandledStamp;

/**
 * Sends DeletePersonName and, once it is committed, tells everything that shows the name - for the participants sheet and the
 * internal API alike.
 */
readonly final class PersonNameDeletion
{
    public function __construct(
        private MessageBusInterface $messageBus,
        private GetParticipantsSheetVersion $getVersion,
        private ParticipantsSheetLiveUpdates $liveUpdates,
        private CompetitionDisplayLiveUpdates $displayLiveUpdates,
        private HiddenNamesLiveUpdates $hiddenNamesLiveUpdates,
        private LeagueLiveUpdates $leagueLiveUpdates,
    ) {
    }

    /**
     * @param list<NamePlace> $places
     *
     * @return list<string> whose locks the deletion needs
     */
    public static function competitionIds(array $places): array
    {
        return array_values(array_unique(array_filter(array_column($places, 'competitionId'))));
    }

    /**
     * @param list<NamePlace> $places
     *
     * @return list<string>
     */
    public static function leagueIds(array $places): array
    {
        return array_values(array_unique(array_filter(array_column($places, 'leagueId'))));
    }

    /**
     * @throws PlacesOfNameChangedMeanwhile
     */
    public function delete(DeletePersonName $message): void
    {
        /** @var list<string> $changedIds */
        $changedIds = $this->messageBus->dispatch($message)->last(HandledStamp::class)?->getResult() ?? [];

        // Committed by now - as for a name hidden from the public (ApplyParticipantSheetChangesController)
        foreach ($changedIds as $changedId) {
            $this->liveUpdates->changed($changedId, $this->getVersion->ofCompetition($changedId));
            $this->displayLiveUpdates->resultsChangedInCompetition($changedId);
            $this->hiddenNamesLiveUpdates->changed($changedId);
        }

        // Also a league or a ranking that counts no round of these events: a team's name, a list somebody imported
        foreach ($message->leagueIds as $leagueId) {
            $this->leagueLiveUpdates->changed($leagueId);
        }
    }
}
