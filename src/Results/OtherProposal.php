<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results;

use DateTimeImmutable;
use SpeedPuzzling\Web\Value\PuzzleChangeRequestSource;

/**
 * What another waiting change request proposes for a field this one changes too - shown beside it on the review
 * (docs/features/puzzle-approvals.md "Several proposals at once"). The moderators' pages are English.
 */
readonly final class OtherProposal
{
    private const array CARDS = ['Names', 'Brand', 'Pieces', 'EAN', 'No barcode on the box', 'Brand code', 'Artists'];

    /**
     * @param list<string> $lines what it proposes; empty for a picture
     */
    public function __construct(
        public string $changeRequestId,
        public DateTimeImmutable $submittedAt,
        public string $who,
        public array $lines,
        public null|string $image = null,
    ) {
    }

    /**
     * @param array<PuzzleChangeRequestOverview> $pending the puzzle's waiting requests, the reviewed one among them
     *
     * @return array<string, list<self>> card of the review => what the others propose there
     */
    public static function besides(PuzzleChangeRequestOverview $request, array $pending): array
    {
        $others = [];

        foreach ($pending as $other) {
            if ($other->id === $request->id) {
                continue;
            }

            $who = self::who($request, $other);

            foreach (self::CARDS as $card) {
                $lines = $request->proposedFor($card) !== [] ? $other->proposedFor($card) : [];

                if ($lines !== []) {
                    $others[$card][] = new self($other->id, $other->submittedAt, $who, $lines);
                }
            }

            if ($request->hasImageChange() && $other->proposedImage !== null) {
                $others['Image'][] = new self(
                    $other->id,
                    $other->submittedAt,
                    $who . match (true) {
                        $other->proposesBoxPicture() === $request->proposesBoxPicture() => '',
                        $other->proposesBoxPicture() => ' as the box picture',
                        default => ' as the main picture',
                    },
                    [],
                    $other->proposedImage,
                );
            }
        }

        return $others;
    }

    private static function who(PuzzleChangeRequestOverview $request, PuzzleChangeRequestOverview $other): string
    {
        return match (true) {
            $other->source === PuzzleChangeRequestSource::ImagePipeline => 'The image pipeline suggests',
            $other->source === PuzzleChangeRequestSource::InternalApi => 'The internal API suggests',
            $request->source === PuzzleChangeRequestSource::Player && $other->reporterId === $request->reporterId => 'The same player also suggests',
            default => 'Another player suggests',
        };
    }
}
