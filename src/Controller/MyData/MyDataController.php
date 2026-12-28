<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller\MyData;

use Psr\Clock\ClockInterface;
use SpeedPuzzling\Web\Query\GetExportableCollections;
use SpeedPuzzling\Web\Query\GetMyDataColumns;
use SpeedPuzzling\Web\Query\GetMyDataPuzzles;
use SpeedPuzzling\Web\Query\GetMyDataResults;
use SpeedPuzzling\Web\Results\MyData\MyDataOwnFields;
use SpeedPuzzling\Web\Results\MyData\MyDataPuzzleRow;
use SpeedPuzzling\Web\Results\MyData\MyDataResultRow;
use SpeedPuzzling\Web\Results\OwnFieldFilter\OwnFieldFilterSetup;
use SpeedPuzzling\Web\Services\EditedResultInList;
use SpeedPuzzling\Web\Services\OwnFieldFilter\OwnFieldFilterOptions;
use SpeedPuzzling\Web\Services\OwnFieldFilter\OwnFieldFilterSql;
use SpeedPuzzling\Web\Services\MyData\MyDataFilterPills;
use SpeedPuzzling\Web\Services\MyData\OwnCollectionTotals;
use SpeedPuzzling\Web\Services\MyData\OwnFieldsInMyData;
use SpeedPuzzling\Web\Services\RetrieveLoggedUserProfile;
use SpeedPuzzling\Web\Value\CollectionOrder;
use SpeedPuzzling\Web\Value\MyDataCriteria;
use SpeedPuzzling\Web\Value\MyDataTab;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * "My data" (docs/features/my-data.md): the signed-in player's own results, the puzzles of their collections and
 * their wish list as a table - read-only. Nobody else's data is ever here: there is no player id in the address,
 * every read takes the signed-in player's id. The address is the state (MyDataCriteria).
 */
final class MyDataController extends AbstractController
{
    public const string LOCALES = 'en|cs|de|es|fr|ja';

    public function __construct(
        readonly private RetrieveLoggedUserProfile $retrieveLoggedUserProfile,
        readonly private GetMyDataResults $getMyDataResults,
        readonly private GetMyDataPuzzles $getMyDataPuzzles,
        readonly private GetMyDataColumns $getMyDataColumns,
        readonly private GetExportableCollections $getExportableCollections,
        readonly private OwnFieldsInMyData $ownFieldsInMyData,
        readonly private OwnCollectionTotals $ownCollectionTotals,
        readonly private OwnFieldFilterOptions $ownFieldFilterOptions,
        readonly private MyDataFilterPills $filterPills,
        readonly private ClockInterface $clock,
        readonly private EditedResultInList $editedResultInList,
    ) {
    }

    #[Route(
        path: '/{_locale}/my-data',
        name: 'my_data',
        requirements: ['_locale' => self::LOCALES],
        methods: ['GET'],
    )]
    #[IsGranted('IS_AUTHENTICATED_REMEMBERED')]
    public function __invoke(Request $request): Response
    {
        $player = $this->retrieveLoggedUserProfile->getProfile();
        assert($player !== null);

        $criteria = MyDataCriteria::fromUserInput($request->query->all());
        $tab = $criteria->tab;

        // The player's own fields as filters (docs/features/own-field-filters.md): what the address asks for is
        // narrowed to what their fields can take, so every link of the page is canonical
        $filters = match ($tab) {
            MyDataTab::Results => $this->ownFieldFilterOptions->onResultsOfSignedInViewer(),
            MyDataTab::Puzzles => $this->ownFieldFilterOptions->onCollectionItemsOfSignedInViewer(),
            MyDataTab::WishList => new OwnFieldFilterSetup(),
        };
        $criteria = $criteria->withOwnFields(
            $filters->normalised($criteria->ownFields),
            $filters->sortField($criteria->ownSortFieldId)?->id(),
        );
        $ownSql = $tab === MyDataTab::Results
            ? OwnFieldFilterSql::onResults($criteria->ownFields, $filters, $criteria->ownSortFieldId)
            : OwnFieldFilterSql::onCollectionItems($criteria->ownFields, $filters, $criteria->ownSortFieldId);
        $countLines = [];

        if ($tab === MyDataTab::Results) {
            $facts = $this->getMyDataResults->facts($player->playerId);
            $page = $this->getMyDataResults->page($player->playerId, $criteria, $ownSql);
            $edited = $this->editedResultInList->timeId();

            if ($edited !== null && $this->getMyDataResults->isLeftOut($player->playerId, $edited, $criteria, $ownSql)) {
                $this->editedResultInList->leftOutByFilter();
            }

            $ownFields = $this->ownFieldsInMyData->onResultsOfSignedInViewer(
                array_map(static fn (MyDataResultRow $row): string => $row->timeId, $page->rows),
                $filters->fields,
            );

            if ($facts->total > 0 && $filters->countable() !== []) {
                $countLines = $filters->countLines(
                    $this->getMyDataResults->ownFieldCounts($player->playerId, $criteria, $ownSql, $filters->countable()),
                    $criteria->ownFields,
                );
            }
            $thisYear = (int) $this->clock->now()->format('Y');

            // The years the filter takes (MyDataCriteria) - never one it would silently drop
            $years = $facts->oldestYear !== null
                ? range($thisYear, max(MyDataCriteria::MIN_YEAR, min($thisYear, $facts->oldestYear)))
                : [];

            $parameters = [
                'all_rows' => $facts->total,
                'years' => $years,
                'filter_pills' => $this->filterPills->onResults($criteria, $facts, $years, $filters, $countLines),
            ];
        } else {
            $facts = $this->getMyDataPuzzles->facts($player->playerId);
            $page = $this->getMyDataPuzzles->page($player->playerId, $criteria, $ownSql);
            $ownFields = $tab === MyDataTab::Puzzles
                ? $this->ownFieldsInMyData->onCollectionItemsOfSignedInViewer(
                    array_map(static fn (MyDataPuzzleRow $row): string => $row->itemId, $page->rows),
                    $filters->fields,
                )
                : new MyDataOwnFields();

            if ($tab === MyDataTab::Puzzles && $facts->collectionItems > 0 && $filters->countable() !== []) {
                $countLines = $filters->countLines(
                    $this->getMyDataPuzzles->ownFieldCounts($player->playerId, $criteria, $ownSql, $filters->countable()),
                    $criteria->ownFields,
                );
            }

            $collections = $tab === MyDataTab::Puzzles ? CollectionOrder::withMain($this->getExportableCollections->byPlayerId($player->playerId)) : [];

            $parameters = [
                'all_rows' => $tab === MyDataTab::Puzzles ? $facts->collectionItems : $facts->wishList,
                'collections' => $collections,
                'filter_pills' => $this->filterPills->onPuzzles($criteria, $facts, $collections, $filters, $countLines),
                // The strip of totals: the Puzzles tab only, of the collection chosen (or all) - two statements
                'totals' => $tab === MyDataTab::Puzzles && $facts->collectionItems > 0
                    ? $this->ownCollectionTotals->ofSignedInViewer($criteria->collectionId)
                    : null,
            ];
        }

        $columns = $this->getMyDataColumns->ofPlayer($player->playerId);
        $shown = [];

        foreach ([...$tab->columns(), ...array_keys($ownFields->columns)] as $column) {
            $shown[$column] = $columns->shows($tab, $column);
        }

        $response = $this->render('my_data/index.html.twig', [
            ...$parameters,
            'player' => $player,
            // The page the rows are really of (a page behind the last row shows the first one)
            'criteria' => $criteria->onPage($page->page),
            'page' => $page,
            'own_fields' => $ownFields,
            // The player's own fields as filters, and the counts per value of the countable ones
            'own_filters' => $filters,
            'own_counts' => $countLines,
            // column id => whether it is shown: the built-in columns of the tab, then the player's own fields
            'columns' => $shown,
        ]);

        $response->headers->set('Cache-Control', 'private, no-store');
        $response->headers->set('X-Robots-Tag', 'noindex, nofollow');

        return $response;
    }
}
