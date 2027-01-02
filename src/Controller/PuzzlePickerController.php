<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller;

use SpeedPuzzling\Web\Entity\Collection;
use SpeedPuzzling\Web\Query\GetEventCollectionPuzzles;
use SpeedPuzzling\Web\Query\GetManufacturers;
use SpeedPuzzling\Web\Query\GetPlayerCollectionsWithCounts;
use SpeedPuzzling\Web\Query\GetPuzzlePickerSuggestions;
use SpeedPuzzling\Web\Results\PlayerProfile;
use SpeedPuzzling\Web\Results\PuzzlePickerSuggestion;
use SpeedPuzzling\Web\Services\EventCollection\EventCollectionAccess;
use SpeedPuzzling\Web\Services\Insights\ResolveListEstimates;
use SpeedPuzzling\Web\Services\Insights\ViewerLineUps;
use SpeedPuzzling\Web\Services\RetrieveLoggedUserProfile;
use SpeedPuzzling\Web\Value\CollectionOrder;
use SpeedPuzzling\Web\Value\PuzzlePickerCriteria;
use SpeedPuzzling\Web\Value\PuzzlePickerFilterPills;
use SpeedPuzzling\Web\Value\PuzzlePickerPreset;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * "What should I solve next?" — the puzzle picker.
 *
 * One public route, two experiences: signed-in players get the tool (their
 * shelf, their history, their filters); guests get an indexable landing page
 * with a live demo drawn from all approved puzzles. The seed is generated
 * server-side; the bare (canonical) URL never gets it, signed-in draw URLs are
 * redirected once to carry it, so back navigation reproduces the draw.
 *
 * Insights layer: members get difficulty tiers and specific collections;
 * members who have not opted out of time predictions additionally get the
 * personal estimate on the card and the gap / order / personal-budget filters.
 * Non-eligible input is stripped by the criteria, so the gating lives in one place.
 */
final class PuzzlePickerController extends AbstractController
{
    /** How long the drumroll before the card runs (signed-in draws), in milliseconds. */
    public const int DRAW_DURATION_MS = 5000;

    public function __construct(
        readonly private RetrieveLoggedUserProfile $retrieveLoggedUserProfile,
        readonly private GetPuzzlePickerSuggestions $getPuzzlePickerSuggestions,
        readonly private GetManufacturers $getManufacturers,
        readonly private GetPlayerCollectionsWithCounts $getPlayerCollectionsWithCounts,
        readonly private TranslatorInterface $translator,
        readonly private ResolveListEstimates $resolveListEstimates,
        readonly private ViewerLineUps $viewerLineUps,
        readonly private EventCollectionAccess $eventCollectionAccess,
        readonly private GetEventCollectionPuzzles $getEventCollectionPuzzles,
    ) {
    }

    #[Route(
        path: [
            'cs' => '/co-skladat-dal',
            'en' => '/en/what-to-solve-next',
            'es' => '/es/que-puzzle-armar',
            'fr' => '/fr/quel-puzzle-faire',
            'de' => '/de/welches-puzzle-als-naechstes',
            'ja' => '/ja/次のパズル',
        ],
        name: 'puzzle_picker',
        methods: ['GET'],
    )]
    public function __invoke(Request $request): Response
    {
        $profile = $this->retrieveLoggedUserProfile->getProfile();
        $insightsAllowed = $profile !== null && $profile->activeMembership;
        $predictionsAllowed = $profile !== null && $insightsAllowed && $profile->timePredictionsOptedOut === false;

        $criteria = PuzzlePickerCriteria::fromRequest(
            $request,
            isAuthenticated: $profile !== null,
            insightsAllowed: $insightsAllowed,
            predictionsAllowed: $predictionsAllowed,
        );
        // A signed-in draw without a seed (preset link, filter form) gets its seed into the
        // address bar first: the browser's back button and the cards' return links must land on
        // the very same puzzle again. Guests keep the server-side seed (cacheable demo).
        if ($profile !== null && $criteria->seed === null && $request->query->count() > 0) {
            return $this->redirectToRoute('puzzle_picker', $criteria->toQueryParams(self::generateSeed()));
        }

        // "Pick one for us" (docs/features/collections/event-collections.md): for whoever may see the list, free - for anybody
        // else it is not there, like the list itself
        $eventCollection = $criteria->eventCollectionId !== null
            ? $this->eventCollectionAccess->get($criteria->eventCollectionId, $profile?->playerId)
            : null;

        $seed = $criteria->seed ?? self::generateSeed();

        // A signed-in player's bare visit is the intro: no draw yet, just the presets, the
        // filters and a "Surprise me" CTA - the first puzzle should
        // be something the player asked for, not something that appeared. Any query string
        // (preset, filters, seed) is a draw. Guests keep the landing demo.
        $intro = $profile !== null && $request->query->count() === 0;

        // Who's solving (docs/features/pair-team-predictions/README.md D4): `solving` in the URL, else "Estimates for";
        // an id that is not one of the viewer's own line-ups is solo
        $lineUpChoices = $profile !== null && $criteria->predictionsAllowed && $profile->hasLineUps && $intro === false
            ? $this->viewerLineUps->forViewer($profile)
            : null;
        $solving = match (true) {
            $profile === null || $criteria->predictionsAllowed === false => null,
            $criteria->solving === PuzzlePickerCriteria::SOLVING_SOLO => null,
            $criteria->solving !== null => $lineUpChoices?->byTeamId($criteria->solving),
            default => $profile->estimatesLineUp,
        };

        $pick = $intro ? null : $this->getPuzzlePickerSuggestions->pick(
            $criteria->withSeed($seed),
            $profile?->playerId,
            PuzzlePickerCriteria::PICK_SIZE,
            solving: $solving,
            onlyPuzzleIds: $eventCollection !== null ? $this->getEventCollectionPuzzles->idsOf($eventCollection) : null,
        );

        // The card carries the personal estimate of the picked puzzles only (docs/features/insights/estimates.md) -
        // the same numbers the puzzle detail page shows, in one statement, plus picture-only estimates where their
        // gate passed
        $pickedIds = $pick !== null ? array_map(static fn (PuzzlePickerSuggestion $suggestion): string => $suggestion->puzzleId, $pick->suggestions) : [];
        $estimates = $pickedIds !== [] ? $this->resolveListEstimates->forViewer($profile, $pickedIds, $solving, soloWhenNull: $criteria->solving !== null) : null;

        $collections = $profile !== null && $insightsAllowed ? $this->collectionsOf($profile) : [];
        $collectionNames = [];

        foreach ($collections as $collection) {
            $collectionNames[$collection['id']] = $collection['name'];
        }

        $nextSeed = self::generateSeed();
        $brandNames = array_map(static fn (array $brand): string => $brand['name'], $brands = $this->getManufacturers->namesAndLogosByIds($criteria->brandIds));

        // The landing page explains the picker to a guest - not to one who came to pick from what people bring
        return $this->render($profile !== null || $eventCollection !== null ? 'puzzle_picker/index.html.twig' : 'puzzle_picker/landing.html.twig', [
            'criteria' => $criteria,
            'seed' => $seed,
            'next_seed' => $nextSeed,
            // A signed-in player's links carry the seed of the next draw (index.html.twig picker_link_seed), a guest's none
            'filter_pills' => PuzzlePickerFilterPills::of(
                $criteria,
                $brandNames,
                $collectionNames,
                fn (array $query): string => $this->generateUrl('puzzle_picker', $profile !== null || $eventCollection !== null ? [...$query, 'seed' => $nextSeed] : $query),
            ),
            'intro' => $intro,
            'event_collection' => $eventCollection,
            // Who to ask for the puzzle
            'event_bringers' => $eventCollection !== null ? $this->getEventCollectionPuzzles->bringersOf($eventCollection, $pickedIds) : [],
            'play_draw' => $profile !== null && $intro === false,
            'draw_duration_ms' => self::DRAW_DURATION_MS,
            'pick' => $pick,
            'estimates' => $estimates,
            'solving' => $solving,
            'line_up_choices' => $lineUpChoices,
            // "Estimates for" people who have not solved together yet: no team, so not among the choices
            'chosen_people' => $profile?->estimatesLineUp?->isNew() === true ? $profile->estimatesLineUp : null,
            'budget_ignores_line_up' => $criteria->predictedMaxMinutes !== null && GetPuzzlePickerSuggestions::budgetIgnoresLineUp($solving),
            'brand_names' => $brandNames,
            'brand_logos' => array_filter(array_map(static fn (array $brand): null|string => $brand['logo'], $brands)),
            'collections' => $collections,
            'collection_names' => $collectionNames,
            'presets' => PuzzlePickerPreset::cases(),
            'active_preset' => $criteria->activePreset(),
        ]);
    }

    /**
     * The player's collections for the "only these collections" checkbox list:
     * in the library's order (CollectionOrder), the system collection under its
     * sentinel id - it has no row.
     *
     * @return list<array{id: string, name: string, count: int, system: bool}>
     */
    private function collectionsOf(PlayerProfile $profile): array
    {
        $collections = [];

        foreach (CollectionOrder::withMain($this->getPlayerCollectionsWithCounts->byPlayerId($profile->playerId)) as $collection) {
            $collections[] = [
                'id' => $collection->collectionId ?? Collection::SYSTEM_ID,
                'name' => $collection->name ?? $this->translator->trans('collections.system_name'),
                'count' => $collection->itemCount ?? $this->getPlayerCollectionsWithCounts->countSystemCollection($profile->playerId),
                'system' => $collection === null,
            ];
        }

        return $collections;
    }

    private static function generateSeed(): string
    {
        return bin2hex(random_bytes(4));
    }
}
