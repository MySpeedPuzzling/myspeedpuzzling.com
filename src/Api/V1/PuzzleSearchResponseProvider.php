<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Api\V1;

use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\ParameterNotFound;
use ApiPlatform\State\ProviderInterface;
use ApiPlatform\Validator\Exception\ValidationException;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Query\GetApiBrandList;
use SpeedPuzzling\Web\Query\SearchPuzzle;
use SpeedPuzzling\Web\Services\Api\ApiTokenOwner;
use SpeedPuzzling\Web\Services\Api\PuzzleResponseFactory;
use SpeedPuzzling\Web\Value\DifficultyTier;
use SpeedPuzzling\Web\Value\PiecesRange;
use SpeedPuzzling\Web\Value\PuzzleSearchCriteria;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\TooManyRequestsHttpException;
use Symfony\Component\RateLimiter\RateLimiterFactoryInterface;
use Symfony\Component\Validator\ConstraintViolation;
use Symfony\Component\Validator\ConstraintViolationList;

/**
 * GET /api/v1/puzzles - search / barcode lookup over the same catalog query the
 * website uses (SearchPuzzle), with puzzle cards built for the calling token.
 *
 * The parameters are validated and documented by the declaration on
 * PuzzleListResponse; this provider only reads the validated values, enforces
 * the cross-parameter rules (422), the members-only values (403 - the website
 * silently falls back, the API is explicit), the per-owner rate limit (429),
 * runs the search and builds the response.
 *
 * @implements ProviderInterface<PuzzleListResponse>
 */
final readonly class PuzzleSearchResponseProvider implements ProviderInterface
{
    /** @var list<string> */
    private const array EAN_EXCLUSIVE_WITH = ['query', 'brand', 'manufacturer', 'artist', 'pieces_min', 'pieces_max', 'sort', 'difficulty'];

    public function __construct(
        private Security $security,
        private ApiTokenOwner $tokenOwner,
        private SearchPuzzle $searchPuzzle,
        private PuzzleResponseFactory $puzzleResponseFactory,
        private RateLimiterFactoryInterface $apiPuzzleSearchLimiter,
        private GetApiBrandList $getApiBrandList,
    ) {
    }

    public function provide(Operation $operation, array $uriVariables = [], array $context = []): PuzzleListResponse
    {
        $this->consumeRateLimit();

        /** @var null|Request $request */
        $request = $context['request'] ?? null;

        $page = $this->intValue($operation, 'page', 1);
        $limit = $this->intValue($operation, 'limit', 20);

        $ean = $this->stringValue($operation, 'ean');

        if ($ean !== null) {
            return $this->byEan($ean, $page, $limit, $request);
        }

        $search = $this->stringValue($operation, 'query');
        $manufacturer = $this->brandId($operation);
        // A UUID (the declaration's constraint answers 422 to anything else); an unknown id finds nothing, like a brand's
        $artistId = $this->stringValue($operation, 'artist');
        $piecesMin = $this->intValue($operation, 'pieces_min', null);
        $piecesMax = $this->intValue($operation, 'pieces_max', null);
        // The API default stays the most solved first, also with a query (best-match is asked for explicitly)
        $sort = $this->stringValue($operation, 'sort') ?? PuzzleSearchCriteria::MOST_SOLVED;
        $difficultyTokens = $this->listValue($operation, 'difficulty');

        if ($piecesMin !== null && $piecesMax !== null && $piecesMin > $piecesMax) {
            throw self::violation('pieces_min', $piecesMin, 'pieces_min must not be above pieces_max.');
        }

        $difficultyTiers = [];

        foreach ($difficultyTokens as $token) {
            // The Choice constraint already rejected unknown tokens; this is the mapping only
            $tier = DifficultyTier::fromApiValue($token);

            if ($tier !== null) {
                $difficultyTiers[] = $tier->value;
            }
        }

        // The same normalisation as the website's /puzzle search: what is
        // members-only is decided in one place. The website silently falls back
        // for a non-member; the API turns that downgrade into a 403 instead.
        $criteria = PuzzleSearchCriteria::fromUserInput(
            brandId: $manufacturer,
            search: $search,
            pieces: null,
            tagId: null,
            difficultyTiers: $difficultyTiers,
            sortBy: $sort,
            isMember: $this->tokenOwner->isMember(),
            artistId: $artistId,
        );

        // sort=best-match without a query falls back to the most solved, which is no membership matter
        if (in_array($sort, PuzzleSearchCriteria::PREMIUM_SORTS, true) && $criteria->sortBy !== $sort) {
            throw new AccessDeniedHttpException(sprintf('sort=%s requires an active membership.', $sort));
        }

        if ($difficultyTiers !== [] && $criteria->difficultyTiers === []) {
            throw new AccessDeniedHttpException('The difficulty filter requires an active membership.');
        }

        $pieces = PiecesRange::between($piecesMin, $piecesMax);

        $total = $this->searchPuzzle->countByUserInput(
            $criteria->brandId,
            $criteria->search,
            $pieces,
            $criteria->tagId,
            $criteria->difficultyTiers,
            artistId: $criteria->artistId,
        );

        $overviews = $this->searchPuzzle->byUserInput(
            $criteria->brandId,
            $criteria->search,
            $pieces,
            $criteria->tagId,
            $criteria->sortBy,
            offset: ($page - 1) * $limit,
            limit: $limit,
            difficultyTiers: $criteria->difficultyTiers,
            artistId: $criteria->artistId,
        );

        $puzzles = $this->puzzleResponseFactory->cards($overviews);

        return new PuzzleListResponse(
            count: count($puzzles),
            total: $total,
            page: $page,
            limit: $limit,
            hasMore: $page * $limit < $total,
            puzzles: $puzzles,
        );
    }

    /**
     * Barcode lookup (SearchPuzzle::allByEan(): one of the puzzle's EANs exactly, leading zeros tolerated), no count query (the
     * handful of matches is paginated in memory, the response shape stays the same).
     */
    private function byEan(string $ean, int $page, int $limit, null|Request $request): PuzzleListResponse
    {
        foreach (self::EAN_EXCLUSIVE_WITH as $key) {
            if ($request?->query->has($key) === true) {
                throw self::violation('ean', $ean, sprintf('ean cannot be combined with %s.', $key));
            }
        }

        $overviews = $this->searchPuzzle->allByEan($ean);
        $total = count($overviews);

        $puzzles = $this->puzzleResponseFactory->cards(
            array_slice($overviews, ($page - 1) * $limit, $limit),
        );

        return new PuzzleListResponse(
            count: count($puzzles),
            total: $total,
            page: $page,
            limit: $limit,
            hasMore: $page * $limit < $total,
            puzzles: $puzzles,
        );
    }

    /**
     * One budget per token owner: the player behind a PAT / authorization-code
     * token, the client behind a client_credentials token.
     */
    private function consumeRateLimit(): void
    {
        $key = $this->security->getUser()?->getUserIdentifier() ?? 'anonymous';
        $limit = $this->apiPuzzleSearchLimiter->create($key)->consume();

        if ($limit->isAccepted()) {
            return;
        }

        // Real time: the limiter counts on the system clock
        // @phpstan-ignore clock.systemTime (rate-limiter retry-after: the limiter counts on the system clock)
        $retryAfterSeconds = max(1, $limit->getRetryAfter()->getTimestamp() - time());

        throw new TooManyRequestsHttpException(
            $retryAfterSeconds,
            sprintf('Too many puzzle searches. Try again in %d seconds.', $retryAfterSeconds),
        );
    }

    /**
     * "brand" and its older name "manufacturer" are one filter: either, or both meaning the same brand. A value is a
     * brand id (an unknown id finds nothing, like before), else a brand's exact name or slug (GetApiBrandList::idsCalled()).
     */
    private function brandId(Operation $operation): null|string
    {
        $brand = $this->resolveBrand('brand', $this->stringValue($operation, 'brand'));
        $manufacturer = $this->resolveBrand('manufacturer', $this->stringValue($operation, 'manufacturer'));

        if ($brand !== null && $manufacturer !== null && $brand !== $manufacturer) {
            throw self::violation('brand', $brand, 'brand and manufacturer are the same filter - send one of them.');
        }

        return $brand ?? $manufacturer;
    }

    private function resolveBrand(string $parameter, null|string $value): null|string
    {
        if ($value === null) {
            return null;
        }

        if (Uuid::isValid($value)) {
            return strtolower($value);
        }

        $ids = $this->getApiBrandList->idsCalled($value);

        if ($ids === []) {
            throw self::violation($parameter, $value, sprintf(
                'No brand is called "%s" - send a brand id or its exact name; GET /api/v1/brands?query=%s finds it.',
                $value,
                rawurlencode($value),
            ));
        }

        if (count($ids) > 1) {
            throw self::violation($parameter, $value, sprintf(
                'More brands are called "%s" (%s) - send the id of the one you mean.',
                $value,
                implode(', ', $ids),
            ));
        }

        return $ids[0];
    }

    private static function violation(string $parameter, mixed $value, string $message): ValidationException
    {
        return new ValidationException(new ConstraintViolationList([
            new ConstraintViolation($message, null, [], null, $parameter, $value),
        ]));
    }

    private function stringValue(Operation $operation, string $key): null|string
    {
        $value = $operation->getParameters()?->get($key)?->getValue();

        if ($value instanceof ParameterNotFound || $value === null || $value === '') {
            return null;
        }

        return is_string($value) ? $value : null;
    }

    /**
     * @return ($default is int ? int : null|int)
     */
    private function intValue(Operation $operation, string $key, null|int $default): null|int
    {
        $value = $operation->getParameters()?->get($key)?->getValue();

        return is_int($value) ? $value : $default;
    }

    /**
     * @return list<string>
     */
    private function listValue(Operation $operation, string $key): array
    {
        $value = $operation->getParameters()?->get($key)?->getValue();

        if (!is_array($value)) {
            return [];
        }

        return array_values(array_filter($value, 'is_string'));
    }
}
