<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\Puzzled;

use League\Flysystem\FilesystemException;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;
use Sentry\State\Scope;
use Sentry\Tracing\SpanContext;
use SpeedPuzzling\Web\Results\KeptResultImage;
use SpeedPuzzling\Web\Results\Puzzled\PuzzledCardFacts;
use SpeedPuzzling\Web\Services\Card\CardCache;
use SpeedPuzzling\Web\Services\Card\CardVersion;
use SpeedPuzzling\Web\Services\Storage\UploadSpool;
use SpeedPuzzling\Web\Value\CardKind;
use SpeedPuzzling\Web\Value\PuzzledCardStyle;
use SpeedPuzzling\Web\Value\PuzzledCardVariant;
use Symfony\Contracts\HttpClient\Exception\ExceptionInterface;

use function Sentry\trace;

/**
 * A player's "Puzzled" share images, kept on local disk like the gallery cards (CardCache, kind `puzzled`, 48 h):
 * `cards/puzzled/<playerId>/<version>.jpg`. The version is a hash of everything the card draws (versionOf()), its style
 * included - a recompute that changes a number, a new name, privacy switched, another icon, another style or a new
 * drawing gives a new version and a new URL at once, so a URL's bytes never change. Covers are the image proxy's
 * renditions, all fetched at once (covers()); one that cannot be had becomes a colour tile, never a failed card.
 */
readonly final class PuzzledCards
{
    /**
     * The rendition every card draws from: at most 1200 px, JPEG, rotated upright, sRGB. The largest place a card has
     * for a 3:2 cover (a Story of two covers, 642 × 693 px with the tabs) needs 1130 px of it, the single tier's big
     * piece 785; `puzzle_medium` (400 px) is too small for almost every Story - and the og shrinks its grid to its
     * smallest cover. One size for all variants and styles, so a player's next card finds the covers cached.
     */
    public const string COVER_PRESET = 'puzzle_large';

    /**
     * The longest a card waits for its covers - all of them together, as they are fetched at once. Somebody is looking
     * at a spinner, so far below the mosaic's 20 s; not lower, because a card without a cover looks worse than a slow
     * one, and a single stalled cover could take this long before (two storage timeouts of 3 s).
     */
    public const float COVERS_MAX_SECONDS = 6.0;

    public function __construct(
        private PuzzledCardRenderer $renderer,
        private CardCache $cardCache,
        private PuzzledCoverFetcher $coverFetcher,
        private UploadSpool $uploadSpool,
        private ClockInterface $clock,
        private LoggerInterface $logger,
    ) {
    }

    public function versionOf(PuzzledCardFacts $facts, PuzzledCardVariant $variant, PuzzledCardStyle $style, string $locale): string
    {
        $emblem = $this->renderer->emblemFile($facts->personality);

        $drawn = [
            PuzzledCardRenderer::VERSION,
            RecapFacts::VERSION,
            $variant->value,
            $style->value,
            $locale,
            $facts->playerId,
            $facts->year,
            $facts->tier->value,
            $facts->name,
            $facts->code,
            $facts->personality?->value,
            $facts->solves,
            $facts->pieces,
            $facts->seconds,
            $facts->activeDays,
            $facts->covers,
            $facts->colours,
            $facts->communityPuzzlers,
            $facts->communitySolves,
            $facts->communityPieces,
            $facts->personalityReason?->count,
            $facts->personalityReason?->of,
            $emblem !== null ? hash_file('xxh128', $emblem) : null,
        ];

        return substr(hash('xxh128', json_encode($drawn, JSON_THROW_ON_ERROR)), 0, CardVersion::LENGTH);
    }

    /**
     * The file type of a card - known before drawing, so the URL carries it. Every card is a JPEG (since renderer
     * version 4; an old `png` URL no longer matches and is a 404).
     */
    public static function extensionOf(PuzzledCardFacts $facts, PuzzledCardVariant $variant): string
    {
        return 'jpg';
    }

    public static function pathOf(string $playerId, string $version, string $extension): string
    {
        return CardCache::pathOf(CardKind::Puzzled, $playerId, $version, $extension);
    }

    public function kept(string $playerId, string $version, string $extension): null|KeptResultImage
    {
        return $this->cardCache->read(self::pathOf($playerId, $version, $extension));
    }

    /**
     * The card of these facts - kept when it was drawn before, else drawn now and kept
     */
    public function get(PuzzledCardFacts $facts, PuzzledCardVariant $variant, PuzzledCardStyle $style, string $locale): KeptResultImage
    {
        $path = self::pathOf($facts->playerId, $this->versionOf($facts, $variant, $style, $locale), self::extensionOf($facts, $variant));
        $kept = $this->cardCache->read($path);

        if ($kept !== null) {
            return $kept;
        }

        $image = $this->renderer->draw($facts, $variant, $style, $locale, $this->covers($facts));
        $this->cardCache->write($path, $image->content);

        return new KeptResultImage($image->content, $this->clock->now());
    }

    /**
     * The pictures of PuzzledCardFacts::$covers in its order (null: no picture, or it could not be had), fetched at
     * once within COVERS_MAX_SECONDS
     *
     * @return list<null|string>
     */
    public function covers(PuzzledCardFacts $facts): array
    {
        if ($facts->hasCoverPictures() === false) {
            return $facts->covers;
        }

        return trace(
            fn (Scope $scope): array => $this->fetchCovers($facts, $scope),
            SpanContext::make()->setOp('puzzled_card')->setDescription('fetch covers'),
        );
    }

    /**
     * @return list<null|string>
     */
    private function fetchCovers(PuzzledCardFacts $facts, Scope $scope): array
    {
        $fetched = $this->coverFetcher->fetch($facts->covers, self::COVER_PRESET, self::COVERS_MAX_SECONDS);
        $covers = [];
        $missing = 0;

        foreach ($facts->covers as $index => $path) {
            $cover = $fetched['covers'][$index] ?? null;

            if ($path !== null && $cover === null) {
                $cover = $this->waitingUpload($path);

                if ($cover === null) {
                    $missing++;
                    $failure = $fetched['failures'][$index] ?? null;
                    // A picture the database knows but nobody can give us is a data problem worth a look
                    $this->logger->warning('A cover of a Puzzled card could not be read from storage', [
                        'playerId' => $facts->playerId,
                        'path' => $path,
                        ...($failure instanceof ExceptionInterface ? ['exception' => $failure] : ['reason' => $failure]),
                    ]);
                }
            }

            $covers[] = $cover;
        }

        $scope->getSpan()?->setData([
            'covers.count' => count(array_filter($facts->covers, static fn (null|string $path): bool => $path !== null)),
            'covers.missing' => $missing,
        ]);

        return $covers;
    }

    /**
     * A picture uploaded while the object storage was down waits on local disk (UploadSpool) for the next try - the
     * image proxy reads only the storage, so it does not know it yet. The original then: the renderer shrinks it.
     */
    private function waitingUpload(string $path): null|string
    {
        try {
            return $this->uploadSpool->hasPayload($path) ? $this->uploadSpool->readPayload($path) : null;
        } catch (FilesystemException) {
            return null;
        }
    }
}
