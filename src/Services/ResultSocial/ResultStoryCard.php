<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\ResultSocial;

use AsyncAws\Core\Exception\Exception as AsyncAwsException;
use League\Flysystem\Filesystem;
use League\Flysystem\FilesystemException;
use Psr\Log\LoggerInterface;
use SpeedPuzzling\Web\Query\GetResultStoryFacts;
use SpeedPuzzling\Web\Results\ResultSocial\ResultStoryFacts;
use SpeedPuzzling\Web\Services\Card\CardCache;
use SpeedPuzzling\Web\Value\CardKind;

use function Sentry\trace;

use Sentry\Tracing\SpanContext;

/**
 * A result's story card (docs/features/home-feed/phase-3-reactions-share.md "The story share card"): the public facts,
 * a version of everything drawn, the kept file for that version (CardCache, 48 h) or a new drawing. Drawn only when a
 * share is asked for (the share page opens, the apps' bridge downloads) - never on a feed render.
 */
readonly final class ResultStoryCard
{
    public function __construct(
        private GetResultStoryFacts $getResultStoryFacts,
        private ResultStoryCardRenderer $renderer,
        private CardCache $cardCache,
        private Filesystem $filesystem,
        private LoggerInterface $logger,
    ) {
    }

    public function facts(string $timeId, string $locale): null|ResultStoryFacts
    {
        return $this->getResultStoryFacts->byTimeId($timeId);
    }

    /**
     * The JPEG bytes - null when the result is gone
     */
    public function image(string $timeId, string $locale): null|string
    {
        $facts = $this->getResultStoryFacts->byTimeId($timeId);

        if ($facts === null) {
            return null;
        }

        $path = CardCache::pathOf(CardKind::ResultStory, $facts->timeId, $facts->version($locale, ResultStoryCardRenderer::VERSION));
        $kept = $this->cardCache->read($path);

        if ($kept !== null) {
            return $kept->content;
        }

        $photo = $this->timed('photo read', fn (): null|string => $this->read($facts->photoPath));
        $avatar = $this->timed('avatar read', fn (): null|string => $this->read($facts->playerAvatar));
        $jpeg = $this->timed('draw', fn (): string => $this->renderer->render($facts, $locale, $photo, $avatar));

        // A card drawn without its picture (storage hiccup) is not kept - the next ask draws it with the picture
        if ($photo !== null || $facts->photoPath === null) {
            $this->cardCache->write($path, $jpeg);
        }

        return $jpeg;
    }

    private function read(null|string $path): null|string
    {
        if ($path === null || $path === '') {
            return null;
        }

        try {
            return $this->filesystem->read($path);
        } catch (FilesystemException | AsyncAwsException $exception) {
            $this->logger->warning('Story card drawn without a picture - it could not be read from storage', [
                'path' => $path,
                'exception' => $exception,
            ]);

            return null;
        }
    }

    /**
     * @template T
     * @param callable(): T $work
     * @return T
     */
    private function timed(string $step, callable $work): mixed
    {
        return trace(
            static fn (): mixed => $work(),
            SpanContext::make()->setOp('result_story')->setDescription($step),
        );
    }
}
