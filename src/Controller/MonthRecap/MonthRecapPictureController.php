<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller\MonthRecap;

use SpeedPuzzling\Web\Services\MonthRecap\MonthRecapPictures;
use SpeedPuzzling\Web\Services\Puzzled\PuzzledCoverFetcher;
use SpeedPuzzling\Web\Services\RetrieveLoggedUserProfile;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\EventListener\AbstractSessionListener;
use Symfony\Component\Routing\Attribute\Route;

/**
 * A picture for the month recap's canvas, from this site on purpose (docs/features/result-picture.md "Why the pictures come
 * from the site"): the image proxy's own rendition, only for the player it was given to. The address ends in `.jpg` for every
 * picture and must stay so (MonthRecapPictures says why); the Content-Type is the file's own.
 */
final class MonthRecapPictureController extends AbstractController
{
    private const float MAX_SECONDS = 8.0;

    private const array TYPES = [
        IMAGETYPE_JPEG => 'image/jpeg',
        IMAGETYPE_PNG => 'image/png',
        IMAGETYPE_WEBP => 'image/webp',
    ];

    public function __construct(
        readonly private RetrieveLoggedUserProfile $retrieveLoggedUserProfile,
        readonly private MonthRecapPictures $monthRecapPictures,
        readonly private PuzzledCoverFetcher $coverFetcher,
    ) {
    }

    #[Route(
        path: '/{_locale}/my-month/picture/{size}/{key}.jpg',
        name: 'month_recap_picture',
        requirements: ['size' => 'small|large', 'key' => MonthRecapPictures::KEY_PATTERN],
        methods: ['GET'],
    )]
    public function __invoke(string $size, string $key): Response
    {
        $player = $this->retrieveLoggedUserProfile->getProfile();
        $path = $player !== null ? $this->monthRecapPictures->pathOf($key, $player->playerId) : null;

        if ($path === null) {
            throw $this->createNotFoundException();
        }

        $content = $this->coverFetcher->fetch([$path], MonthRecapPictures::PRESETS[$size], self::MAX_SECONDS)['covers'][0] ?? null;
        $image = $content !== null ? @getimagesizefromstring($content) : false;
        $type = $image !== false ? (self::TYPES[$image[2]] ?? null) : null;

        if ($type === null) {
            // The recap goes on without this picture
            return new Response(status: Response::HTTP_SERVICE_UNAVAILABLE, headers: ['Cache-Control' => 'no-store']);
        }

        $response = new Response($content, Response::HTTP_OK, [
            'Content-Type' => $type,
            'Content-Disposition' => 'inline',
            'X-Content-Type-Options' => 'nosniff',
            'X-Robots-Tag' => 'noindex',
        ]);
        // A stored picture never changes
        $response->setPrivate();
        $response->setMaxAge(86400);
        $response->headers->set(AbstractSessionListener::NO_AUTO_CACHE_CONTROL_HEADER, 'true');

        return $response;
    }
}
