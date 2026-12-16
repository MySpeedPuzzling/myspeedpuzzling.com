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
 * from the site"): the image proxy's own rendition, only for the player it was given to.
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
        path: '/{_locale}/my-month/picture/{size}/{proof}/{path}',
        name: 'month_recap_picture',
        requirements: ['size' => 'small|large', 'proof' => MonthRecapPictures::PROOF_PATTERN, 'path' => '.+'],
        methods: ['GET'],
    )]
    public function __invoke(string $size, string $proof, string $path): Response
    {
        $player = $this->retrieveLoggedUserProfile->getProfile();

        if ($player === null || $this->monthRecapPictures->isProven($proof, $path, $player->playerId) === false) {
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
