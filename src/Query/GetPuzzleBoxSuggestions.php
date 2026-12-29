<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Query;

use DateTimeImmutable;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Psr\Clock\ClockInterface;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Results\PuzzleBoxCard;
use SpeedPuzzling\Web\Results\PuzzleBoxEvidence;
use SpeedPuzzling\Web\Results\WaitingPuzzleBox;
use SpeedPuzzling\Web\Value\MergeRequestPuzzles;
use SpeedPuzzling\Web\Value\PuzzleBoxSuggestionSource;
use SpeedPuzzling\Web\Value\PuzzleBoxSuggestionStatus;
use SpeedPuzzling\Web\Value\PuzzleImageFingerprint;
use SpeedPuzzling\Web\Value\PuzzleSecrecy;

/**
 * The moderators' "Boxes" queue. A card touching a puzzle a competition keeps secret waits unseen for the reveal.
 */
readonly final class GetPuzzleBoxSuggestions
{
    public const int PAGE_SIZE = 50;

    public function __construct(
        private Connection $database,
        private GetCurrentPuzzleIds $getCurrentPuzzleIds,
        private ClockInterface $clock,
    ) {
    }

    /**
     * For `puzzle_box_suggestion suggestion`; bind :now.
     */
    public static function sqlNoSecretPuzzle(): string
    {
        $secret = PuzzleSecrecy::sqlSecret('secret_p');

        return <<<SQL
NOT EXISTS (
    SELECT 1
    FROM jsonb_array_elements_text(suggestion.puzzle_ids) AS member(id)
    LEFT JOIN puzzle_redirect merged ON merged.old_puzzle_id = member.id::uuid
    JOIN puzzle secret_p ON secret_p.id IN (member.id::uuid, merged.survivor_puzzle_id)
    WHERE {$secret}
)
SQL;
    }

    public function countPending(): int
    {
        $count = $this->database->fetchOne(
            'SELECT count(*) FROM puzzle_box_suggestion suggestion WHERE suggestion.status = :pending AND ' . self::sqlNoSecretPuzzle(),
            ['pending' => PuzzleBoxSuggestionStatus::Pending->value, 'now' => $this->now()],
        );

        return is_numeric($count) ? (int) $count : 0;
    }

    /**
     * What players said first, then the nightly job's cards - the smallest boxes first, they are the quick ones.
     *
     * @return list<PuzzleBoxCard>
     */
    public function pending(int $page = 1): array
    {
        return $this->cards('suggestion.status = :pending', ['pending' => PuzzleBoxSuggestionStatus::Pending->value], self::PAGE_SIZE, max(0, $page - 1) * self::PAGE_SIZE);
    }

    public function byId(string $suggestionId): null|PuzzleBoxCard
    {
        return Uuid::isValid($suggestionId) ? $this->cards('suggestion.id = :id', ['id' => $suggestionId], 1, 0)[0] ?? null : null;
    }

    /**
     * @return list<PuzzleBoxCard>
     */
    public function pendingWith(string $puzzleId): array
    {
        return $this->cards('suggestion.status = :pending AND suggestion.puzzle_ids @> to_jsonb(ARRAY[:puzzleId::text])', [
            'pending' => PuzzleBoxSuggestionStatus::Pending->value,
            'puzzleId' => strtolower($puzzleId),
        ], 5, 0);
    }

    /**
     * What the next suggestion about this puzzle would join (PuzzleBoxSuggestions), null = nothing waits. A card written
     * before another puzzle was merged into this one is about this one too.
     */
    public function waitingWith(string $puzzleId, null|string $readerId): null|WaitingPuzzleBox
    {
        $puzzleId = strtolower($puzzleId);
        $noSecretPuzzle = self::sqlNoSecretPuzzle();
        /** @var list<array{id: string, puzzle_ids: string, said_by_reader: bool}> $rows */
        $rows = $this->database->fetchAllAssociative(<<<SQL
SELECT suggestion.id, suggestion.puzzle_ids, EXISTS (
    SELECT 1
    FROM puzzle_box_suggestion_voice voice
    WHERE voice.suggestion_id = suggestion.id AND voice.player_id = :readerId::uuid AND voice.source IN ('player', 'duplicate_report')
) AS said_by_reader
FROM puzzle_box_suggestion suggestion
WHERE suggestion.status = :pending
    AND suggestion.puzzle_ids @> ANY (ARRAY(
        SELECT to_jsonb(:puzzleId::text)
        UNION ALL
        SELECT to_jsonb(redirect.old_puzzle_id::text) FROM puzzle_redirect redirect WHERE redirect.survivor_puzzle_id = :puzzleId::uuid
    ))
    AND {$noSecretPuzzle}
ORDER BY suggestion.suggested_at, suggestion.id
SQL, ['pending' => PuzzleBoxSuggestionStatus::Pending->value, 'puzzleId' => $puzzleId, 'readerId' => $readerId, 'now' => $this->now()]);

        if ($rows === []) {
            return null;
        }

        $reported = array_merge(...array_map(static fn (array $row): array => self::puzzleIds($row['puzzle_ids']), $rows));

        return new WaitingPuzzleBox(
            $rows[0]['id'],
            MergeRequestPuzzles::resolve($reported, $this->getCurrentPuzzleIds->of($reported))->currentIds(),
            array_all($rows, static fn (array $row): bool => $row['said_by_reader']),
        );
    }

    /**
     * @return list<string>
     */
    private static function puzzleIds(string $json): array
    {
        /** @var list<string> $puzzleIds */
        $puzzleIds = json_decode($json, true, flags: JSON_THROW_ON_ERROR);

        return $puzzleIds;
    }

    /**
     * @param array<string, string> $parameters
     * @return list<PuzzleBoxCard>
     */
    private function cards(string $where, array $parameters, int $limit, int $offset): array
    {
        $noSecretPuzzle = self::sqlNoSecretPuzzle();
        /** @var list<array{id: string, status: string, suggested_at: string, puzzle_ids: string, sources: null|string, players: int}> $rows */
        $rows = $this->database->fetchAllAssociative(<<<SQL
SELECT suggestion.id, suggestion.status, suggestion.suggested_at, suggestion.puzzle_ids, said.sources, said.players
FROM puzzle_box_suggestion suggestion
CROSS JOIN LATERAL (
    SELECT
        string_agg(DISTINCT voice.source, ',') AS sources,
        count(DISTINCT coalesce(voice.player_id, voice.id)) FILTER (WHERE voice.source IN ('player', 'duplicate_report')) AS players
    FROM puzzle_box_suggestion_voice voice
    WHERE voice.suggestion_id = suggestion.id
) said
WHERE {$where} AND {$noSecretPuzzle}
ORDER BY (said.players > 0) DESC, jsonb_array_length(suggestion.puzzle_ids), suggestion.suggested_at, suggestion.id
LIMIT {$limit} OFFSET {$offset}
SQL, [...$parameters, 'now' => $this->now()]);

        $reported = array_map(static fn (array $row): array => self::puzzleIds($row['puzzle_ids']), $rows);
        $current = $this->getCurrentPuzzleIds->of(array_merge([], ...$reported));
        $puzzleIds = array_map(static fn (array $ids): array => MergeRequestPuzzles::resolve($ids, $current)->currentIds(), $reported);
        $sources = array_map(static fn (array $row): array => array_map(PuzzleBoxSuggestionSource::from(...), $row['sources'] === null ? [] : explode(',', $row['sources'])), $rows);
        $evidence = $this->evidenceOf(array_merge([], ...$puzzleIds));
        $cards = [];

        foreach ($rows as $index => $row) {
            $ofItsPuzzles = array_values(array_intersect_key($evidence, array_flip($puzzleIds[$index])));
            $cards[] = new PuzzleBoxCard(
                id: $row['id'],
                status: PuzzleBoxSuggestionStatus::from($row['status']),
                suggestedAt: new DateTimeImmutable($row['suggested_at']),
                puzzleIds: $puzzleIds[$index],
                sources: array_values(array_filter($sources[$index], static fn (PuzzleBoxSuggestionSource $source): bool => PuzzleBoxEvidence::supports($source, $ofItsPuzzles))),
                players: (int) $row['players'],
            );
        }

        return $cards;
    }

    /**
     * What the puzzles say now, the photo only while the puzzle still has the picture that was read.
     *
     * @param list<string> $puzzleIds
     * @return array<string, PuzzleBoxEvidence> By puzzle id
     */
    private function evidenceOf(array $puzzleIds): array
    {
        if ($puzzleIds === []) {
            return [];
        }

        $fingerprint = PuzzleImageFingerprint::sql('puzzle.image');
        /** @var list<array{id: string, eans: string, name_says: bool, photo_says: bool}> $rows */
        $rows = $this->database->fetchAllAssociative(<<<SQL
SELECT puzzle.id, COALESCE(puzzle.ean, '') AS eans, puzzle.name ~* :nameSaysSo AS name_says, EXISTS (
    SELECT 1 FROM puzzle_image_analysis analysis
    WHERE analysis.puzzle_id = puzzle.id AND analysis.analyzer = 'box_text' AND analysis.image_fingerprint = {$fingerprint}
        AND jsonb_typeof(analysis.result -> 'multiPack') = 'object'
) AS photo_says
FROM puzzle
WHERE puzzle.id IN (:puzzleIds)
SQL, ['nameSaysSo' => GetPuzzleBoxCandidates::NAME_SAYS_SO, 'puzzleIds' => $puzzleIds], ['puzzleIds' => ArrayParameterType::STRING]);
        $evidence = [];

        foreach ($rows as $row) {
            $evidence[$row['id']] = new PuzzleBoxEvidence($row['eans'], $row['name_says'], $row['photo_says']);
        }

        return $evidence;
    }

    private function now(): string
    {
        return $this->clock->now()->format('Y-m-d H:i:s');
    }
}
