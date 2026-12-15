<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\Puzzled;

use AsyncAws\Core\Exception\Exception as AsyncAwsException;
use League\Flysystem\Filesystem;
use League\Flysystem\FilesystemException;
use Psr\Log\LoggerInterface;
use SpeedPuzzling\Web\Results\Puzzled\PuzzledCard;
use SpeedPuzzling\Web\Results\Puzzled\PuzzledCardFacts;
use SpeedPuzzling\Web\Services\Card\CardCache;
use SpeedPuzzling\Web\Services\Card\CardVersion;
use SpeedPuzzling\Web\Value\CardKind;
use SpeedPuzzling\Web\Value\PuzzledCardStyle;
use SpeedPuzzling\Web\Value\PuzzledCardVariant;
use Symfony\Contracts\HttpClient\Exception\TransportExceptionInterface;

/**
 * A player's "Puzzled" share images, kept on local disk like the gallery cards (CardCache, kind `puzzled`, 48 h):
 * `cards/puzzled/<playerId>/<version>.jpg`. The version is a hash of everything the card draws (versionOf()), its style
 * included - a recompute that changes a number, a new name, privacy switched, another icon, another style or a new
 * drawing gives a new version and a new URL at once, so a URL's bytes never change. Covers are read from storage the way the
 * result share card reads its photo; one that cannot be read becomes a colour tile, never a failed card - and that card
 * is kept only for INCOMPLETE_KEEP_SECONDS, in a file of its own, so storage's bad minute is not on it for two days.
 */
readonly final class PuzzledCards
{
    /**
     * How long a card with an unread cover is served before it is drawn again. Not zero: against a storage that does not
     * answer, a drawing waits for every cover's timeouts, and one share step asks for the same card several times (the
     * preview, the prefetch, the app's download). It also bounds a cover that is missing for good to a drawing per
     * this time, without having to tell it from an outage (FailoverS3Adapter::fileExists() says "no" to both).
     */
    public const int INCOMPLETE_KEEP_SECONDS = 120;

    public function __construct(
        private PuzzledCardRenderer $renderer,
        private CardCache $cardCache,
        private Filesystem $filesystem,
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

    /**
     * The card of these facts - kept when it was drawn before, else drawn now and kept: 48 h with every cover its facts
     * name, INCOMPLETE_KEEP_SECONDS without one of them
     */
    public function get(PuzzledCardFacts $facts, PuzzledCardVariant $variant, PuzzledCardStyle $style, string $locale): PuzzledCard
    {
        $version = $this->versionOf($facts, $variant, $style, $locale);
        $extension = self::extensionOf($facts, $variant);
        $path = self::pathOf($facts->playerId, $version, $extension);
        $kept = $this->cardCache->read($path);

        if ($kept !== null) {
            return new PuzzledCard($kept->content, complete: true);
        }

        // Never under the complete card's path: whatever lies there is served as complete for 48 h
        $incompletePath = self::pathOf($facts->playerId, substr(hash('xxh128', 'incomplete|' . $version), 0, CardVersion::LENGTH), $extension);
        $kept = $this->cardCache->read($incompletePath, self::INCOMPLETE_KEEP_SECONDS);

        if ($kept !== null) {
            return new PuzzledCard($kept->content, complete: false);
        }

        $covers = $this->covers($facts);
        $image = $this->renderer->draw($facts, $variant, $style, $locale, $covers);
        $complete = self::hasEveryCover($facts, $covers);
        $this->cardCache->write($complete ? $path : $incompletePath, $image->content);

        return new PuzzledCard($image->content, $complete);
    }

    /**
     * Whether every picture the facts name was read. A puzzle without a picture to show (no path: none, or still
     * secret) misses nothing - its colour tile is the finished card.
     *
     * @param list<null|string> $covers what covers() read, in the facts' order
     */
    private static function hasEveryCover(PuzzledCardFacts $facts, array $covers): bool
    {
        foreach ($facts->covers as $index => $path) {
            if ($path !== null && ($covers[$index] ?? null) === null) {
                return false;
            }
        }

        return true;
    }

    /**
     * @return list<null|string>
     */
    public function covers(PuzzledCardFacts $facts): array
    {
        $covers = [];

        foreach ($facts->covers as $path) {
            if ($path === null) {
                $covers[] = null;

                continue;
            }

            try {
                $covers[] = $this->filesystem->read($path);
            } catch (FilesystemException | AsyncAwsException | TransportExceptionInterface $exception) {
                // A picture the database knows but storage does not have is a data problem worth a look. A body that
                // stops arriving half-way throws the HTTP client's own timeout, not wrapped (Sentry WEB-J6, 2026-12-11):
                // without it here the whole card answered 500 and the apps' Share did nothing
                $this->logger->warning('A cover of a Puzzled card could not be read from storage', [
                    'playerId' => $facts->playerId,
                    'path' => $path,
                    'exception' => $exception,
                ]);
                $covers[] = null;
            }
        }

        return $covers;
    }
}
