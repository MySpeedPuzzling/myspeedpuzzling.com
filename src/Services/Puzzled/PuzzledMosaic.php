<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\Puzzled;

use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;
use SpeedPuzzling\Web\Results\KeptResultImage;
use SpeedPuzzling\Web\Results\Puzzled\RecapColours;
use SpeedPuzzling\Web\Results\Puzzled\RecapColourTile;
use SpeedPuzzling\Web\Services\Card\CardCache;
use SpeedPuzzling\Web\Services\Card\CardVersion;
use SpeedPuzzling\Web\Value\CardKind;
use SpeedPuzzling\Web\Value\Puzzled\MosaicOrder;
use Symfony\Contracts\HttpClient\Exception\ExceptionInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * The colour slide's mosaic of a player's year (PuzzledMosaicRenderer), kept like the share cards (CardCache, kind
 * `puzzled`, 48 h): `cards/puzzled/<playerId>/<version>.webp`. The version is a hash of what is drawn - the tiles as
 * resolved at read time (a puzzle or picture gone secret leaves the list, so the old URL is no mosaic any more) and the
 * renderer's version - so a URL's bytes never change.
 *
 * The covers are the internal image proxy's small renditions (the same thumbnails the site shows, usually cached),
 * fetched CONCURRENT at a time - a year of several hundred puzzles is a few seconds once, never hundreds of originals
 * from storage. One that cannot be fetched is a tile of its colour, never a failed mosaic.
 */
readonly final class PuzzledMosaic
{
    public const string EXTENSION = 'webp';

    private const int CONCURRENT = 24;

    public function __construct(
        private PuzzledMosaicRenderer $renderer,
        private CardCache $cardCache,
        private HttpClientInterface $httpClient,
        private string $nginxProxyInternalUrl,
        private ClockInterface $clock,
        private LoggerInterface $logger,
    ) {
    }

    /**
     * The tiles drawn: at most MosaicOrder::MAX_TILES, sampled evenly over the colour order (the analysed colours;
     * the rest after them), so every part of the rainbow keeps its share
     *
     * @return list<RecapColourTile>
     */
    public static function tilesOf(RecapColours $colours): array
    {
        $sorted = MosaicOrder::sort($colours->tiles, static fn (RecapColourTile $tile): null|string => $tile->hex);

        return MosaicOrder::sample($sorted, MosaicOrder::MAX_TILES);
    }

    public function versionOf(string $playerId, RecapColours $colours): string
    {
        $drawn = [
            PuzzledMosaicRenderer::VERSION,
            RecapFacts::VERSION,
            strtolower($playerId),
            array_map(static fn (RecapColourTile $tile): array => [$tile->image, $tile->hex], self::tilesOf($colours)),
        ];

        return substr(hash('xxh128', json_encode($drawn, JSON_THROW_ON_ERROR)), 0, CardVersion::LENGTH);
    }

    public function kept(string $playerId, string $version): null|KeptResultImage
    {
        return $this->cardCache->read(CardCache::pathOf(CardKind::Puzzled, $playerId, $version, self::EXTENSION));
    }

    /**
     * The mosaic of these tiles - kept when it was drawn before, else drawn now and kept
     */
    public function get(string $playerId, RecapColours $colours): KeptResultImage
    {
        $path = CardCache::pathOf(CardKind::Puzzled, $playerId, $this->versionOf($playerId, $colours), self::EXTENSION);
        $kept = $this->cardCache->read($path);

        if ($kept !== null) {
            return $kept;
        }

        $tiles = self::tilesOf($colours);
        $preset = self::presetFor($this->renderer->layout(count($tiles)));
        [$bytes, $failed] = $this->covers(array_map(static fn (RecapColourTile $tile): null|string => $tile->image, $tiles), $preset, $playerId);

        $image = $this->renderer->draw(array_map(
            static fn (RecapColourTile $tile, null|string $cover): array => ['bytes' => $cover, 'hex' => $tile->hex],
            $tiles,
            $bytes,
        ));

        // A cover the proxy could not give is a tile of its colour today - not kept, so the next view tries it again
        if ($failed === 0) {
            $this->cardCache->write($path, $image);
        }

        return new KeptResultImage($image, $this->clock->now());
    }

    /**
     * The smallest rendition that is still sharp at the tile's size
     *
     * @param array{tileWidth: float, tileHeight: float, cells: list<array{x: float, y: float, column: int}>} $layout
     */
    private static function presetFor(array $layout): string
    {
        $side = max($layout['tileWidth'], $layout['tileHeight']);

        return match (true) {
            $side <= 200 => 'puzzle_small',
            $side <= 400 => 'puzzle_medium',
            default => 'puzzle_large',
        };
    }

    /**
     * The covers' bytes and how many could not be fetched. A chunk where every cover failed stops the rest (the proxy
     * is down - one timeout, not one per chunk).
     *
     * @param list<null|string> $paths
     * @return array{list<null|string>, int}
     */
    private function covers(array $paths, string $preset, string $playerId): array
    {
        $covers = array_fill(0, count($paths), null);
        $failed = 0;

        foreach (array_chunk($paths, self::CONCURRENT, true) as $chunk) {
            $responses = [];

            foreach ($chunk as $index => $path) {
                if ($path === null) {
                    continue;
                }

                $responses[$index] = $this->httpClient->request('GET', sprintf('%s/preset:%s/plain/%s', rtrim($this->nginxProxyInternalUrl, '/'), $preset, ltrim($path, '/')), [
                    'headers' => ['Accept' => 'image/webp,image/jpeg'],
                    'timeout' => 10,
                    'max_duration' => 20,
                ]);
            }

            $chunkFailed = 0;

            foreach ($responses as $index => $response) {
                try {
                    $covers[$index] = $response->getStatusCode() === 200 ? $response->getContent(false) : null;
                } catch (ExceptionInterface) {
                    $covers[$index] = null;
                }

                if ($covers[$index] === null) {
                    $chunkFailed++;
                }
            }

            $failed += $chunkFailed;

            if ($responses !== [] && $chunkFailed === count($responses)) {
                $failed += count(array_filter(array_slice($paths, (int) array_key_last($chunk) + 1), static fn (null|string $path): bool => $path !== null));

                break;
            }
        }

        if ($failed > 0) {
            // A tile of its colour instead - worth a look only when it keeps happening (the proxy down, storage gaps)
            $this->logger->info('Covers of a Puzzled colour mosaic could not be fetched', ['playerId' => $playerId, 'failed' => $failed]);
        }

        return [array_values($covers), $failed];
    }
}
