<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller;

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
 * Revalidated every time (no-cache) - a brand typed into a form must be offered by the next form. The ETag is what
 * decides which brands are listed and how (the fingerprint), the option format and the release - not the time: the
 * "(123)" puzzle counts of a kept answer may lag until a brand changes or the next deploy (cosmetic), so an unchanged
 * list is answered 304 on every Add tap instead of once an hour in full.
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
