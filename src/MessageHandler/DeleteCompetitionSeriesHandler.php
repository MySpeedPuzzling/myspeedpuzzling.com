<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\MessageHandler;

use Doctrine\DBAL\Connection;
use Psr\Clock\ClockInterface;
use SpeedPuzzling\Web\Exceptions\CompetitionSeriesHasLeagues;
use SpeedPuzzling\Web\Message\DeleteCompetitionDisplayImages;
use SpeedPuzzling\Web\Message\DeleteCompetitionSeries;
use SpeedPuzzling\Web\Message\DeleteEventPhotoFiles;
use SpeedPuzzling\Web\Message\DeleteLiveVideoPeopleOfDeletedEvent;
use SpeedPuzzling\Web\Query\GetCompetitionDisplayImagePaths;
use SpeedPuzzling\Web\Query\GetLiveVideoMeetings;
use SpeedPuzzling\Web\Repository\CompetitionRoundRepository;
use SpeedPuzzling\Web\Repository\CompetitionSeriesRepository;
use SpeedPuzzling\Web\Repository\EventPhotoRepository;
use SpeedPuzzling\Web\Repository\LeagueRepository;
use SpeedPuzzling\Web\Results\LiveVideoMeeting;
use SpeedPuzzling\Web\Services\RoundStopwatchReveal;
use SpeedPuzzling\Web\Services\SecretPuzzleHides;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\DispatchAfterCurrentBusStamp;

#[AsMessageHandler]
readonly final class DeleteCompetitionSeriesHandler
{
    public function __construct(
        private CompetitionSeriesRepository $seriesRepository,
        private Connection $database,
        private SecretPuzzleHides $secretPuzzleHides,
        private CompetitionRoundRepository $competitionRoundRepository,
        private RoundStopwatchReveal $roundStopwatchReveal,
        private ClockInterface $clock,
        private GetCompetitionDisplayImagePaths $getCompetitionDisplayImagePaths,
        private MessageBusInterface $messageBus,
        private LeagueRepository $leagueRepository,
        private EventPhotoRepository $eventPhotoRepository,
        private GetLiveVideoMeetings $getLiveVideoMeetings,
    ) {
    }

    /**
     * @throws CompetitionSeriesHasLeagues before anything is touched - a league never loses its home
     *     (docs/features/leagues/README.md "Home")
     */
    public function __invoke(DeleteCompetitionSeries $message): void
    {
        $seriesId = $message->seriesId;
        $leagues = $this->leagueRepository->countOfSeries($this->seriesRepository->get($seriesId));

        if ($leagues > 0) {
            throw new CompetitionSeriesHasLeagues($leagues);
        }

        $params = ['id' => $seriesId];

        // Its series picks lose the pick - the results stay on the players' profiles, without an event
        // (docs/features/events-page/high-frequency-series.md). Explicitly, with the match kind: the foreign key's
        // ON DELETE SET NULL would leave the match kind behind
        $this->database->executeStatement(
            'UPDATE puzzle_solving_time SET competition_series_id = NULL, series_edition_match = NULL WHERE competition_series_id = :id',
            $params,
        );

        // Secret puzzles of the rounds going away - re-synced afterwards from the rounds left, never revealed by accident
        /** @var array<string> $roundIds */
        $roundIds = $this->database->fetchFirstColumn('SELECT cr.id FROM competition_round cr INNER JOIN competition c ON c.id = cr.competition_id WHERE c.series_id = :id', $params);
        // Locks the rounds, then their secret puzzles - waits for every other change of them (SecretPuzzleHides)
        $secretPuzzleIds = $this->secretPuzzleHides->lockRoundsForChange($roundIds);

        // A countdown with "Reveal the puzzles" still ahead never reveals at its moment once the rounds are gone: taken
        // back while their rows exist - without them the puzzles' dates stay as they are (RoundStopwatchReveal)
        if ($secretPuzzleIds !== []) {
            $now = $this->clock->now();

            foreach ($roundIds as $roundId) {
                $this->roundStopwatchReveal->withdrawBeforeRemoving($this->competitionRoundRepository->get($roundId)->roundPuzzles, $now);
            }
        }

        $this->database->executeStatement(
            'UPDATE puzzle_solving_time SET competition_round_id = NULL, round_chosen = false
             WHERE competition_round_id IN (
                 SELECT cr.id FROM competition_round cr
                 INNER JOIN competition c ON c.id = cr.competition_id
                 WHERE c.series_id = :id
             )',
            $params,
        );
        $this->database->executeStatement(
            'UPDATE puzzle_solving_time SET competition_id = NULL
             WHERE competition_id IN (SELECT id FROM competition WHERE series_id = :id)',
            $params,
        );

        $this->database->executeStatement(
            'DELETE FROM competition_participant_round
             WHERE participant_id IN (
                 SELECT cp.id FROM competition_participant cp
                 INNER JOIN competition c ON c.id = cp.competition_id
                 WHERE c.series_id = :id
             )
                OR round_id IN (
                    SELECT cr.id FROM competition_round cr
                    INNER JOIN competition c ON c.id = cr.competition_id
                    WHERE c.series_id = :id
                )',
            $params,
        );
        $this->database->executeStatement(
            'DELETE FROM competition_team
             WHERE round_id IN (
                 SELECT cr.id FROM competition_round cr
                 INNER JOIN competition c ON c.id = cr.competition_id
                 WHERE c.series_id = :id
             )',
            $params,
        );
        $this->database->executeStatement(
            'DELETE FROM competition_participant
             WHERE competition_id IN (SELECT id FROM competition WHERE series_id = :id)',
            $params,
        );
        $this->database->executeStatement(
            'DELETE FROM competition_round_puzzle
             WHERE round_id IN (
                 SELECT cr.id FROM competition_round cr
                 INNER JOIN competition c ON c.id = cr.competition_id
                 WHERE c.series_id = :id
             )',
            $params,
        );
        $this->database->executeStatement(
            'DELETE FROM competition_round
             WHERE competition_id IN (SELECT id FROM competition WHERE series_id = :id)',
            $params,
        );
        $this->database->executeStatement(
            'DELETE FROM competition_maintainer
             WHERE competition_id IN (SELECT id FROM competition WHERE series_id = :id)',
            $params,
        );
        // The editions' displays cascade with them - their uploaded pictures are deleted once the deletion committed
        $displayImages = $this->getCompetitionDisplayImagePaths->ofSeries($seriesId);
        // So do the editions' photos (docs/features/galleries.md §4.6) - their objects go the same way
        $eventPhotos = $this->eventPhotoRepository->pathsOfSeries($seriesId);
        // And their live video rooms - the people in them are deleted at RealtimeKit (online-competitions/venue.md §2.8)
        $liveVideoMeetings = $this->getLiveVideoMeetings->ofSeries($seriesId);

        $this->database->executeStatement(
            'DELETE FROM competition WHERE series_id = :id',
            $params,
        );

        $series = $this->seriesRepository->get($seriesId);
        $this->seriesRepository->delete($series);

        $this->secretPuzzleHides->resyncByIds($secretPuzzleIds);

        if ($displayImages !== []) {
            $this->messageBus->dispatch(new DeleteCompetitionDisplayImages($displayImages), [new DispatchAfterCurrentBusStamp()]);
        }

        if ($eventPhotos !== []) {
            $this->messageBus->dispatch(new DeleteEventPhotoFiles($eventPhotos), [new DispatchAfterCurrentBusStamp()]);
        }

        if ($liveVideoMeetings !== []) {
            $this->messageBus->dispatch(
                new DeleteLiveVideoPeopleOfDeletedEvent(array_map(static fn (LiveVideoMeeting $meeting): string => $meeting->meetingId, $liveVideoMeetings)),
                [new DispatchAfterCurrentBusStamp()],
            );
        }
    }
}
