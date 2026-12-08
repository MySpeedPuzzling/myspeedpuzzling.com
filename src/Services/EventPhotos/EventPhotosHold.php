<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\EventPhotos;

use Doctrine\DBAL\Connection;
use Psr\Clock\ClockInterface;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Value\RoundPuzzleReveal;

/**
 * The hold before a reveal (docs/features/galleries.md §3.3, D16, Q 11): does any round of an event still keep a
 * puzzle's picture back - RoundPuzzleReveal::sqlImageHidden() for any of its round puzzles (a secret before its reveal,
 * a manual or stopwatch reveal not made yet, an unboxed round or puzzle before the round's first publish)?
 *
 * - An upload made while it does is stored with `held_for_reveal` (RecordEventPhoto) and is read only for the organiser
 *   team (and, from E3, its own uploader) **while the hold is still on**: sqlShownToEverybody() - so it appears to
 *   everybody the moment nothing is kept back, with no write at the reveal.
 * - An upload made with no hold on is never pulled back later, even if a secret round is added afterwards (photos
 *   vanishing would itself be a hint).
 *
 * The one place the hold's SQL is built; nothing on the page tells anybody but the team that something waits.
 */
readonly final class EventPhotosHold
{
    public function __construct(
        private Connection $database,
        private ClockInterface $clock,
    ) {
    }

    /**
     * True while a round of the competition `$competitionExpression` (a column or a parameter cast to uuid) keeps a
     * puzzle's picture back. Bind :now.
     */
    public static function sqlIsOn(string $competitionExpression): string
    {
        $imageHidden = RoundPuzzleReveal::sqlImageHidden('hold_crp', 'hold_cr');

        return "EXISTS (SELECT 1 FROM competition_round_puzzle hold_crp"
            . " INNER JOIN competition_round hold_cr ON hold_cr.id = hold_crp.round_id"
            . " WHERE hold_cr.competition_id = {$competitionExpression} AND {$imageHidden})";
    }

    /**
     * An event photo `$alias` (event_photo) that everybody may see on a page they may open: not hidden from the event,
     * not removed by its uploader, and not held while the hold is still on. The event's own visibility is the caller's
     * (IsCompetitionPubliclyVisible). Bind :now.
     */
    public static function sqlShownToEverybody(string $alias): string
    {
        $holdIsOn = self::sqlIsOn("{$alias}.competition_id");

        return "({$alias}.hidden_at IS NULL AND {$alias}.removed_by_uploader_at IS NULL"
            . " AND NOT ({$alias}.held_for_reveal AND {$holdIsOn}))";
    }

    /**
     * An upload made now would be held. One statement.
     */
    public function isOn(string $competitionId): bool
    {
        if (Uuid::isValid($competitionId) === false) {
            return false;
        }

        $holdIsOn = self::sqlIsOn('CAST(:competitionId AS UUID)');

        return (bool) $this->database->fetchOne("SELECT {$holdIsOn}", [
            'competitionId' => strtolower($competitionId),
            'now' => $this->clock->now()->format('Y-m-d H:i:s'),
        ]);
    }

    /**
     * The rounds that keep a picture back now, in their order - for the team's line "N photos wait for the reveal of
     * round X" (templates/event_photos/_organiser_tools.html.twig): `unboxed` when only the round's first publish lets
     * the pictures out (Publish results), else a secret waits for its reveal (Reveal now on the round's puzzles).
     * One statement.
     *
     * @return list<array{id: string, name: string, unboxed: bool}>
     */
    public function holdingRounds(string $competitionId): array
    {
        if (Uuid::isValid($competitionId) === false) {
            return [];
        }

        $hidden = RoundPuzzleReveal::sqlHidden('crp', 'cr');
        $imageHidden = RoundPuzzleReveal::sqlImageHidden('crp', 'cr');

        /** @var list<array{id: string, name: string, secret: bool}> $rows */
        $rows = $this->database->fetchAllAssociative(<<<SQL
SELECT cr.id, cr.name, BOOL_OR({$hidden}) AS secret
FROM competition_round cr
INNER JOIN competition_round_puzzle crp ON crp.round_id = cr.id
WHERE cr.competition_id = :competitionId
    AND {$imageHidden}
GROUP BY cr.id, cr.name, cr.starts_at
ORDER BY cr.starts_at, cr.name
SQL, [
            'competitionId' => strtolower($competitionId),
            'now' => $this->clock->now()->format('Y-m-d H:i:s'),
        ]);

        return array_map(static fn (array $row): array => [
            'id' => $row['id'],
            'name' => $row['name'],
            'unboxed' => $row['secret'] === false,
        ], $rows);
    }
}
