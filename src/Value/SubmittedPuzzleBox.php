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

        return new self(
            trim($request->request->getString('name')),
            (int) $request->request->getString('puzzles_count') ?: null,
            PuzzleBoxPlace::inNumberOrder($places),
        );
    }

    /**
     * @return list<string> Every puzzle the page had when it was opened, ticked or not
     */
    public static function shownPuzzleIds(Request $request): array
    {
        return self::validIds($request->request->all('shown'));
    }

    /**
     * @return list<string> Lower case, each once - on a GET the ones to tick from the start
     */
    public static function puzzleIds(Request $request): array
    {
        $source = $request->isMethod('POST') ? $request->request : $request->query;

        return self::validIds($source->all('puzzles'));
    }

    /**
     * @param array<mixed> $values
     * @return list<string>
     */
    private static function validIds(array $values): array
    {
        $ids = array_filter($values, static fn (mixed $id): bool => is_string($id) && Uuid::isValid($id));

        return array_values(array_unique(array_map(static fn (string $id): string => strtolower($id), $ids)));
    }
}
