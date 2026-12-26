<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\Gallery;

use AsyncAws\Core\Exception\Exception as AsyncAwsException;
use League\Flysystem\Filesystem;
use League\Flysystem\FilesystemException;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;
use SpeedPuzzling\Web\Results\GalleryCardFacts;
use SpeedPuzzling\Web\Results\KeptResultImage;
use SpeedPuzzling\Web\Services\Card\CardCache;
use SpeedPuzzling\Web\Services\Card\PhotoCollageCard;
use SpeedPuzzling\Web\Value\CardKind;
use SpeedPuzzling\Web\Value\GallerySource;
use SpeedPuzzling\Web\Value\PlainNumber;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * A gallery's preview card (docs/features/galleries.md §5.3) - what a chat app shows for a shared `/g/` link. Drawn
 * from GalleryCardFacts only (nothing of who asks), in the owner's language, kept under the gallery's id and the facts'
 * version (CardCache). The photos are read from storage the way the result share card reads its photo
 * (GetResultImage); one that cannot be read is left out - a card is fetched by crawlers, a 500 helps nobody.
 */
readonly final class GetGalleryCard
{
    public function __construct(
        private PhotoCollageCard $photoCollageCard,
        private CardCache $cardCache,
        private Filesystem $filesystem,
        private TranslatorInterface $translator,
        private ClockInterface $clock,
        private LoggerInterface $logger,
    ) {
    }

    /**
     * The card of these facts - kept when it was drawn before, else drawn now and kept
     */
    public function forGallery(GalleryCardFacts $facts): KeptResultImage
    {
        $path = CardCache::pathOf(CardKind::Gallery, $facts->gallery->galleryId, $facts->version());
        $kept = $this->cardCache->read($path);

        if ($kept !== null) {
            return $kept;
        }

        $content = $this->draw($facts);
        $this->cardCache->write($path, $content);

        return new KeptResultImage($content, $this->clock->now());
    }

    private function draw(GalleryCardFacts $facts): string
    {
        $locale = $facts->locale();
        $owner = $facts->ownerDisplayName();
        $title = $facts->gallery->source === GallerySource::PhotoWall || $facts->gallery->title === null
            ? $this->translator->trans('gallery.card.photo_wall_title', ['%player%' => $owner], locale: $locale)
            : $facts->gallery->title;

        // One fact a line: the text column is 470 px wide, "N photos · M puzzles · P pieces" did not fit at 30 px
        $lines = [
            $this->translator->trans('gallery.card.by', ['%player%' => $owner], locale: $locale),
            implode(' · ', [
                $this->translator->trans('gallery.card.photos', ['%count%' => $facts->photos], locale: $locale),
                $this->translator->trans('gallery.card.puzzles', ['%count%' => $facts->puzzles], locale: $locale),
            ]),
            $this->translator->trans('gallery.card.pieces', ['%count%' => $facts->pieces, '%pieces%' => PlainNumber::format($facts->pieces, $locale)], locale: $locale),
        ];

        return $this->photoCollageCard->draw($this->photos($facts), $title, $lines);
    }

    /**
     * @return list<string>
     */
    private function photos(GalleryCardFacts $facts): array
    {
        $photos = [];

        foreach ($facts->photoPaths as $path) {
            try {
                $photos[] = $this->filesystem->read($path);
            } catch (FilesystemException | AsyncAwsException $exception) {
                // A photo the database knows but storage does not have is a data problem worth a look
                $this->logger->warning('A photo of a gallery card could not be read from storage', [
                    'galleryId' => $facts->gallery->galleryId,
                    'path' => $path,
                    'exception' => $exception,
                ]);
            }
        }

        return $photos;
    }
}
