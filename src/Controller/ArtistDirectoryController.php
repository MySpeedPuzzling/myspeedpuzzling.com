<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller;

use SpeedPuzzling\Web\Query\GetArtistPages;
use SpeedPuzzling\Web\Results\ArtistDirectoryEntry;
use SpeedPuzzling\Web\Value\SearchText;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

/**
 * A–Z list of the artists who made the puzzles' pictures (docs/features/artists/README.md "P4") - every artist with
 * a puzzle that is not kept secret, with that count. The list narrows while typing (directory_search_controller.js);
 * `?q=` - the URL it keeps, the form without JavaScript - renders the whole list with the names not containing it
 * hidden (accents, case and punctuation ignored, like the browser), so clearing the box shows them again.
 * Read live, not cached: a new name is public at once and moderators rename and merge.
 */
final class ArtistDirectoryController extends AbstractController
{
    public const int MAX_QUERY_LENGTH = 120;

    public function __construct(
        readonly private GetArtistPages $getArtistPages,
    ) {
    }

    #[Route(
        path: [
            'cs' => '/puzzle/autori',
            'en' => '/en/puzzle/artists',
            'es' => '/es/puzzles/artistas',
            'ja' => '/ja/パズル/アーティスト',
            'fr' => '/fr/puzzle/artistes',
            'de' => '/de/puzzle/kuenstler',
        ],
        name: 'artists',
        // Must win over puzzle_detail's catch-all {puzzleId} segment.
        priority: 10,
    )]
    public function __invoke(Request $request): Response
    {
        $query = mb_substr(trim($request->query->getString('q')), 0, self::MAX_QUERY_LENGTH);
        $artists = $this->getArtistPages->directory();
        $foldedQuery = SearchText::fold($query);
        $artistsByLetter = [];
        /** @var array<string, true> $matching slugs */
        $matching = [];
        /** @var array<string, true> $matchingLetters */
        $matchingLetters = [];

        foreach ($artists as $artist) {
            $artistsByLetter[$artist->letter][] = $artist;

            if ($foldedQuery === '' || array_any($artist->allNames(), static fn (string $name): bool => SearchText::foldedContains(SearchText::fold($name), $foldedQuery))) {
                $matching[$artist->slug] = true;
                $matchingLetters[$artist->letter] = true;
            }
        }

        // A–Z first, names starting with anything else at the end
        uksort($artistsByLetter, static fn (string $a, string $b): int => [$a === ArtistDirectoryEntry::OTHER_LETTER, $a] <=> [$b === ArtistDirectoryEntry::OTHER_LETTER, $b]);

        return $this->render('artist/directory.html.twig', [
            'query' => $foldedQuery === '' ? '' : $query,
            'matching' => $matching,
            'matching_letters' => $matchingLetters,
            'artists_count' => count($artists),
            'artists_by_letter' => $artistsByLetter,
        ]);
    }
}
