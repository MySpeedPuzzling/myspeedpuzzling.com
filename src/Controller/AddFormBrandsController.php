<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller;

use Psr\Clock\ClockInterface;
use SpeedPuzzling\Web\Query\GetManufacturers;
use SpeedPuzzling\Web\Services\BrandChoicesBuilder;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * The add form's brand picker options - every brand (BrandChoicesBuilder::build(), the same list for everybody),
 * fetched by the page after it has drawn instead of ~0.9 MB of option HTML inside every add form
 * (time_form_autocomplete_controller.js `data-brand-options-url`; the form embeds only the brand it opens with).
 *
 * The browser keeps the answer and asks again with If-None-Match: a 304 costs the list's fingerprint statement only.
 * Revalidated every time (no-cache) - a brand typed into a form must be offered by the next form - and the hour is
 * part of the ETag, so the "(123)" puzzle counts (cached up to an hour, GetManufacturers) are never older than that.
 */
#[IsGranted('IS_AUTHENTICATED_REMEMBERED')]
final class AddFormBrandsController extends AbstractController
{
    /**
     * Bump when the option format changes (BrandChoicesBuilder) - a kept answer must not be reused then
     */
    public const string FORMAT_VERSION = '1';

    public function __construct(
        readonly private BrandChoicesBuilder $brandChoicesBuilder,
        readonly private GetManufacturers $getManufacturers,
        readonly private ClockInterface $clock,
        #[Autowire('%env(default::SENTRY_RELEASE)%')]
        readonly private null|string $release,
    ) {
    }

    #[Route(
        path: '/{_locale}/add-form-brands.json',
        name: 'add_form_brands',
        methods: ['GET'],
    )]
    public function __invoke(Request $request): Response
    {
        $etag = sha1(implode('|', [
            self::FORMAT_VERSION,
            $this->release ?? '',
            $this->getManufacturers->everyBrandFingerprint(),
            $this->clock->now()->format('Y-m-d H'),
        ]));

        $notModified = new Response();
        self::revalidatedPrivately($notModified, $etag);

        if ($notModified->isNotModified($request)) {
            return $notModified;
        }

        $response = new JsonResponse(['options' => $this->brandChoicesBuilder->build()]);
        self::revalidatedPrivately($response, $etag);

        return $response;
    }

    private static function revalidatedPrivately(Response $response, string $etag): void
    {
        $response->setEtag($etag);
        $response->setPrivate();
        $response->headers->addCacheControlDirective('no-cache');
    }
}
