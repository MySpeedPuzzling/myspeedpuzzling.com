<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller;

use SpeedPuzzling\Web\Results\BrandDirectoryEntry;
use SpeedPuzzling\Web\Services\CatalogueStatsProvider;
use SpeedPuzzling\Web\Value\SearchText;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

/**
 * A–Z directory of every brand whose hub is indexable - a crawl path to all
 * brand hubs and the answer to "which puzzle brands are there". The list narrows
 * while typing (directory_search_controller.js); `?q=` - the URL it keeps, the
 * form without JavaScript - renders the whole list with the brands whose folded
 * name does not contain it hidden (accents, case and punctuation ignored, like
 * the browser), so clearing the box shows them again. Such a view is noindex.
 */
final class PuzzleBrandsDirectoryController extends AbstractController
{
    public const int MAX_QUERY_LENGTH = 120;

    public function __construct(
        readonly private CatalogueStatsProvider $catalogueStatsProvider,
    ) {
    }

    #[Route(
        path: [
            'cs' => '/puzzle/znacky',
            'en' => '/en/puzzle/brands',
            'es' => '/es/puzzles/marcas',
            'ja' => '/ja/パズル/ブランド',
            'fr' => '/fr/puzzle/marques',
            'de' => '/de/puzzle/marken',
        ],
        name: 'puzzle_brands',
        // Must win over puzzle_detail's catch-all {puzzleId} segment.
        priority: 10,
    )]
    public function __invoke(Request $request): Response
    {
        $query = mb_substr(trim($request->query->getString('q')), 0, self::MAX_QUERY_LENGTH);
        $brands = $this->catalogueStatsProvider->brandDirectory();
        $foldedQuery = SearchText::fold($query);
        $brandsByLetter = [];
        /** @var array<string, true> $matching slugs */
        $matching = [];
        /** @var array<string, true> $matchingLetters */
        $matchingLetters = [];

        foreach ($brands as $brand) {
            $brandsByLetter[$brand->letter][] = $brand;

            if ($foldedQuery === '' || SearchText::foldedContains(SearchText::fold($brand->brandName), $foldedQuery)) {
                $matching[$brand->slug] = true;
                $matchingLetters[$brand->letter] = true;
            }
        }

        // A–Z first, brands starting with anything else at the end
        uksort($brandsByLetter, static fn (string $a, string $b): int => [$a === BrandDirectoryEntry::OTHER_LETTER, $a] <=> [$b === BrandDirectoryEntry::OTHER_LETTER, $b]);

        return $this->render('puzzle/brands_directory.html.twig', [
            'query' => $foldedQuery === '' ? '' : $query,
            'matching' => $matching,
            'matching_letters' => $matchingLetters,
            'brands_count' => count($brands),
            'puzzles_count' => array_sum(array_map(static fn (BrandDirectoryEntry $brand): int => $brand->puzzlesCount, $brands)),
            'brands_by_letter' => $brandsByLetter,
            'most_popular' => $this->catalogueStatsProvider->mostPopularBrands(),
        ]);
    }
}
