<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\EventPhotos;

use AsyncAws\Core\Exception\Exception as AsyncAwsException;
use League\Flysystem\Filesystem;
use League\Flysystem\FilesystemException;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;
use SpeedPuzzling\Web\Results\EventPhotosCardFacts;
use SpeedPuzzling\Web\Results\ResultImage;
use SpeedPuzzling\Web\Services\Card\CardCache;
use SpeedPuzzling\Web\Services\Card\CardVersion;
use SpeedPuzzling\Web\Services\Card\PhotoCollageCard;
use SpeedPuzzling\Web\Services\EventsPage\EventsPageDates;
use SpeedPuzzling\Web\Value\CardKind;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * An event's Photos preview card (docs/features/galleries.md §5.3): the collage of its newest Community finishes, the
 * event's name, its dates and "N photos" - what a chat app shows for a shared Photos link (og:image). Drawn from
 * EventPhotosCardFacts, which never depend on who looks, so a kept card (CardCache) is the same for everybody.
 *
 * The language is the page's that linked it - whoever shares the page shares it in theirs; the locale is part of the
 * card's URL and version. Japanese draws English until the cards have a CJK font (Rubik has none - docs/TODO.md).
 */
readonly final class GetEventPhotosCard
{
    public const array LOCALES = ['cs', 'en', 'es', 'ja', 'fr', 'de'];

    public function __construct(
        private PhotoCollageCard $photoCollageCard,
        private CardCache $cardCache,
        private Filesystem $filesystem,
        private EventsPageDates $eventsPageDates,
        private TranslatorInterface $translator,
        private ClockInterface $clock,
        private LoggerInterface $logger,
    ) {
    }

    /**
     * The language a page in `$pageLocale` draws its card in
     */
    public static function locale(string $pageLocale): string
    {
        return in_array($pageLocale, self::LOCALES, true) && $pageLocale !== 'ja' ? $pageLocale : 'en';
    }

    public function version(EventPhotosCardFacts $facts, string $locale): string
    {
        // The dates line stands in the slot of a gallery's "by …" line: both are the line drawn under the title
        return CardVersion::of($facts->competitionId, $facts->title, $this->datesLine($facts, $locale), $locale, $facts->covers, [$facts->count]);
    }

    /**
     * The card for these facts - kept under its version (CardCache) when `$keep`: an unknown or stale version is drawn
     * for the current facts but not kept
     */
    public function card(EventPhotosCardFacts $facts, string $locale, bool $keep): ResultImage
    {
        $path = CardCache::pathOf(CardKind::EventPhotos, $facts->competitionId, $this->version($facts, $locale));

        if ($keep) {
            $kept = $this->cardCache->read($path);

            if ($kept !== null) {
                return new ResultImage($kept->content, withPlaceholder: false, drawnAt: $kept->keptAt);
            }
        }

        $lines = array_values(array_filter([
            $this->datesLine($facts, $locale),
            $this->translator->trans('event_photos.card.photos', ['%count%' => $facts->count], null, $locale),
        ], static fn (string $line): bool => $line !== ''));

        $content = $this->photoCollageCard->draw($this->photos($facts), $facts->title, $lines);

        if ($keep === false) {
            return new ResultImage($content, withPlaceholder: false, drawnAt: null);
        }

        $this->cardCache->write($path, $content);

        return new ResultImage($content, withPlaceholder: false, drawnAt: $this->clock->now());
    }

    private function datesLine(EventPhotosCardFacts $facts, string $locale): string
    {
        if ($facts->dateFrom === null) {
            return '';
        }

        return $this->eventsPageDates->range($facts->dateFrom, $facts->dateTo, 'yMMMd', $locale);
    }

    /**
     * The covers' bytes; one that cannot be read is left out - the card never fails for it (a crawler gets it)
     *
     * @return list<string>
     */
    private function photos(EventPhotosCardFacts $facts): array
    {
        $photos = [];

        foreach ($facts->covers as $path) {
            try {
                $photos[] = $this->filesystem->read($path);
            } catch (FilesystemException | AsyncAwsException $exception) {
                $this->logger->warning('An event photos card was drawn without a photo that could not be read from storage', [
                    'competitionId' => $facts->competitionId,
                    'path' => $path,
                    'exception' => $exception,
                ]);
            }
        }

        return $photos;
    }
}
