<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value;

use Ramsey\Uuid\Uuid;
use Symfony\Component\HttpFoundation\Request;

/**
 * The fields of admin/_puzzle_box_fields.html.twig as the moderator sent them.
 */
readonly final class SubmittedPuzzleBox
{
    /**
     * @param list<PuzzleBoxPlace> $places The ticked puzzles, in the order of their numbers when each has one
     */
    private function __construct(
        public string $name,
        public null|int $puzzlesCount,
        public array $places,
    ) {
    }

    public static function fromRequest(Request $request): self
    {
        $labels = $request->request->all('label');
        $wholes = $request->request->all('whole');
        $places = [];

        foreach (self::puzzleIds($request) as $puzzleId) {
            $label = $labels[$puzzleId] ?? null;
            $places[] = new PuzzleBoxPlace($puzzleId, is_string($label) ? $label : null, isset($wholes[$puzzleId]));
        }

        $numbers = [];

        foreach ($places as $place) {
            $numbers[$place->puzzleId] = match (true) {
                $place->wholeAsOne => PHP_INT_MAX,
                preg_match('/\d+/', $place->label ?? '', $match) === 1 => (int) $match[0],
                default => null,
            };
        }

        if (in_array(null, $numbers, true) === false) {
            usort($places, static fn (PuzzleBoxPlace $a, PuzzleBoxPlace $b): int => $numbers[$a->puzzleId] <=> $numbers[$b->puzzleId]);
        }

        return new self(
            trim($request->request->getString('name')),
            $request->request->getInt('puzzles_count') ?: null,
            $places,
        );
    }

    /**
     * @return list<string> Lower case, each once - on a GET the ones to tick from the start
     */
    public static function puzzleIds(Request $request): array
    {
        $source = $request->isMethod('POST') ? $request->request : $request->query;
        $ids = array_filter($source->all('puzzles'), static fn (mixed $id): bool => is_string($id) && Uuid::isValid($id));

        return array_values(array_unique(array_map(static fn (string $id): string => strtolower($id), $ids)));
    }
}
