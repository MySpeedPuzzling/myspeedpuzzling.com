<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services;

use Psr\Log\LoggerInterface;
use SpeedPuzzling\Web\Entity\UserAccount;
use SpeedPuzzling\Web\Message\LogSearchQuery;
use SpeedPuzzling\Web\Results\SiteSearch\SiteSearchResults;
use SpeedPuzzling\Web\Value\SearchSurface;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\Messenger\MessageBusInterface;
use Throwable;

/**
 * The one way the searches log what was typed (docs/features/search-query-log.md). Invisible to the person searching:
 * the message is built from the request now (locale, platform, signed in - never who), the write runs after the response
 * (AfterResponse), and any failure is only logged - a search never breaks or waits because of it.
 */
final class SearchQueryRecorder
{
    /**
     * Process state on purpose, not request state (nothing about a person): the first failure of a worker is a warning
     * (→ Sentry), the rest only info - a missing table during a deploy must not send one Sentry event per search.
     */
    private static bool $failureReported = false;

    public function __construct(
        readonly private RequestStack $requestStack,
        readonly private Security $security,
        readonly private MessageBusInterface $messageBus,
        readonly private AfterResponse $afterResponse,
        readonly private LoggerInterface $logger,
    ) {
    }

    /**
     * The site search's answer for a non-empty text. A search for people is left out: the Players type asked for or
     * answered (the Community page's "Search puzzlers" - asked for even when the text found no player and the answer
     * fell back to All) and a player code (`#ABC123`). A text that found something only after its typing mistake was
     * repaired found nothing itself: 0.
     */
    public function siteSearch(SiteSearchResults $results, string $requestedType): void
    {
        if (
            $results->type === SiteSearchResults::PLAYERS
            || SiteSearchResults::type($requestedType) === SiteSearchResults::PLAYERS
            || str_starts_with(trim($results->query), '#')
        ) {
            return;
        }

        $this->record(SearchSurface::SiteSearch, $results->query, $results->correctedQuery !== null ? 0 : array_sum($results->counts));
    }

    public function record(SearchSurface $surface, string $query, null|int $resultCount): void
    {
        try {
            if (trim($query) === '') {
                return;
            }

            $request = $this->requestStack->getCurrentRequest();

            $message = new LogSearchQuery(
                query: $query,
                surface: $surface,
                locale: $request?->getLocale() ?? 'en',
                resultCount: $resultCount,
                signedIn: $this->security->getUser() instanceof UserAccount,
                platform: $request === null ? PlatformDetector::fromUserAgent('') : PlatformDetector::fromRequest($request),
            );

            $this->afterResponse->defer(function () use ($message): void {
                try {
                    $this->messageBus->dispatch($message);
                } catch (Throwable $exception) {
                    $this->reportFailure($exception);
                }
            });
        } catch (Throwable $exception) {
            $this->reportFailure($exception);
        }
    }

    private function reportFailure(Throwable $exception): void
    {
        if (self::$failureReported === false) {
            self::$failureReported = true;
            $this->logger->warning('Logging a search query failed', ['exception' => $exception]);

            return;
        }

        $this->logger->info('Logging a search query failed', ['exception' => $exception]);
    }
}
