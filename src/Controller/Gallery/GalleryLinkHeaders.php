<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller\Gallery;

use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\EventListener\AbstractSessionListener;

/**
 * The headers of every answer that carries a gallery's token in its address (docs/features/galleries.md §3.4): the
 * short link, the gallery page - its 404 too - and the card.
 * - `private, no-store`, which no listener may turn into a shared-cacheable answer (AnonymousCacheHeadersSubscriber
 *   would make a revoked link live on at the edge);
 * - `Referrer-Policy: strict-origin`: the next page, ours or anybody's, never gets the token in its Referer, while a POST
 *   form still sends an origin the CSRF check accepts (verified in G0);
 * - never indexed.
 */
final class GalleryLinkHeaders
{
    public static function apply(Response $response, bool $noStore = true): Response
    {
        if ($noStore) {
            $response->headers->set('Cache-Control', 'private, no-store');
        }

        $response->headers->set(AbstractSessionListener::NO_AUTO_CACHE_CONTROL_HEADER, 'true');
        $response->headers->set('Referrer-Policy', 'strict-origin');
        $response->headers->set('X-Robots-Tag', 'noindex, nofollow');

        return $response;
    }
}
