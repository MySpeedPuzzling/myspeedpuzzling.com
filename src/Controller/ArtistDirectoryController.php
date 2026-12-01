<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller;

use SpeedPuzzling\Web\Query\GetArtistPages;
use SpeedPuzzling\Web\Results\ArtistDirectoryEntry;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

/**
 * A–Z list of the artists who made the puzzles' pictures (docs/features/artists/README.md "P4") - every artist with
 * a puzzle that is not kept secret, with that count; `?q=` keeps the names containing it (accents and case ignored).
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
        $artists = $this->getArtistPages->directory($query);

        $artistsByLetter = [];

        foreach ($artists as $artist) {
            $artistsByLetter[$artist->letter][] = $artist;
        }

        // A–Z first, names starting with anything else at the end
        uksort($artistsByLetter, static fn (string $a, string $b): int => [$a === ArtistDirectoryEntry::OTHER_LETTER, $a] <=> [$b === ArtistDirectoryEntry::OTHER_LETTER, $b]);

        return $this->render('artist/directory.html.twig', [
            'query' => $query,
            'artists_count' => count($artists),
            'artists_by_letter' => $artistsByLetter,
        ]);
    }
}
