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

/**
 * The colour slide's mosaic of a player's year (PuzzledMosaicRenderer), kept like the share cards (CardCache, kind
 * `puzzled`, 48 h): `cards/puzzled/<playerId>/<version>.webp`. The version is a hash of what is drawn - the tiles as
 * resolved at read time (a puzzle or picture gone secret leaves the list, so the old URL is no mosaic any more) and the
 * renderer's version - so a URL's bytes never change.
 *
 * The covers are the internal image proxy's small renditions (the same thumbnails the site shows, usually cached),
 * all asked at once and read as they arrive (PuzzledCoverFetcher) - so a year of several hundred puzzles is a second or
 * two, never hundreds of originals from storage. One that cannot be fetched - an error, not a picture, the dev proxy's "?" placeholder - is a tile of its colour,
 * never a failed mosaic, and such a mosaic is not kept (the next view asks again).
 */
readonly final class PuzzledMosaic
{
    public const string EXTENSION = 'webp';

    /** One cover's limit: up to 600 of them wait for their turn at the proxy */
    private const float COVER_MAX_SECONDS = 20.0;

    public function __construct(
        private PuzzledMosaicRenderer $renderer,
        private CardCache $cardCache,
        private PuzzledCoverFetcher $coverFetcher,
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
        $layout = $this->renderer->layout(count($tiles));
        $preset = self::presetFor(max($layout['width'], $layout['height']));
        $fetched = $this->coverFetcher->fetch(array_map(static fn (RecapColourTile $tile): null|string => $tile->image, $tiles), $preset, self::COVER_MAX_SECONDS);
        $failed = count($fetched['failures']);

        if ($failed > 0) {
            // A tile of its colour instead - worth a look only when it keeps happening (the proxy down, storage gaps)
            $this->logger->info('Covers of a Puzzled colour mosaic could not be fetched', ['playerId' => $playerId, 'failed' => $failed]);
        }

        $image = $this->renderer->draw(array_map(
            static fn (RecapColourTile $tile, null|string $cover): array => ['bytes' => $cover, 'hex' => $tile->hex],
            $tiles,
            $fetched['covers'],
        ));

        // A cover the proxy could not give is a tile of its colour today - not kept, so the next view tries it again
        if ($failed === 0) {
            $this->cardCache->write($path, $image);
        }

        return new KeptResultImage($image, $this->clock->now());
    }

    /**
     * The smallest rendition that is still sharp at the tile's size. A preset fits the picture into its box, so a
     * landscape cover is shorter than the box (≈ 2/3 of it) and the square tile crops it - hence the headroom
     */
    private static function presetFor(float $side): string
    {
        return match (true) {
            $side <= 130 => 'puzzle_small',
            $side <= 260 => 'puzzle_medium',
            default => 'puzzle_large',
        };
    }
}
