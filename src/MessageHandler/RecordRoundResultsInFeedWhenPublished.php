<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\MessageHandler;

use Doctrine\DBAL\Connection;
use Psr\Clock\ClockInterface;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Entity\FeedEvent;
use SpeedPuzzling\Web\Events\OfficialRoundResultsPublished;
use SpeedPuzzling\Web\Exceptions\CompetitionRoundNotFound;
use SpeedPuzzling\Web\Repository\CompetitionRoundRepository;
use SpeedPuzzling\Web\Repository\FeedEventRepository;
use SpeedPuzzling\Web\Value\FeedEventKind;
use SpeedPuzzling\Web\Value\FeedFacts;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * A round's official results went public: one `round_results` row per round for Home's feed (Events and Records chips,
 * docs/features/home-feed/phase-2-feed.md). Facts: how many results (tracker-less imported ones counted); a round with
 * none gets no row. Whether the
 * event may be shown (drafts, unapproved) is decided when the feed is read.
 */
#[AsMessageHandler]
readonly final class RecordRoundResultsInFeedWhenPublished
{
    public function __construct(
        private CompetitionRoundRepository $competitionRoundRepository,
        private FeedEventRepository $feedEventRepository,
        private Connection $database,
        private ClockInterface $clock,
    ) {
    }

    public function __invoke(OfficialRoundResultsPublished $event): void
    {
        $dedupeKey = 'round:' . $event->roundId->toString();

        if ($this->feedEventRepository->findByDedupeKey($dedupeKey) !== null) {
            return;
        }

        try {
            $round = $this->competitionRoundRepository->get($event->roundId->toString());
        } catch (CompetitionRoundNotFound) {
            return;
        }

        if ($round->resultsPublishedAt === null) {
            return;
        }

        /** @var int|string $resultsCount */
        $resultsCount = $this->database->fetchOne(
            'SELECT COUNT(*) FROM puzzle_solving_time WHERE competition_round_id = :roundId AND suspicious = false AND pieces_placed IS NULL',
            ['roundId' => $round->id->toString()],
        );

        // A round without a single finished result is no news (and "0 results" above a link looks broken)
        if ((int) $resultsCount === 0) {
            return;
        }

        $now = $this->clock->now();

        $this->feedEventRepository->save(new FeedEvent(
            id: Uuid::uuid7(),
            kind: FeedEventKind::RoundResults,
            dedupeKey: $dedupeKey,
            occurredAt: $round->resultsFirstPublishedAt ?? $round->resultsPublishedAt,
            actor: null,
            participantIds: [],
            actorCountry: null,
            competitionId: $round->competition->id,
            solvingTime: null,
            listing: null,
            competitionRound: $round,
            piecesCount: null,
            weight: 2,
            facts: (new FeedFacts(resultsCount: (int) $resultsCount))->toArray(),
            createdAt: $now,
        ));
    }
}
