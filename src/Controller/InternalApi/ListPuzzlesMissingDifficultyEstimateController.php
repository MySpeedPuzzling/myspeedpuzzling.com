<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller\InternalApi;

use DateTimeInterface;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Exceptions\InternalApiInvalidInput;
use SpeedPuzzling\Web\Query\GetPuzzleDifficultyLabels;
use SpeedPuzzling\Web\Query\GetPuzzleImageAnalyses;
use SpeedPuzzling\Web\Query\GetPuzzlesMissingDifficultyEstimate;
use SpeedPuzzling\Web\Value\ImageAnalyzer;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Attribute\Route;

/**
 * The puzzles whose current picture has no difficulty estimate yet (docs/features/internal-api.md, "Puzzle difficulty
 * labels and estimates") - what the image pipeline's quick estimates on lily work on: `?limit=1..500 (200)&after=
 * <puzzleId>&analyses=embed_siglip2_full,artwork`, in puzzle id order. Each item: `puzzleId`, `imageFingerprint`,
 * `piecesCount`, `manufacturerId`, `addedAt`, its training `label` (the labels endpoint's shape, null without one) and
 * `analyses` - the current picture's stored analyses of the analyzers asked for (the bulk read's item shape), so one
 * call carries everything an estimate needs. Secret puzzles are never listed. `nextCursor` is the `after` of the next
 * page, null on the last one.
 */
final class ListPuzzlesMissingDifficultyEstimateController extends AbstractController
{
    private const array KNOWN_PARAMETERS = ['limit', 'after', 'analyses'];

    public function __construct(
        private readonly GetPuzzlesMissingDifficultyEstimate $getPuzzlesMissingDifficultyEstimate,
        private readonly GetPuzzleDifficultyLabels $getPuzzleDifficultyLabels,
        private readonly GetPuzzleImageAnalyses $getPuzzleImageAnalyses,
    ) {
    }

    #[Route(
        path: '/internal-api/puzzle-difficulty-estimates/missing',
        methods: ['GET'],
    )]
    public function __invoke(Request $request): JsonResponse
    {
        $errors = [];
        $query = $request->query->all();

        foreach (array_keys($query) as $parameter) {
            if (in_array($parameter, self::KNOWN_PARAMETERS, true) === false) {
                $errors[(string) $parameter] = sprintf('is not a parameter of this endpoint (known: %s).', implode(', ', self::KNOWN_PARAMETERS));
            }
        }

        $limit = GetPuzzlesMissingDifficultyEstimate::DEFAULT_PAGE_LIMIT;

        if (isset($query['limit'])) {
            $limit = filter_var($query['limit'], FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => GetPuzzlesMissingDifficultyEstimate::MAX_PAGE_LIMIT]]);

            if ($limit === false) {
                $errors['limit'] = sprintf('must be a whole number from 1 to %d.', GetPuzzlesMissingDifficultyEstimate::MAX_PAGE_LIMIT);
                $limit = GetPuzzlesMissingDifficultyEstimate::DEFAULT_PAGE_LIMIT;
            }
        }

        $after = is_string($query['after'] ?? null) && $query['after'] !== '' ? $query['after'] : null;

        if (isset($query['after']) && ($after === null || Uuid::isValid($after) === false)) {
            $errors['after'] = 'must be a puzzle id (the nextCursor of the previous page).';
        }

        $analyzers = [];
        $analysesValue = $query['analyses'] ?? null;

        if ($analysesValue !== null && is_string($analysesValue) === false) {
            $errors['analyses'] = 'must be one comma-separated value, e.g. analyses=embed_siglip2_full,artwork.';
        } elseif (is_string($analysesValue)) {
            foreach (array_filter(array_map(trim(...), explode(',', $analysesValue)), static fn (string $value): bool => $value !== '') as $value) {
                $analyzer = ImageAnalyzer::catalogue($value);

                if ($analyzer === null) {
                    $errors['analyses'] = sprintf('"%s" is not an analyzer - one of: %s.', $value, implode(', ', ImageAnalyzer::catalogueValues()));

                    break;
                }

                $analyzers[$analyzer->value] = $analyzer;
            }
        }

        if ($errors !== []) {
            throw new InternalApiInvalidInput($errors);
        }

        $page = $this->getPuzzlesMissingDifficultyEstimate->page($limit, $after);
        $puzzleIds = array_map(static fn (array $item): string => $item['puzzleId'], $page['items']);
        $labels = $this->getPuzzleDifficultyLabels->forPuzzles($puzzleIds);
        $analyses = $analyzers !== [] ? $this->getPuzzleImageAnalyses->forPuzzles($puzzleIds, onlyCurrent: true, analyzers: array_values($analyzers)) : [];

        return new JsonResponse([
            'puzzles' => array_map(
                static fn (array $item): array => [
                    'puzzleId' => $item['puzzleId'],
                    'imageFingerprint' => $item['imageFingerprint'],
                    'piecesCount' => $item['piecesCount'],
                    'manufacturerId' => $item['manufacturerId'],
                    'addedAt' => $item['addedAt']?->format(DateTimeInterface::ATOM),
                    'label' => isset($labels[$item['puzzleId']]) ? PuzzleDifficultyLabelJson::of($labels[$item['puzzleId']]) : null,
                    // Objects even when empty
                    'analyses' => (object) array_map(PuzzleImageAnalysisJson::of(...), $analyses[$item['puzzleId']] ?? []),
                ],
                $page['items'],
            ),
            'nextCursor' => $page['nextCursor'],
        ]);
    }
}
