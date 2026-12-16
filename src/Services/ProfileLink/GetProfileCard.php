<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\ProfileLink;

use AsyncAws\Core\Exception\Exception as AsyncAwsException;
use League\Flysystem\Filesystem;
use League\Flysystem\FilesystemException;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;
use SpeedPuzzling\Web\Results\KeptResultImage;
use SpeedPuzzling\Web\Results\ProfileCardFacts;
use SpeedPuzzling\Web\Services\Card\CardCache;
use SpeedPuzzling\Web\Value\CardKind;
use Symfony\Component\Lock\Exception\ExceptionInterface as LockException;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\LockInterface;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * A profile link's preview card (docs/features/profile-link.md): kept on disk (CardCache) and drawn by one request at a
 * time - a link posted in a large group is asked for by many apps in the same second.
 */
readonly final class GetProfileCard
{
    private const float LOCK_SECONDS = 30;

    public function __construct(
        private ProfileCardRenderer $renderer,
        private ProfileLinkPreview $preview,
        private CardCache $cardCache,
        private Filesystem $filesystem,
        private LockFactory $lockFactory,
        private TranslatorInterface $translator,
        private ClockInterface $clock,
        private LoggerInterface $logger,
    ) {
    }

    public function forFacts(ProfileCardFacts $facts, string $locale): KeptResultImage
    {
        $path = CardCache::pathOf(CardKind::Profile, $facts->playerId, ProfileLinkPreview::version($facts, $locale));
        $kept = $this->cardCache->read($path);

        if ($kept !== null) {
            return $kept;
        }

        $lock = $this->lock($path);

        try {
            // Somebody else may have drawn it while this request waited
            $kept = $this->cardCache->read($path);

            if ($kept !== null) {
                return $kept;
            }

            $avatar = $this->avatar($facts);
            $content = $this->draw($facts, $locale, $avatar);

            // Storage did not answer: this request gets the initial, the next one tries the photo again
            if ($avatar !== false) {
                $this->cardCache->write($path, $content);
            }

            return new KeptResultImage($content, $this->clock->now());
        } finally {
            $lock?->release();
        }
    }

    private function lock(string $path): null|LockInterface
    {
        try {
            $lock = $this->lockFactory->createLock($path, self::LOCK_SECONDS);
            $lock->acquire(true);

            return $lock;
        } catch (LockException $exception) {
            // The lock only saves work: without it the card is drawn anyway
            $this->logger->warning('A profile card is drawn without its lock', ['path' => $path, 'exception' => $exception]);

            return null;
        }
    }

    private function draw(ProfileCardFacts $facts, string $locale, null|false|string $avatar): string
    {
        if ($facts->isPrivate) {
            return $this->renderer->drawPrivate(
                $this->translator->trans('secret_puzzler_name', locale: $locale),
                $this->translator->trans('profile_link.private', locale: $locale),
            );
        }

        return $this->renderer->draw(
            $facts->displayName(),
            ProfileLinkUrl::SITE . '/',
            '@' . strtolower($facts->code),
            $facts->country,
            $avatar === false ? null : $avatar,
            $this->preview->cardFacts($facts, $locale),
            $facts->isNewcomer() ? $this->translator->trans('profile_link.newcomer', locale: $locale) : null,
        );
    }

    /**
     * @return null|false|string null = the player has no photo (or its file is gone for good), false = storage did not answer
     */
    private function avatar(ProfileCardFacts $facts): null|false|string
    {
        if ($facts->avatar === null) {
            return null;
        }

        try {
            return $this->filesystem->read($facts->avatar);
        } catch (FilesystemException | AsyncAwsException $exception) {
            // The card is fetched by crawlers - the initial is drawn instead, a 500 helps nobody
            $this->logger->warning('The avatar of a profile card could not be read from storage', [
                'playerId' => $facts->playerId,
                'path' => $facts->avatar,
                'exception' => $exception,
            ]);

            return $this->isGone($facts->avatar) ? null : false;
        }
    }

    private function isGone(string $path): bool
    {
        try {
            return $this->filesystem->fileExists($path) === false;
        } catch (FilesystemException | AsyncAwsException) {
            return false;
        }
    }
}
