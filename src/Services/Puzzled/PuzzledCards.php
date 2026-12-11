<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\Puzzled;

use AsyncAws\Core\Exception\Exception as AsyncAwsException;
use League\Flysystem\Filesystem;
use League\Flysystem\FilesystemException;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;
use SpeedPuzzling\Web\Results\KeptResultImage;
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
 * result share card reads its photo; one that cannot be read becomes a colour tile, never a failed card.
 */
readonly final class PuzzledCards
{
    public function __construct(
        private PuzzledCardRenderer $renderer,
        private CardCache $cardCache,
        private Filesystem $filesystem,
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
